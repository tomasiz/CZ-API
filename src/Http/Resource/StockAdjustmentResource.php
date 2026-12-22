<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Stock\StockAdjustment;

/** Ligne de l'historique d'un matériel (`userId` : le front retrouve le nom dans l'équipe). */
final class StockAdjustmentResource
{
    /** @return array<string, mixed> */
    public static function toArray(StockAdjustment $a): array
    {
        return [
            'id' => $a->id,
            'delta' => $a->delta,
            'reason' => $a->reason->value,
            'quantityBefore' => $a->quantityBefore,
            'quantityAfter' => $a->quantityAfter,
            'note' => $a->note,
            'userId' => $a->userId,
            'createdAt' => $a->createdAt->format('c'),
        ];
    }
}
