<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Persistence;

use Casamiza\Domain\Order\CommittedStock;
use Casamiza\Domain\Order\Order;
use Casamiza\Domain\Order\OrderOrigin;
use Casamiza\Domain\Order\OrderRepositoryInterface;
use Casamiza\Domain\Order\PaymentMethod;
use Casamiza\Domain\Order\PaymentStatus;
use Casamiza\Domain\Order\RefundStatus;
use Casamiza\Domain\Order\Sale;
use Casamiza\Domain\Order\SaleFollowUp;
use Casamiza\Domain\Order\SaleStatus;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\ServiceMoment;
use DateTimeImmutable;

/** `orders`, ses `sales` et leurs `sale_stock_lines`, toujours bornées au tenant courant. */
final class PdoOrderRepository extends BaseRepository implements OrderRepositoryInterface
{
    protected function table(): string
    {
        return 'orders';
    }

    public function add(Order $order): void
    {
        $this->insertRow([
            'id' => $order->id,
            'reservation_id' => $order->reservationId,
            'origin' => $order->origin->value,
            'payment_method' => $order->paymentMethod->value,
            'payment_status' => $order->paymentStatus->value,
            'amount' => $order->amount,
            'checkout_session_id' => $order->checkoutSessionId,
            'expires_at' => $order->expiresAt === null ? null : DbDate::toDb($order->expiresAt),
            'created_at' => DbDate::toDb($order->createdAt),
        ]);

        $insertSale = $this->pdo()->prepare(
            'INSERT INTO sales (id, tenant_id, order_id, reservation_id, property_id, service_id, option_id, status, service_name, option_label,
                option_time, quantity, fixed_price, unit_price, min_nights, total, vat_rate, moment, execution_at, created_at)
             VALUES (:id, :tenant_id, :order_id, :reservation_id, :property_id, :service_id, :option_id, :status, :service_name, :option_label,
                :option_time, :quantity, :fixed_price, :unit_price, :min_nights, :total, :vat_rate, :moment, :execution_at, :created_at)',
        );
        $insertStock = $this->pdo()->prepare(
            'INSERT INTO sale_stock_lines (tenant_id, sale_id, stock_item_id, quantity) VALUES (:tenant_id, :sale_id, :stock_item_id, :quantity)',
        );
        foreach ($order->sales as $sale) {
            $insertSale->execute([
                'id' => $sale->id,
                'tenant_id' => $this->tenant->id(),
                'order_id' => $order->id,
                'reservation_id' => $order->reservationId,
                'property_id' => $sale->propertyId,
                'service_id' => $sale->serviceId,
                'option_id' => $sale->optionId,
                'status' => $sale->status->value,
                'service_name' => $sale->serviceName->toJson(),
                'option_label' => $sale->optionLabel->toJson(),
                'option_time' => $sale->optionTime,
                'quantity' => $sale->quantity,
                'fixed_price' => $sale->fixedPrice,
                'unit_price' => $sale->unitPrice,
                'min_nights' => $sale->minNights,
                'total' => $sale->total,
                'vat_rate' => $sale->vatRate,
                'moment' => $sale->moment->value,
                'execution_at' => DbDate::toDb($sale->executionAt),
                'created_at' => DbDate::toDb($order->createdAt),
            ]);
            foreach ($sale->stock as $stockItemId => $quantity) {
                $insertStock->execute([
                    'tenant_id' => $this->tenant->id(),
                    'sale_id' => $sale->id,
                    'stock_item_id' => $stockItemId,
                    'quantity' => $quantity,
                ]);
            }
        }
    }

    public function find(string $id): ?Order
    {
        $row = $this->findRow($id);

        return $row === null ? null : $this->hydrate($row);
    }

    public function forReservation(string $reservationId): array
    {
        return array_map($this->hydrate(...), $this->select('*', 'reservation_id = :reservation', ['reservation' => $reservationId], 'ORDER BY created_at DESC, id DESC'));
    }

    public function sold(): array
    {
        return array_map($this->hydrate(...), $this->select(
            '*',
            "(paid_at IS NOT NULL OR origin = 'manual')",
            [],
            'ORDER BY created_at DESC, id DESC',
        ));
    }

    public function findBySaleId(string $saleId): ?Order
    {
        return $this->findByQuery('SELECT order_id FROM sales WHERE tenant_id = :tenant AND id = :value', $saleId);
    }

    public function findByRefundId(string $refundId): ?Order
    {
        return $this->findByQuery('SELECT order_id FROM sales WHERE tenant_id = :tenant AND refund_id = :value LIMIT 1', $refundId);
    }

    public function lockSale(string $saleId): void
    {
        $statement = $this->pdo()->prepare('SELECT id FROM sales WHERE tenant_id = :tenant AND id = :id FOR UPDATE');
        $statement->execute(['tenant' => $this->tenant->id(), 'id' => $saleId]);
    }

    public function updateSale(Sale $sale): void
    {
        $followUp = $sale->followUp;
        $this->pdo()->prepare(
            'UPDATE sales SET status = :status, assignee_user_id = :assignee, note = :note, returned_at = :returned_at,
                cancelled_at = :cancelled_at, refund_id = :refund_id, refund_status = :refund_status, refunded_amount = :refunded
             WHERE tenant_id = :tenant AND id = :id',
        )->execute([
            'status' => $sale->status->value,
            'assignee' => $followUp->assigneeId,
            'note' => $followUp->note,
            'returned_at' => $followUp->returnedAt === null ? null : DbDate::toDb($followUp->returnedAt),
            'cancelled_at' => $followUp->cancelledAt === null ? null : DbDate::toDb($followUp->cancelledAt),
            'refund_id' => $followUp->refundId,
            'refund_status' => $followUp->refundStatus?->value,
            'refunded' => $followUp->refundedAmount,
            'tenant' => $this->tenant->id(),
            'id' => $sale->id,
        ]);
    }

    private function findByQuery(string $sql, string $value): ?Order
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute(['tenant' => $this->tenant->id(), 'value' => $value]);
        $orderId = $statement->fetchColumn();

        return is_string($orderId) ? $this->find($orderId) : null;
    }

    public function awaitingWithSession(DateTimeImmutable $expiredBefore): array
    {
        return array_map($this->hydrate(...), $this->select(
            '*',
            "payment_status = 'awaiting' AND checkout_session_id IS NOT NULL AND expires_at < :before",
            ['before' => DbDate::toDb($expiredBefore)],
            'ORDER BY created_at, id',
        ));
    }

    public function markPaid(string $orderId, ?string $paymentIntentId, DateTimeImmutable $paidAt): bool
    {
        $order = $this->pdo()->prepare(
            "UPDATE orders SET payment_status = 'paid', payment_intent_id = :intent, paid_at = :paid_at
             WHERE tenant_id = :tenant AND id = :id AND payment_status <> 'paid'",
        );
        $order->execute(['intent' => $paymentIntentId, 'paid_at' => DbDate::toDb($paidAt), 'tenant' => $this->tenant->id(), 'id' => $orderId]);
        if ($order->rowCount() !== 1) {
            return false;
        }
        $this->pdo()->prepare("UPDATE sales SET status = 'accepted' WHERE tenant_id = :tenant AND order_id = :id AND status = 'pending'")
            ->execute(['tenant' => $this->tenant->id(), 'id' => $orderId]);

        return true;
    }

    public function lockReservation(string $reservationId): void
    {
        $statement = $this->pdo()->prepare('SELECT id FROM reservations WHERE tenant_id = :tenant AND id = :id FOR UPDATE');
        $statement->execute(['tenant' => $this->tenant->id(), 'id' => $reservationId]);
    }

    public function awaitingCartOrders(string $reservationId): array
    {
        return array_map($this->hydrate(...), $this->select(
            '*',
            "reservation_id = :reservation AND payment_status = 'awaiting' AND origin = 'guest-app' AND expires_at IS NOT NULL",
            ['reservation' => $reservationId],
            'ORDER BY created_at, id',
        ));
    }

    public function attachSession(string $orderId, string $sessionId): bool
    {
        $statement = $this->pdo()->prepare(
            "UPDATE orders SET checkout_session_id = :session WHERE tenant_id = :tenant AND id = :id AND payment_status = 'awaiting'",
        );
        $statement->execute(['session' => $sessionId, 'tenant' => $this->tenant->id(), 'id' => $orderId]);

        return $statement->rowCount() === 1;
    }

    public function close(string $orderId, PaymentStatus $status): void
    {
        $statement = $this->pdo()->prepare(
            "UPDATE orders SET payment_status = :status WHERE tenant_id = :tenant AND id = :id AND payment_status = 'awaiting'",
        );
        $statement->execute(['status' => $status->value, 'tenant' => $this->tenant->id(), 'id' => $orderId]);
    }

    public function committedStock(string $stockItemId, DateTimeImmutable $checkOutAfter, DateTimeImmutable $now, ?string $ignoreHoldsOf = null): array
    {
        $statement = $this->pdo()->prepare(
            "SELECT r.id AS reservation_id, r.check_in, r.check_out, JSON_UNQUOTE(JSON_EXTRACT(p.guide, '$.timezone')) AS timezone, SUM(l.quantity) AS quantity
             FROM sale_stock_lines l
             JOIN sales s ON s.tenant_id = l.tenant_id AND s.id = l.sale_id
             JOIN orders o ON o.tenant_id = s.tenant_id AND o.id = s.order_id
             JOIN reservations r ON r.tenant_id = s.tenant_id AND r.id = s.reservation_id
             JOIN properties p ON p.tenant_id = r.tenant_id AND p.id = r.property_id
             WHERE l.tenant_id = :tenant AND l.stock_item_id = :item AND r.archived_at IS NULL AND r.check_out > :after
               AND (s.status IN ('accepted', 'done')
                    OR (s.status = 'pending' AND o.payment_status = 'awaiting' AND o.expires_at > :now AND o.reservation_id <> :ignored))
             GROUP BY r.id, r.check_in, r.check_out, p.id",
        );
        $statement->execute([
            'tenant' => $this->tenant->id(),
            'item' => $stockItemId,
            'after' => DbDate::toDb($checkOutAfter),
            'now' => DbDate::toDb($now),
            'ignored' => $ignoreHoldsOf ?? '',
        ]);

        return array_map(static function (array $row): CommittedStock {
            $timezone = $row['timezone'];

            return new CommittedStock(
                (string) $row['reservation_id'],
                DbDate::fromDb($row['check_in']),
                DbDate::fromDb($row['check_out']),
                is_string($timezone) && $timezone !== '' && $timezone !== 'null' ? $timezone : null,
                (int) $row['quantity'],
            );
        }, array_values($statement->fetchAll()));
    }

    /** @param array<array-key, mixed> $row */
    private function hydrate(array $row): Order
    {
        return new Order(
            (string) $row['id'],
            (string) $row['reservation_id'],
            OrderOrigin::from((string) $row['origin']),
            PaymentMethod::from((string) $row['payment_method']),
            PaymentStatus::from((string) $row['payment_status']),
            (float) $row['amount'],
            $row['checkout_session_id'] === null ? null : (string) $row['checkout_session_id'],
            DbDate::fromDbOrNull($row['expires_at']),
            DbDate::fromDb($row['created_at']),
            $this->salesOf((string) $row['id']),
            $row['payment_intent_id'] === null ? null : (string) $row['payment_intent_id'],
            DbDate::fromDbOrNull($row['paid_at']),
        );
    }

    /** @return list<Sale> */
    private function salesOf(string $orderId): array
    {
        $statement = $this->pdo()->prepare('SELECT * FROM sales WHERE tenant_id = :tenant AND order_id = :order ORDER BY id');
        $statement->execute(['tenant' => $this->tenant->id(), 'order' => $orderId]);
        $lines = $this->pdo()->prepare('SELECT stock_item_id, quantity FROM sale_stock_lines WHERE tenant_id = :tenant AND sale_id = :sale');

        $sales = [];
        foreach ($statement->fetchAll() as $row) {
            $lines->execute(['tenant' => $this->tenant->id(), 'sale' => $row['id']]);
            $stock = [];
            foreach ($lines->fetchAll() as $line) {
                $stock[(string) $line['stock_item_id']] = (int) $line['quantity'];
            }
            $sales[] = new Sale(
                (string) $row['id'],
                (string) $row['property_id'],
                (string) $row['service_id'],
                $row['option_id'] === null ? null : (string) $row['option_id'],
                SaleStatus::from((string) $row['status']),
                LocalizedText::fromJson($row['service_name']),
                LocalizedText::fromJson($row['option_label']),
                $row['option_time'] === null ? null : (string) $row['option_time'],
                (int) $row['quantity'],
                (float) $row['fixed_price'],
                (float) $row['unit_price'],
                (int) $row['min_nights'],
                (float) $row['total'],
                (float) $row['vat_rate'],
                ServiceMoment::from((string) $row['moment']),
                DbDate::fromDb($row['execution_at']),
                $stock,
                new SaleFollowUp(
                    $row['assignee_user_id'] === null ? null : (string) $row['assignee_user_id'],
                    (string) $row['note'],
                    DbDate::fromDbOrNull($row['returned_at']),
                    DbDate::fromDbOrNull($row['cancelled_at']),
                    $row['refund_id'] === null ? null : (string) $row['refund_id'],
                    $row['refund_status'] === null ? null : RefundStatus::from((string) $row['refund_status']),
                    (float) $row['refunded_amount'],
                ),
            );
        }

        return $sales;
    }
}
