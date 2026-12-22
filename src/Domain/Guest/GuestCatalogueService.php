<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Reservation\Platform;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceMode;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Service\ServiceOption;
use Casamiza\Domain\Service\ServicePriceResolver;
use Casamiza\Domain\Service\ServicePricing;
use Casamiza\Domain\Service\ServiceRepositoryInterface;
use Casamiza\Domain\Service\SlotKind;
use Casamiza\Domain\Stock\StockAvailability;
use Casamiza\Domain\Stock\StockAvailabilityService;
use Casamiza\Domain\Stock\StockDemand;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Rounding;
use Psr\Clock\ClockInterface;

/**
 * Catalogue vu par le voyageur connecté : les services **actifs** qui s'appliquent au logement de sa réservation, dans sa langue
 * (repli sur le français), avec les prix calculés pour **son** séjour. Le tenant (du jeton d'accès) est déjà posé dans
 * `TenantContext` par `GuestAuthMiddleware`.
 *
 * Mode : `request` pour un service à créneaux (early / late), à validation, ou une fois le préavis dépassé ; `instant` sinon. Le
 * service est rendu à l'arrivée (avant l'arrivée, à l'arrivée) ou au départ (pendant le séjour, au départ) ; la commande reste
 * immédiate jusqu'à `noticeHours` avant ce moment (0 = jusqu'au moment lui-même), sans limite dure ensuite.
 *
 * Créneaux : un late check-out ne propose que des heures **après** le départ standard du logement, un early check-in que des heures
 * **avant** son arrivée standard (horaire absent chez Guesty : aucun créneau). Un créneau « sans rotation » n'est disponible que s'il
 * n'y a, le jour concerné (fuseau du logement), aucune autre réservation qui part (early) ou qui arrive (late). Séjours propriétaire
 * compris ; les blocages du calendrier Guesty ne sont pas dans `reservations`.
 */
