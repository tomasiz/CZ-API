<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Audit\AuditLogInterface;
use Casamiza\Domain\Integration\IntegrationService;
use Casamiza\Domain\Owner\Owner;
use Casamiza\Domain\Owner\OwnerRepositoryInterface;
use Casamiza\Domain\Payment\CheckoutGatewayInterface;
use Casamiza\Domain\Payment\RefundState;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Stock\StockItem;
use Casamiza\Domain\Stock\StockItemRepositoryInterface;
use Casamiza\Domain\User\User;
use Casamiza\Domain\User\UserRepositoryInterface;
use Casamiza\Shared\Exception\ConflictException;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Exception\ServiceUnavailableException;
use Casamiza\Shared\Exception\UnprocessableException;
use Casamiza\Shared\Exception\ValidationException;
use Casamiza\Shared\Transaction;
use Psr\Clock\ClockInterface;

/**
 * Les ventes vues par la conciergerie : liste, suivi (réalisée, responsable, note, matériel récupéré) et annulation.
 * À l'annulation, l'administrateur choisit de rembourser ou non ; une vente réglée en direct se rembourse à la main.
 */
final readonly class SaleService
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private ReservationRepositoryInterface $reservations,
        private PropertyRepositoryInterface $properties,
        private OwnerRepositoryInterface $owners,
        private UserRepositoryInterface $users,
        private StockItemRepositoryInterface $stockItems,
        private IntegrationService $integrations,
        private CheckoutGatewayInterface $checkout,
        private AuditLogInterface $audit,
        private Transaction $transaction,
        private ClockInterface $clock,
    ) {}

    /** @return list<SaleView> */
    public function all(): array
    {
        $cache = [];
        $views = [];
        foreach ($this->orders->sold() as $order) {
            foreach ($order->sales as $sale) {
                // En attente : jamais payée, ce n'est pas une vente.
                if ($sale->status !== SaleStatus::Pending) {
                    $views[] = $this->view($order, $sale, $cache);
                }
            }
        }

        return $views;
    }

    /**
     * @throws NotFoundException `sale_not_found`
     * @throws ConflictException `sale_not_editable`
     * @throws ValidationException `assigneeId`, `returned`
     */
    public function update(string $saleId, SaleChanges $changes): SaleView
    {
        return $this->transaction->run(function () use ($saleId, $changes): SaleView {
            $this->orders->lockSale($saleId);
            [$order, $sale] = $this->find($saleId);
            if (!self::isOpen($sale)) {
                throw new ConflictException('sale_not_editable');
            }

            $followUp = $sale->followUp;
            $assignee = $followUp->assigneeId;
            if ($changes->assigneeId !== null) {
                $assignee = $changes->assigneeId === '' ? null : $changes->assigneeId;
                if ($assignee !== null && $this->users->find($assignee) === null) {
                    throw new ValidationException(['assigneeId' => ['invalid_value']]);
                }
            }
            $returnedAt = $followUp->returnedAt;
            if ($changes->returned !== null) {
                if ($sale->stock === []) {
                    throw new ValidationException(['returned' => ['not_allowed']]);
                }
                $returnedAt = $changes->returned ? ($returnedAt ?? $this->clock->now()) : null;
            }

            $updated = $sale->with($changes->status ?? $sale->status, new SaleFollowUp(
                $assignee,
                $changes->note ?? $followUp->note,
                $returnedAt,
                $followUp->cancelledAt,
                $followUp->refundId,
                $followUp->refundStatus,
                $followUp->refundedAmount,
            ));
            $this->orders->updateSale($updated);
            $cache = [];

            return $this->view($order, $updated, $cache);
        });
    }

    /**
     * @throws NotFoundException `sale_not_found`
     * @throws ConflictException `sale_not_cancellable`
     * @throws UnprocessableException `refund_refused`
     * @throws ServiceUnavailableException `payment_unavailable`
     */
    public function cancel(string $saleId, bool $withRefund): SaleView
    {
        [$order, $sale] = $this->find($saleId);
        if (!self::isOpen($sale)) {
            throw new ConflictException('sale_not_cancellable');
        }
        // Hors transaction : un appel réseau ne garde aucun verrou. Une seconde tentative rend le même remboursement.
        $refund = $withRefund ? $this->refund($order, $sale) : null;

        return $this->transaction->run(function () use ($saleId, $refund): SaleView {
            $this->orders->lockSale($saleId);
            [$order, $sale] = $this->find($saleId);
            if (!self::isOpen($sale)) {
                throw new ConflictException('sale_not_cancellable');
            }
            $followUp = $sale->followUp;
            $amount = $refund === null ? 0.0 : $sale->total;
            $cancelled = $sale->with(SaleStatus::Cancelled, new SaleFollowUp(
                $followUp->assigneeId,
                $followUp->note,
                $followUp->returnedAt,
                $this->clock->now(),
                $refund?->id,
                $refund === null ? null : RefundStatus::fromStripe($refund->status),
                $amount,
            ));
            $this->orders->updateSale($cancelled);
            $this->audit->record(AuditAction::SaleCancelled, 'sale', $sale->id, $sale->serviceName->in('fr'), [
                'total' => $sale->total,
                'refunded' => $amount,
                'paymentMethod' => $order->paymentMethod->value,
            ]);
            $cache = [];

            return $this->view($order, $cancelled, $cache);
        });
    }

    /**
     * Rembourse après coup une vente annulée sans remboursement.
     *
     * @throws NotFoundException `sale_not_found`
     * @throws ConflictException `sale_not_refundable`
     * @throws UnprocessableException `refund_refused`
     * @throws ServiceUnavailableException `payment_unavailable`
     */
    public function refundCancelled(string $saleId): SaleView
    {
        [$order, $sale] = $this->find($saleId);
        // Hors transaction, comme à l'annulation ; nul si la vente n'a pas été encaissée par Stripe.
        $refund = self::isKept($sale) ? $this->refund($order, $sale) : null;
        if ($refund === null) {
            throw new ConflictException('sale_not_refundable');
        }

        return $this->transaction->run(function () use ($saleId, $refund): SaleView {
            $this->orders->lockSale($saleId);
            [$order, $sale] = $this->find($saleId);
            if (!self::isKept($sale)) {
                throw new ConflictException('sale_not_refundable');
            }
            $followUp = $sale->followUp;
            $refunded = $sale->with(SaleStatus::Cancelled, new SaleFollowUp(
                $followUp->assigneeId,
                $followUp->note,
                $followUp->returnedAt,
                $followUp->cancelledAt,
                $refund->id,
                RefundStatus::fromStripe($refund->status),
                $sale->total,
            ));
            $this->orders->updateSale($refunded);
            $this->audit->record(AuditAction::SaleRefunded, 'sale', $sale->id, $sale->serviceName->in('fr'), [
                'total' => $sale->total,
                'refunded' => $sale->total,
            ]);
            $cache = [];

            return $this->view($order, $refunded, $cache);
        });
    }

    /** Annulée, et rien n'a encore été demandé à Stripe. */
    private static function isKept(Sale $sale): bool
    {
        return $sale->status === SaleStatus::Cancelled && $sale->followUp->refundStatus === null;
    }

    /** Nul : rien n'a été encaissé par Stripe, il n'y a rien à y rembourser. */
    private function refund(Order $order, Sale $sale): ?RefundState
    {
        if ($order->paymentMethod !== PaymentMethod::Online || $order->paymentStatus !== PaymentStatus::Paid) {
            return null;
        }
        if ($order->paymentIntentId === null) {
            throw new UnprocessableException('refund_refused');
        }
        try {
            $secretKey = $this->integrations->values('stripe')['secretKey'] ?? '';
        } catch (NotFoundException) {
            throw new ServiceUnavailableException('payment_unavailable');
        }

        return $this->checkout->refund($secretKey, $order->paymentIntentId, (int) round($sale->total * 100), $sale->id);
    }

    /** @return array{Order, Sale} */
    private function find(string $saleId): array
    {
        $order = $this->orders->findBySaleId($saleId) ?? throw new NotFoundException('sale_not_found');
        $sale = array_find($order->sales, static fn(Sale $s): bool => $s->id === $saleId) ?? throw new NotFoundException('sale_not_found');

        return [$order, $sale];
    }

    private static function isOpen(Sale $sale): bool
    {
        return $sale->status === SaleStatus::Accepted || $sale->status === SaleStatus::Done;
    }

    /** @param array<string, mixed> $cache lectures déjà faites, pour une même liste */
    private function view(Order $order, Sale $sale, array &$cache): SaleView
    {
        $reservation = $this->cached($cache, 'r' . $order->reservationId, fn(): ?Reservation => $this->reservations->find($order->reservationId), Reservation::class);
        $property = $this->cached($cache, 'p' . $sale->propertyId, fn(): ?Property => $this->properties->find($sale->propertyId), Property::class);
        $ownerId = $reservation?->ownerId;
        $owner = $ownerId === null ? null : $this->cached($cache, 'o' . $ownerId, fn(): ?Owner => $this->owners->find($ownerId), Owner::class);
        $assigneeId = $sale->followUp->assigneeId;
        $assignee = $assigneeId === null ? null : $this->cached($cache, 'u' . $assigneeId, fn(): ?User => $this->users->find($assigneeId), User::class);

        $stock = [];
        foreach ($sale->stock as $itemId => $quantity) {
            $item = $this->cached($cache, 's' . $itemId, fn(): ?StockItem => $this->stockItems->find($itemId), StockItem::class);
            $stock[] = ['itemId' => (string) $itemId, 'name' => $item === null ? '' : $item->name, 'quantity' => $quantity];
        }

        return new SaleView($sale, $order, $reservation, $property, $owner, $assignee, self::executionAt($sale, $reservation), $stock);
    }

    /**
     * @template T of object
     *
     * @param array<string, mixed> $cache
     * @param callable(): ?T $read
     * @param class-string<T> $class
     *
     * @return ?T
     */
    private function cached(array &$cache, string $key, callable $read, string $class): ?object
    {
        if (!array_key_exists($key, $cache)) {
            $cache[$key] = $read();
        }
        $value = $cache[$key];

        return $value instanceof $class ? $value : null;
    }

    /**
     * Quand s'en occuper, sur les dates **actuelles** du séjour : une réservation déplacée chez Guesty déplace la prestation.
     * « Pendant le séjour » est à préparer **dès l'arrivée** (au départ, il serait trop tard).
     */
    private static function executionAt(Sale $sale, ?Reservation $reservation): \DateTimeImmutable
    {
        if ($reservation === null) {
            return $sale->executionAt;
        }

        return match ($sale->moment) {
            ServiceMoment::BeforeArrival, ServiceMoment::Arrival, ServiceMoment::During => $reservation->checkIn,
            ServiceMoment::Departure => $reservation->checkOut,
        };
    }
}
