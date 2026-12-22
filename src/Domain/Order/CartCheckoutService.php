<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use Casamiza\Domain\Guest\GuestCatalogueService;
use Casamiza\Domain\Guest\GuestOptionOffer;
use Casamiza\Domain\Guest\GuestServiceOffer;
use Casamiza\Domain\Integration\IntegrationService;
use Casamiza\Domain\Payment\CheckoutGatewayInterface;
use Casamiza\Domain\Payment\CheckoutRequest;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceMode;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Service\ServicePriceResolver;
use Casamiza\Domain\Service\ServicePricing;
use Casamiza\Domain\Service\ServiceRepositoryInterface;
use Casamiza\Domain\Stock\StockAvailabilityService;
use Casamiza\Domain\Stock\StockDemand;
use Casamiza\Domain\Stock\StockItemRepositoryInterface;
use Casamiza\Domain\Tenant\TenantRepositoryInterface;
use Casamiza\Shared\Exception\ApiException;
use Casamiza\Shared\Exception\ConflictException;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Exception\ServiceUnavailableException;
use Casamiza\Shared\Exception\UnprocessableException;
use Casamiza\Shared\Exception\ValidationException;
use Casamiza\Shared\Rounding;
use Casamiza\Shared\Settings;
use Casamiza\Shared\TenantContext;
use Casamiza\Shared\Transaction;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;

/**
 * Panier du voyageur → commande en attente + session de paiement Stripe.
 *
 * Rien de ce qu'envoie le navigateur ne fait foi : mode, prix, disponibilité et stock sont recalculés ici, avec les mêmes règles
 * que le catalogue affiché. Seuls les services `instant` s'achètent. Un séjour n'a qu'**un panier en attente** : le précédent est
 * fermé chez Stripe avant d'en ouvrir un autre. Le matériel est retenu jusqu'à l'échéance de la commande, sous verrou.
 */
