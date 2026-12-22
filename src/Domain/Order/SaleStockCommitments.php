<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use Casamiza\Domain\Stock\StockCommitmentsInterface;
use Casamiza\Domain\Stock\StockPeriod;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/** Ce que les ventes engagent d'un matériel, en jours calendaires dans le fuseau de chaque logement. */
final readonly class SaleStockCommitments implements StockCommitmentsInterface
{
    private const DEFAULT_TIMEZONE = 'Europe/Paris';

    public function __construct(
        private OrderRepositoryInterface $orders,
        private ClockInterface $clock,
    ) {}

    public function periodsFrom(string $stockItemId, int $fromDay, ?string $ignoreHoldsOf = null): array
    {
        // Un jour de marge : le jour local du départ peut différer de son jour UTC. Le tri exact se fait ensuite.
        $after = new DateTimeImmutable(StockPeriod::dateOf($fromDay - 1) . ' 00:00:00 UTC');

        $periods = [];
        foreach ($this->orders->committedStock($stockItemId, $after, $this->clock->now(), $ignoreHoldsOf) as $row) {
            $zone = new DateTimeZone($row->timezone ?? self::DEFAULT_TIMEZONE);
            $period = StockPeriod::fromStay($row->reservationId, $row->checkIn->setTimezone($zone), $row->checkOut->setTimezone($zone), $row->quantity);
            if ($period->endDay > $fromDay) {
                $periods[] = $period;
            }
        }

        return $periods;
    }
}
