<?php

declare(strict_types=1);

namespace Casamiza\Tests\Stock;

use Casamiza\Domain\Stock\StockOccupancy;
use Casamiza\Domain\Stock\StockPeriod;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/** Calcul d'occupation d'un matériel : maximum simultané (pas la somme), départ exclu, tampon, dépassements. */
final class StockOccupancyTest extends TestCase
{
    private static function stay(string $id, int $from, int $to, int $quantity = 1, int $buffer = 0): StockPeriod
    {
        return new StockPeriod($id, $from, $to, $quantity, $buffer);
    }

    public function testPeakIsTheSimultaneousMaximumNotTheSum(): void
    {
        $periods = [self::stay('a', 1, 3), self::stay('b', 5, 7)];

        self::assertSame(1, StockOccupancy::peak($periods), 'Deux séjours qui ne se touchent pas ne s\'additionnent pas.');
        // Demande du 2 au 6 avec 2 unités : A (1-3) puis B (5-7) ne sont jamais ensemble, il en reste 1.
        self::assertSame(1, StockOccupancy::available(2, $periods, 2, 6));
        self::assertSame(0, StockOccupancy::available(1, $periods, 2, 6));
    }

    public function testOverlappingStaysAdd(): void
    {
        $periods = [self::stay('a', 1, 5, 2), self::stay('b', 3, 7, 1)];

        self::assertSame(3, StockOccupancy::peak($periods));
        self::assertSame(2, StockOccupancy::peak($periods, 1, 3), 'La fenêtre [1, 3) ne voit que A.');
    }

    public function testDepartureDayIsFreeForTheNextArrival(): void
    {
        self::assertSame(1, StockOccupancy::peak([self::stay('a', 1, 3), self::stay('b', 3, 5)]));
    }

    public function testBufferKeepsTheItemBusyAfterDeparture(): void
    {
        self::assertSame(2, StockOccupancy::peak([self::stay('a', 1, 3, 1, 1), self::stay('b', 3, 5)]));
        self::assertSame(1, StockOccupancy::peak([self::stay('a', 1, 3, 1, 1), self::stay('b', 4, 5)]));
    }

    public function testAvailabilityNeverGoesNegative(): void
    {
        self::assertSame(0, StockOccupancy::available(1, [self::stay('a', 1, 5, 3)], 1, 5));
        self::assertSame(4, StockOccupancy::available(4, [], 1, 5));
    }

    public function testOverloadedReturnsOnlyTheStaysInvolvedInAnExcess(): void
    {
        $periods = [self::stay('far', 10, 12), self::stay('b', 2, 5), self::stay('a', 1, 4)];

        $overloaded = StockOccupancy::overloaded($periods, 1);

        self::assertSame(['a', 'b'], array_map(static fn(StockPeriod $p): string => $p->reservationId, $overloaded));
        self::assertSame([], StockOccupancy::overloaded($periods, 2));
    }

    public function testDaysAreCalendarDaysWhateverTheTime(): void
    {
        $morning = StockPeriod::fromStay('r', new DateTimeImmutable('2026-10-10 06:00:00+02:00'), new DateTimeImmutable('2026-10-12 23:30:00+02:00'), 1);

        self::assertSame('2026-10-10', StockPeriod::dateOf($morning->startDay));
        self::assertSame('2026-10-12', StockPeriod::dateOf($morning->endDay));
        self::assertTrue($morning->occupiesDay($morning->startDay));
        self::assertFalse($morning->occupiesDay($morning->endDay));
    }
}
