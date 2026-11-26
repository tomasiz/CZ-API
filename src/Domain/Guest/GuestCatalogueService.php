<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Reservation\Platform;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Service\ServiceRepositoryInterface;
use Casamiza\Shared\Exception\NotFoundException;
use Psr\Clock\ClockInterface;

/**
 * Catalogue vu par le voyageur connecté : les services **actifs** qui s'appliquent au logement de sa réservation, dans sa langue
 * (repli sur le français). Le tenant (du jeton d'accès) est déjà posé dans `TenantContext` par `GuestAuthMiddleware`.
 *
 * Date limite de commande : le service est rendu à l'arrivée (avant l'arrivée, à l'arrivée) ou au départ (pendant le séjour,
 * au départ) ; il se commande au plus tard `deadlineHours` avant ce moment (0 = jusqu'au moment lui-même).
 */
final readonly class GuestCatalogueService
{
    public function __construct(
        private ServiceRepositoryInterface $services,
        private ReservationRepositoryInterface $reservations,
        private ClockInterface $clock,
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

        $now = $this->clock->now();
        $offers = [];
        foreach ($this->services->activeFor($reservation->propertyId) as $service) {
            $moment = match ($service->moment) {
                ServiceMoment::BeforeArrival, ServiceMoment::Arrival => $reservation->checkIn,
                ServiceMoment::During, ServiceMoment::Departure => $reservation->checkOut,
            };
            $orderUntil = $moment->modify('-' . $service->deadlineHours . ' hours');

            $offers[] = new GuestServiceOffer(
                $service->id,
                $service->name->in($locale),
                $service->description->in($locale),
                $service->icon,
                $service->price,
                $service->moment,
                $service->needsValidation,
                $service->deadlineHours,
                $orderUntil,
                $now <= $orderUntil,
            );
        }

        return $offers;
    }
}
