<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Order\CommittedStock;
use Casamiza\Domain\Order\Order;
use Casamiza\Domain\Order\OrderOrigin;
use Casamiza\Domain\Order\OrderRepositoryInterface;
use Casamiza\Domain\Order\PaymentStatus;
use Casamiza\Domain\Order\Sale;
use Casamiza\Domain\Order\SaleStatus;
use Casamiza\Shared\TenantContext;
use DateTimeImmutable;

/** Même contrat que `PdoOrderRepository`, borné au tenant courant. */
final class InMemoryOrders implements OrderRepositoryInterface
{
    /** @var array<string, array{tenant: string, order: Order}> */
    private array $rows = [];

    public function __construct(
        private readonly TenantContext $context,
        private readonly InMemoryReservations $reservations,
        private readonly InMemoryProperties $properties,
    ) {}

    public function add(Order $order): void
    {
        $this->rows[$order->id] = ['tenant' => $this->context->id(), 'order' => $order];
    }

    public function find(string $id): ?Order
    {
        $row = $this->rows[$id] ?? null;

        return $row !== null && $row['tenant'] === $this->context->id() ? $row['order'] : null;
    }

    /** @return list<Order> */
    public function all(): array
    {
        $mine = array_filter($this->rows, fn(array $row): bool => $row['tenant'] === $this->context->id());

        return array_values(array_map(static fn(array $row): Order => $row['order'], $mine));
    }

    public function forReservation(string $reservationId): array
    {
        return array_reverse(array_values(array_filter($this->all(), static fn(Order $o): bool => $o->reservationId === $reservationId)));
    }

    public function sold(): array
    {
        return array_reverse(array_values(array_filter(
            $this->all(),
            static fn(Order $o): bool => $o->paidAt !== null || $o->origin === OrderOrigin::Manual,
        )));
    }

    public function findBySaleId(string $saleId): ?Order
    {
        return array_find($this->all(), static fn(Order $o): bool => array_any($o->sales, static fn(Sale $s): bool => $s->id === $saleId));
    }

    public function findByRefundId(string $refundId): ?Order
    {
        return array_find(
            $this->all(),
            static fn(Order $o): bool => array_any($o->sales, static fn(Sale $s): bool => $s->followUp->refundId === $refundId),
        );
    }

    public function lockSale(string $saleId): void {}

    public function updateSale(Sale $sale): void
    {
        $order = $this->findBySaleId($sale->id);
        if ($order !== null) {
            $sales = array_map(static fn(Sale $s): Sale => $s->id === $sale->id ? $sale : $s, $order->sales);
            $this->replace($order, $order->paymentStatus, $order->checkoutSessionId, $sales);
        }
    }

    public function awaitingWithSession(DateTimeImmutable $expiredBefore): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn(Order $o): bool => $o->paymentStatus === PaymentStatus::Awaiting && $o->checkoutSessionId !== null
                && $o->expiresAt !== null && $o->expiresAt < $expiredBefore,
        ));
    }

    public function markPaid(string $orderId, ?string $paymentIntentId, DateTimeImmutable $paidAt): bool
    {
        $order = $this->find($orderId);
        if ($order === null || $order->paymentStatus === PaymentStatus::Paid) {
            return false;
        }
        $sales = array_map(static fn(Sale $s): Sale => $s->status === SaleStatus::Pending ? $s->withStatus(SaleStatus::Accepted) : $s, $order->sales);
        $this->replace($order, PaymentStatus::Paid, $order->checkoutSessionId, $sales, $paymentIntentId, $paidAt);

        return true;
    }

    public function lockReservation(string $reservationId): void {}

    public function awaitingCartOrders(string $reservationId): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn(Order $o): bool => $o->reservationId === $reservationId && $o->origin === OrderOrigin::GuestApp
                && $o->paymentStatus === PaymentStatus::Awaiting && $o->expiresAt !== null,
        ));
    }

    public function attachSession(string $orderId, string $sessionId): bool
    {
        $order = $this->find($orderId);
        if ($order === null || $order->paymentStatus !== PaymentStatus::Awaiting) {
            return false;
        }
        $this->replace($order, $order->paymentStatus, $sessionId);

        return true;
    }

    public function close(string $orderId, PaymentStatus $status): void
    {
        $order = $this->find($orderId);
        if ($order !== null && $order->paymentStatus === PaymentStatus::Awaiting) {
            $this->replace($order, $status, $order->checkoutSessionId);
        }
    }

    public function committedStock(string $stockItemId, DateTimeImmutable $checkOutAfter, DateTimeImmutable $now, ?string $ignoreHoldsOf = null): array
    {
        $units = [];
        foreach ($this->all() as $order) {
            foreach ($order->sales as $sale) {
                $held = $sale->status === SaleStatus::Pending && $order->paymentStatus === PaymentStatus::Awaiting
                    && $order->expiresAt !== null && $order->expiresAt > $now && $order->reservationId !== $ignoreHoldsOf;
                if (($held || $sale->status === SaleStatus::Accepted || $sale->status === SaleStatus::Done) && isset($sale->stock[$stockItemId])) {
                    $units[$order->reservationId] = ($units[$order->reservationId] ?? 0) + $sale->stock[$stockItemId];
                }
            }
        }

        $found = [];
        foreach ($units as $reservationId => $quantity) {
            $reservation = $this->reservations->find((string) $reservationId);
            if ($reservation === null || $reservation->isArchived() || $reservation->checkOut <= $checkOutAfter) {
                continue;
            }
            $found[] = new CommittedStock(
                $reservation->id,
                $reservation->checkIn,
                $reservation->checkOut,
                $this->properties->find($reservation->propertyId)?->guide->timezone,
                $quantity,
            );
        }

        return $found;
    }

    /** @param ?list<Sale> $sales */
    private function replace(Order $order, PaymentStatus $status, ?string $sessionId, ?array $sales = null, ?string $intent = null, ?DateTimeImmutable $paidAt = null): void
    {
        $this->rows[$order->id]['order'] = new Order(
            $order->id,
            $order->reservationId,
            $order->origin,
            $order->paymentMethod,
            $status,
            $order->amount,
            $sessionId,
            $order->expiresAt,
            $order->createdAt,
            $sales ?? $order->sales,
            $intent ?? $order->paymentIntentId,
            $paidAt ?? $order->paidAt,
        );
    }
}
