<?php

declare(strict_types=1);

namespace Casamiza\Domain\Stock;

use DateTimeImmutable;

/** Ligne de l'historique d'un matériel (ajout seul). */
final readonly class StockAdjustment
{
    public function __construct(
        public string $id,
        public string $stockItemId,
        public int $delta,
        public StockAdjustmentReason $reason,
        public int $quantityBefore,
        public int $quantityAfter,
        public ?string $note,
        public ?string $userId,
        public DateTimeImmutable $createdAt,
    ) {}
}
