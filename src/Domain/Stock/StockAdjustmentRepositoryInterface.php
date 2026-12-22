<?php

declare(strict_types=1);

namespace Casamiza\Domain\Stock;

/** Historique des changements de quantité du tenant courant (ajout seul). */
interface StockAdjustmentRepositoryInterface
{
    public function add(StockAdjustment $adjustment): void;

    /** @return list<StockAdjustment> du plus récent au plus ancien */
    public function forItem(string $stockItemId): array;
}