final readonly class CartCheckoutService
{
    /** Stripe exige au moins 30 minutes à la création de la session : une minute de marge. */
    public const HOLD_MINUTES = 31;

    /** Minimum d'un paiement en euros chez Stripe. */
    private const MIN_AMOUNT = 0.50;

    public function __construct(
        private GuestCatalogueService $catalogue,
        private ServiceRepositoryInterface $services,
        private ReservationRepositoryInterface $reservations,
        private PropertyRepositoryInterface $properties,
        private StockItemRepositoryInterface $stockItems,
        private StockAvailabilityService $stock,
        private OrderRepositoryInterface $orders,
        private IntegrationService $integrations,
        private CheckoutGatewayInterface $checkout,
        private PaymentReconciler $payments,
        private TenantRepositoryInterface $tenants,
        private TenantContext $context,
        private Settings $settings,
        private Transaction $transaction,
        private ClockInterface $clock,
        private ServicePriceResolver $prices = new ServicePriceResolver(),
    ) {}

    /**
     * @param non-empty-list<CartLine> $lines
     * @throws ValidationException `items.N.optionId`, `items.N.quantity`
     * @throws UnprocessableException `service_unavailable`, `service_mode_changed`, `stock_unavailable`, `quantity_too_high`, `amount_too_low`
     * @throws ConflictException `order_already_paid`, `order_in_progress`, `order_replaced`
     * @throws ServiceUnavailableException `payment_unavailable`
     */
    public function place(string $reservationId, array $lines, string $locale): PlacedOrder
    {
        [$secretKey, $publishableKey] = $this->keys();
        // Vérifie aussi que la réservation du jeton existe toujours.
        $offers = [];
        foreach ($this->catalogue->forReservation($reservationId, $locale) as $offer) {
            $offers[$offer->id] = $offer;
        }
        $reservation = $this->reservations->find($reservationId) ?? throw new NotFoundException('guest_link_invalid');
        $property = $this->properties->find($reservation->propertyId);
        $services = [];
        foreach ($this->services->activeFor($reservation->propertyId) as $service) {
            $services[$service->id] = $service;
        }
        $this->assertOrderable($lines, $offers, $services);

        $this->releasePreviousCarts($secretKey, $reservationId);
        $order = $this->transaction->run(fn(): Order => $this->record($reservation, $property, $lines, $offers, $services));

        return $this->openSession($order, $secretKey, $publishableKey, $locale, $reservation->guestEmail);
    }

    /** @return array{string, string} clé secrète et clé publiable */
    private function keys(): array
    {
        try {
            $values = $this->integrations->values('stripe');
        } catch (NotFoundException) {
            throw new ServiceUnavailableException('payment_unavailable');
        }
        $secret = $values['secretKey'] ?? '';
        $publishable = $values['publishableKey'] ?? '';
        if ($secret === '' || $publishable === '') {
            throw new ServiceUnavailableException('payment_unavailable');
        }

        return [$secret, $publishable];
    }

    /**
     * Ce qui se juge sans le stock : service proposé, achat immédiat, option et quantité cohérentes avec la tarification.
     *
     * @param list<CartLine> $lines
     * @param array<string, GuestServiceOffer> $offers
     * @param array<string, Service> $services
     */
    private function assertOrderable(array $lines, array $offers, array $services): void
    {
        $errors = [];
        foreach ($lines as $index => $line) {
            $offer = $offers[$line->serviceId] ?? null;
            $service = $services[$line->serviceId] ?? null;
            if ($offer === null || $service === null) {
                throw new UnprocessableException('service_unavailable', self::about($line));
            }
            if ($offer->mode !== ServiceMode::Instant) {
                throw new UnprocessableException('service_mode_changed', self::about($line));
            }
            if ($service->pricing === ServicePricing::PerUnit) {
                if ($line->optionId !== null) {
                    $errors["items.{$index}.optionId"] = ['not_allowed'];
                }
            } elseif ($line->optionId === null) {
                $errors["items.{$index}.optionId"] = ['required'];
            } else {
                // Un créneau ne se prend qu'une fois ; le matériel plafonne les autres options (contrôle du stock).
                if ($service->slotKind !== null && $line->quantity !== 1) {
                    $errors["items.{$index}.quantity"] = ['out_of_range'];
                }
                if (self::option($offer, $line->optionId) === null) {
                    throw new UnprocessableException('service_unavailable', self::about($line));
                }
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
    }

    private function releasePreviousCarts(string $secretKey, string $reservationId): void
    {
        foreach ($this->orders->awaitingCartOrders($reservationId) as $previous) {
            if ($previous->checkoutSessionId !== null && !$this->checkout->expire($secretKey, $previous->checkoutSessionId)) {
                // Payée, et pas encore enregistrée comme telle : un second paiement ferait payer deux fois.
                $this->payments->reconcile($previous, $secretKey);
                throw new ConflictException('order_already_paid');
            }
            $this->orders->close($previous->id, PaymentStatus::Expired);
        }
    }

    /**
     * Dans la transaction. Les verrous (séjour puis matériel, par identifiant) sont pris **avant** toute lecture des ventes : sous
     * MySQL, la lecture qui suit voit alors les commandes validées par les transactions qui nous précédaient.
     *
     * @param list<CartLine> $lines
     * @param array<string, GuestServiceOffer> $offers
     * @param array<string, Service> $services
     */
    private function record(Reservation $reservation, ?Property $property, array $lines, array $offers, array $services): Order
    {
        $this->orders->lockReservation($reservation->id);

        $demand = StockDemand::none();
        foreach ($lines as $line) {
            $demand = $demand->add(StockDemand::for($services[$line->serviceId], $line->optionId, $line->quantity));
        }
        $itemIds = array_keys($demand->units());
        sort($itemIds, SORT_STRING);
        foreach ($itemIds as $itemId) {
            $this->stockItems->findForUpdate($itemId);
        }

        if ($this->orders->awaitingCartOrders($reservation->id) !== []) {
            throw new ConflictException('order_in_progress');
        }
        if (!$demand->isEmpty()) {
            $free = $this->stock->forStay($reservation->checkIn, $reservation->checkOut, $property?->guide->timezone ?? 'Europe/Paris', $reservation->id);
            if (($free->timesFits($demand) ?? 1) < 1) {
                throw new UnprocessableException('stock_unavailable');
            }
        }

        $sales = [];
        $amount = 0.0;
        foreach ($lines as $line) {
            $sale = $this->sale($reservation, $property, $line, $offers[$line->serviceId], $services[$line->serviceId]);
            $sales[] = $sale;
            $amount = Rounding::cents($amount + $sale->total);
        }
        if ($amount < self::MIN_AMOUNT) {
            throw new UnprocessableException('amount_too_low');
        }

        $now = $this->clock->now();
        $order = new Order(
            Uuid::uuid7()->toString(),
            $reservation->id,
            OrderOrigin::GuestApp,
            PaymentMethod::Online,
            PaymentStatus::Awaiting,
            $amount,
            null,
            $now->modify('+' . self::HOLD_MINUTES . ' minutes'),
            $now,
            $sales,
        );
        $this->orders->add($order);

        return $order;
    }

    private function sale(Reservation $reservation, ?Property $property, CartLine $line, GuestServiceOffer $offer, Service $service): Sale
    {
        $option = $line->optionId === null ? null : $service->option($line->optionId);
        if ($line->optionId === null) {
            if (!$offer->available) {
                throw new UnprocessableException('service_unavailable', self::about($line));
            }
            if ($offer->maxQuantity !== null && $line->quantity > $offer->maxQuantity) {
                throw new UnprocessableException('quantity_too_high', self::about($line));
            }
        } elseif (self::option($offer, $line->optionId)?->available !== true) {
            throw new UnprocessableException('service_unavailable', self::about($line));
        }

        $price = $this->prices->resolve(
            $service,
            $line->optionId,
            $reservation->propertyId,
            $reservation->nights,
            $line->optionId === null ? $property?->cleaningFee : null,
        );
        $unitTotal = $price?->total();
        if ($price === null || $price->fixedPrice === null || $unitTotal === null) {
            throw new UnprocessableException('service_unavailable', self::about($line));
        }
        $total = $line->optionId === null
            ? Rounding::cents($price->fixedPrice + $price->unitPrice * $line->quantity)
            : Rounding::cents($unitTotal * $line->quantity);

        return new Sale(
            Uuid::uuid7()->toString(),
            $reservation->propertyId,
            $service->id,
            $line->optionId,
            SaleStatus::Pending,
            $service->name,
            $option === null ? new LocalizedText() : $option->label,
            $option?->time,
            $line->quantity,
            // Une option se compte à son prix affiché : unité = ce prix, sans partie fixe.
            $line->optionId === null ? $price->fixedPrice : 0.0,
            $line->optionId === null ? $price->unitPrice : $unitTotal,
            $price->minNights,
            $total,
            $service->vatRate,
            $service->moment,
            match ($service->moment) {
                ServiceMoment::BeforeArrival, ServiceMoment::Arrival => $reservation->checkIn,
                ServiceMoment::During, ServiceMoment::Departure => $reservation->checkOut,
            },
            StockDemand::for($service, $line->optionId, $line->quantity)->units(),
        );
    }

    /** Hors transaction : un appel réseau ne garde aucun verrou. */
    private function openSession(Order $order, string $secretKey, string $publishableKey, string $locale, string $email): PlacedOrder
    {
        $expiresAt = $order->expiresAt ?? $order->createdAt;
        $tenant = $this->tenants->find($this->context->id()) ?? throw new NotFoundException('tenant_not_found');
        try {
            $session = $this->checkout->open($secretKey, new CheckoutRequest(
                $order->id,
                $this->context->id(),
                array_map(static fn(Sale $sale): array => [
                    'name' => self::lineName($sale, $locale),
                    'amountCents' => (int) round($sale->total * 100),
                ], $order->sales),
                $expiresAt,
                $this->settings->guest->baseUrl($tenant->slug) . '/commande/' . $order->id,
            ));
        } catch (ApiException $e) {
            // Sans session, la commande ne sera jamais payée : le matériel est libéré tout de suite.
            $this->orders->close($order->id, PaymentStatus::Cancelled);
            throw $e;
        }

        if (!$this->orders->attachSession($order->id, $session->id)) {
            $this->checkout->expire($secretKey, $session->id);
            throw new ConflictException('order_replaced');
        }

        return new PlacedOrder($order->id, $order->amount, $expiresAt, $session->clientSecret, $publishableKey, $email);
    }

    private static function lineName(Sale $sale, string $locale): string
    {
        $option = $sale->optionTime ?? $sale->optionLabel->in($locale);

        return $sale->serviceName->in($locale)
            . ($option === '' ? '' : ' · ' . $option)
            . ($sale->quantity > 1 ? ' × ' . $sale->quantity : '');
    }

    private static function option(GuestServiceOffer $offer, string $optionId): ?GuestOptionOffer
    {
        return array_find($offer->options, static fn(GuestOptionOffer $o): bool => $o->id === $optionId);
    }

    /** @return array{serviceId: string, optionId: ?string} */
    private static function about(CartLine $line): array
    {
        return ['serviceId' => $line->serviceId, 'optionId' => $line->optionId];
    }
}