final readonly class GuestCatalogueService
{
    private const DEFAULT_TIMEZONE = 'Europe/Paris';

    public function __construct(
        private ServiceRepositoryInterface $services,
        private ReservationRepositoryInterface $reservations,
        private PropertyRepositoryInterface $properties,
        private ClockInterface $clock,
        private StockAvailabilityService $stock,
        private ServicePriceResolver $prices = new ServicePriceResolver(),
    ) {}

    /**
     * @return list<GuestServiceOffer>
     * @throws NotFoundException `guest_link_invalid` (réservation disparue de Guesty depuis l'ouverture du lien)
     */
    public function forReservation(string $reservationId, string $locale): array
    {
        $reservation = $this->reservations->find($reservationId);
        if ($reservation === null || $reservation->isArchived() || $reservation->platform === Platform::Owner) {
            throw new NotFoundException('guest_link_invalid');
        }
        $property = $this->properties->find($reservation->propertyId);
        $timezone = $property?->guide->timezone ?? self::DEFAULT_TIMEZONE;
        $turnover = new TurnoverLookup($this->reservations, $reservation, $timezone);

        $services = $this->services->activeFor($reservation->propertyId);
        // Le matériel n'est lu que si un service du séjour en consomme (une seule lecture pour tout le catalogue).
        $availability = array_any($services, static fn(Service $s): bool => $s->stock !== [])
            // Son propre panier en attente ne lui retire rien : la commande suivante le remplace.
            ? $this->stock->forStay($reservation->checkIn, $reservation->checkOut, $timezone, $reservation->id)
            : new StockAvailability([]);

        $offers = [];
        foreach ($services as $service) {
            $offers[] = $this->offer($service, $reservation, $property, $turnover, $availability, $locale);
        }

        return $offers;
    }

    private function offer(Service $service, Reservation $stay, ?Property $property, TurnoverLookup $turnover, StockAvailability $stock, string $locale): GuestServiceOffer
    {
        $reference = match ($service->moment) {
            ServiceMoment::BeforeArrival, ServiceMoment::Arrival => $stay->checkIn,
            ServiceMoment::During, ServiceMoment::Departure => $stay->checkOut,
        };
        $instantUntil = $reference->modify('-' . $service->noticeHours . ' hours');
        $request = $service->slotKind !== null || $service->needsValidation;
        $mode = $request || $this->clock->now() > $instantUntil ? ServiceMode::Request : ServiceMode::Instant;

        $options = [];
        $fixed = null;
        $unit = null;
        $maxQuantity = null;
        if ($service->pricing === ServicePricing::Options) {
            $options = $this->options($service, $stay, $property, $turnover, $stock, $locale);
            $available = array_any($options, static fn(GuestOptionOffer $o): bool => $o->available);
        } else {
            $price = $this->prices->resolve($service, null, $stay->propertyId, $stay->nights, $property?->cleaningFee);
            $fixed = $price?->fixedPrice;
            $unit = $price?->unitPrice;
            $maxQuantity = $this->maxQuantity($service, $property, $stock);
            $available = $fixed !== null && ($maxQuantity === null || $maxQuantity >= 1);
        }

        return new GuestServiceOffer(
            $service->id,
            $service->name->in($locale),
            $service->description->in($locale),
            $service->icon,
            $service->moment,
            $service->pricing,
            $service->slotKind,
            $mode,
            $request ? null : $instantUntil,
            $available,
            $fixed,
            $unit,
            $maxQuantity,
            $options,
        );
    }

    /** @return list<GuestOptionOffer> */
    private function options(Service $service, Reservation $stay, ?Property $property, TurnoverLookup $turnover, StockAvailability $stock, string $locale): array
    {
        $offers = [];
        foreach ($service->options as $option) {
            $slotAllowed = $this->slotIsOffered($service->slotKind, $option, $property);
            if (!$slotAllowed) {
                continue; // horaire non proposable (avant le départ standard, horaire standard inconnu) : jamais montré
            }

            $price = $this->prices->resolve($service, $option->id, $stay->propertyId, $stay->nights)?->total();
            $fits = $stock->timesFits(StockDemand::for($service, $option->id));
            $available = $price !== null
                && ($fits ?? 1) >= 1
                && !($service->slotKind !== null && $option->requiresNoTurnover && $turnover->hasTurnover($service->slotKind));

            $offers[] = new GuestOptionOffer(
                $option->id,
                $option->label->in($locale),
                $option->description->in($locale),
                $option->time,
                $price,
                $price === null ? null : $this->strikePrice($service, $option, $stay, $price),
                $available,
                // Un créneau ne se prend qu'une fois ; une autre option, autant de fois que le matériel libre le permet.
                $service->slotKind !== null ? 1 : $fits,
            );
        }

        return $offers;
    }

    /** Somme des prix des options regroupées par une formule « complet », quand elle dépasse le prix de la formule. */
    private function strikePrice(Service $service, ServiceOption $option, Reservation $stay, float $price): ?float
    {
        if ($option->includes === []) {
            return null;
        }
        $sum = 0.0;
        foreach ($option->includes as $includedId) {
            $included = $this->prices->resolve($service, $includedId, $stay->propertyId, $stay->nights)?->total();
            if ($included === null) {
                return null;
            }
            $sum += $included;
        }
        $sum = Rounding::cents($sum);

        return $sum > $price ? $sum : null;
    }

    /** Un créneau est proposé s'il tombe du bon côté de l'horaire standard du logement ; une option sans créneau l'est toujours. */
    private function slotIsOffered(?SlotKind $kind, ServiceOption $option, ?Property $property): bool
    {
        if ($kind === null) {
            return true;
        }
        $slot = self::clock($option->time);
        $standard = self::clock($kind === SlotKind::LateCheckout ? $property?->guide->checkOutTime : $property?->guide->checkInTime);
        if ($slot === null || $standard === null) {
            return false;
        }

        return $kind === SlotKind::LateCheckout ? $slot > $standard : $slot < $standard;
    }

    /**
     * Plafond de quantité : le plus petit de `maxQuantity`, du nombre de lits (inconnu : le service n'est pas proposé) et de ce que
     * le matériel libre permet. Le stock restant n'est jamais exposé : seul ce plafond l'est.
     */
    private function maxQuantity(Service $service, ?Property $property, StockAvailability $stock): ?int
    {
        $caps = $service->maxQuantity === null ? [] : [$service->maxQuantity];
        if ($service->limitToBeds) {
            $caps[] = $property?->guide->beds ?? 0;
        }
        $fits = $stock->timesFits(StockDemand::for($service, null));
        if ($fits !== null) {
            $caps[] = $fits;
        }

        return $caps === [] ? null : min($caps);
    }

    /** `HH:MM` normalisé (« 15:00:00 » accepté) ; nul si illisible. */
    private static function clock(?string $value): ?string
    {
        return $value !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d/', $value) === 1 ? substr($value, 0, 5) : null;
    }
}
