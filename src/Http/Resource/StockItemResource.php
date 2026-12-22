<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Stock\StockItem;

/** Matériel vu par l'administration. */
final class StockItemResource
{
    /** @return array<string, mixed> */
    public static function toArray(StockItem $item, int $inUse = 0): array
    {
        return [
            'id' => $item->id,
            'name' => $item->name,
            'quantity' => $item->quantity,
            'bufferDays' => $item->bufferDays,
            // Unités en usage aujourd'hui (séjours en cours, tampon compris) : lecture seule
            'inUse' => $inUse,
        ];
    }
}
