<?php

declare(strict_types=1);

namespace Casamiza\Domain\Stock;

/** Unités libres de chaque matériel pour un séjour donné (voir `StockAvailabilityService`). Jamais exposé au voyageur tel quel. */
final readonly class StockAvailability
{
    /** @param array<string, int> $free unités libres par identifiant de matériel */
    public function __construct(private array $free) {}

    /** Unités libres d'un matériel ; un matériel inconnu ou supprimé n'a rien de libre. */
    public function freeUnits(string $stockItemId): int
    {
        return $this->free[$stockItemId] ?? 0;
    }

    /** Combien de fois ce besoin tient dans le stock libre ; nul = pas de limite (aucun matériel lié). */
    public function timesFits(StockDemand $demand): ?int
    {
        if ($demand->isEmpty()) {
            return null;
        }
        $times = PHP_INT_MAX;
        foreach ($demand->units() as $item => $needed) {
            $times = min($times, intdiv($this->freeUnits($item), max(1, $needed)));
        }

        return $times;
    }
}
