<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Persistence;

use Casamiza\Domain\Stock\StockAdjustment;
use Casamiza\Domain\Stock\StockAdjustmentReason;
use Casamiza\Domain\Stock\StockAdjustmentRepositoryInterface;

final class PdoStockAdjustmentRepository extends BaseRepository implements StockAdjustmentRepositoryInterface
{
    protected function table(): string
    {
        return 'stock_adjustments';
    }

    public function add(StockAdjustment $a): void
    {
        $this->insertRow([
            'id' => $a->id,
            'stock_item_id' => $a->stockItemId,
            'delta' => $a->delta,
            'reason' => $a->reason->value,
            'quantity_before' => $a->quantityBefore,
            'quantity_after' => $a->quantityAfter,
            'note' => $a->note,
            'user_id' => $a->userId,
            'created_at' => DbDate::toDb($a->createdAt),
        ]);
    }

    public function forItem(string $stockItemId): array
    {
        return array_map(static fn(array $row): StockAdjustment => new StockAdjustment(
            (string) $row['id'],
            (string) $row['stock_item_id'],
            (int) $row['delta'],
            StockAdjustmentReason::from((string) $row['reason']),
            (int) $row['quantity_before'],
            (int) $row['quantity_after'],
            $row['note'] === null ? null : (string) $row['note'],
            $row['user_id'] === null ? null : (string) $row['user_id'],
            DbDate::fromDb($row['created_at']),
        ), $this->select('*', 'stock_item_id = :item', ['item' => $stockItemId], 'ORDER BY created_at DESC, id DESC'));
    }
}
