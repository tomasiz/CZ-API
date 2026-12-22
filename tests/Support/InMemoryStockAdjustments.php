<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Stock\StockAdjustment;
use Casamiza\Domain\Stock\StockAdjustmentRepositoryInterface;
use Casamiza\Shared\TenantContext;

/** Historique du matériel en mémoire, borné au tenant courant. */
final class InMemoryStockAdjustments implements StockAdjustmentRepositoryInterface
{
    /** @var list<array{tenant: string, adjustment: StockAdjustment}> */
    public array $rows = [];

    public function __construct(private readonly TenantContext $context) {}

    public function add(StockAdjustment $adjustment): void
    {
        $this->rows[] = ['tenant' => $this->context->id(), 'adjustment' => $adjustment];
    }

    public function forItem(string $stockItemId): array
    {
        $found = [];
        foreach ($this->rows as $row) {
            if ($row['tenant'] === $this->context->id() && $row['adjustment']->stockItemId === $stockItemId) {
                $found[] = $row['adjustment'];
            }
        }

        return array_reverse($found);
    }
}
