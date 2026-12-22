<?php

declare(strict_types=1);

namespace Casamiza\Domain\Stock;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Matériel encore libre pour un séjour, calculé **par lot** : une seule lecture du matériel et des engagements pour tout le
 * catalogue d'un voyageur (`forStay` renvoie un objet qui mémorise les unités libres de chaque matériel).
 *
 * Libre = total − occupation maximale simultanée sur `[arrivée, départ + tampon)`, jours dans le fuseau du logement (voir
 * `StockOccupancy`). Ne réserve rien : c'est la commande qui retient le matériel (`Domain\Order`).
 */
final readonly class StockAvailabilityService
{
    public function __construct(
        private StockItemRepositoryInterface $items,
        private StockCommitmentsInterface $commitments,
    ) {}

    public function forStay(DateTimeImmutable $checkIn, DateTimeImmutable $checkOut, string $timezone, ?string $ignoreHoldsOf = null): StockAvailability
    {
        $zone = new DateTimeZone($timezone);
        $start = StockPeriod::dayOf($checkIn->setTimezone($zone));
        $end = StockPeriod::dayOf($checkOut->setTimezone($zone));

        $free = [];
        foreach ($this->items->all() as $item) {
            $periods = array_map(
                static fn(StockPeriod $p): StockPeriod => $p->withBuffer($item->bufferDays),
                // Le tampon n'est pas connu du port : on recule la date de ce tampon pour garder un séjour terminé juste avant.
                $this->commitments->periodsFrom($item->id, $start - $item->bufferDays, $ignoreHoldsOf),
            );
            $free[$item->id] = StockOccupancy::available($item->quantity, $periods, $start, $end + $item->bufferDays);
        }

        return new StockAvailability($free);
    }
}
