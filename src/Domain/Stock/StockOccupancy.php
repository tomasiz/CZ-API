<?php

declare(strict_types=1);

namespace Casamiza\Domain\Stock;

/**
 * Calcul d'occupation d'un matériel, **sans accès aux données** (balayage par jour).
 *
 * L'occupation à retenir est le **maximum de ce qui est occupé au même moment**, pas la somme des séjours qui se chevauchent :
 * avec 2 unités, un séjour du 1 au 3, un du 5 au 7 et une demande du 2 au 6, la somme donne 3 alors qu'il n'y en a jamais
 * plus de 2 en usage.
 */
final class StockOccupancy
{
    /**
     * Plus grande quantité occupée en même temps sur les jours `[fromDay, toDay)` ; sans borne, sur toute la durée des périodes.
     *
     * @param list<StockPeriod> $periods
     */
    public static function peak(array $periods, ?int $fromDay = null, ?int $toDay = null): int
    {
        $peak = 0;
        foreach (self::boundaries($periods, $fromDay, $toDay) as $day) {
            $peak = max($peak, self::loadOn($periods, $day));
        }

        return $peak;
    }

    /**
     * Unités encore libres sur `[fromDay, toDay)` pour un total donné : `total − pic`, jamais négatif.
     *
     * @param list<StockPeriod> $periods
     */
    public static function available(int $total, array $periods, int $fromDay, int $toDay): int
    {
        return max(0, $total - self::peak($periods, $fromDay, $toDay));
    }

    /**
     * Les périodes qui participent à un dépassement de `$capacity` (au moins un jour où la charge dépasse la capacité),
     * dans l'ordre d'arrivée. Sert à expliquer pourquoi une quantité est refusée.
     *
     * @param list<StockPeriod> $periods
     * @return list<StockPeriod>
     */
    public static function overloaded(array $periods, int $capacity): array
    {
        $guilty = [];
        foreach (self::boundaries($periods, null, null) as $day) {
            if (self::loadOn($periods, $day) <= $capacity) {
                continue;
            }
            foreach ($periods as $index => $period) {
                if ($period->occupiesDay($day)) {
                    $guilty[$index] = $period;
                }
            }
        }
        ksort($guilty);
        $result = array_values($guilty);
        usort($result, static fn(StockPeriod $a, StockPeriod $b): int => [$a->startDay, $a->endDay, $a->reservationId] <=> [$b->startDay, $b->endDay, $b->reservationId]);

        return $result;
    }

    /**
     * Les jours où la charge peut changer (arrivées) et le début de la fenêtre : la charge maximale est atteinte sur l'un d'eux.
     *
     * @param list<StockPeriod> $periods
     * @return list<int>
     */
    private static function boundaries(array $periods, ?int $fromDay, ?int $toDay): array
    {
        $days = [];
        foreach ($periods as $period) {
            $days[$period->startDay] = true;
        }
        if ($fromDay !== null) {
            $days[$fromDay] = true;
        }
        $days = array_keys($days);
        if ($fromDay !== null) {
            $days = array_filter($days, static fn(int $day): bool => $day >= $fromDay);
        }
        if ($toDay !== null) {
            $days = array_filter($days, static fn(int $day): bool => $day < $toDay);
        }
        sort($days);

        return $days;
    }

    /** @param list<StockPeriod> $periods */
    private static function loadOn(array $periods, int $day): int
    {
        $load = 0;
        foreach ($periods as $period) {
            if ($period->occupiesDay($day)) {
                $load += $period->quantity;
            }
        }

        return $load;
    }
}
