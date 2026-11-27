<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Domain\Guest\GuestStayPhase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Moment du séjour calculé par l'API : l'application met en avant ce qu'il appelle, sans aucune règle de date. */
final class GuestStayPhaseTest extends TestCase
{
    private const CHECK_IN = '2026-11-29 16:00';
    private const CHECK_OUT = '2026-12-03 10:00';

    /** @return iterable<string, array{string, GuestStayPhase}> */
    public static function moments(): iterable
    {
        yield 'des semaines avant' => ['2026-11-10 12:00', GuestStayPhase::Before];
        yield 'juste avant la fenêtre de 24 h' => ['2026-11-28 15:59', GuestStayPhase::Before];
        yield 'pile 24 h avant l\'arrivée' => ['2026-11-28 16:00', GuestStayPhase::Arrival];
        yield 'le jour de l\'arrivée' => ['2026-11-29 15:00', GuestStayPhase::Arrival];
        yield 'encore l\'arrivée 5 h après' => ['2026-11-29 21:59', GuestStayPhase::Arrival];
        yield 'séjour à 6 h après l\'arrivée' => ['2026-11-29 22:00', GuestStayPhase::Stay];
        yield 'milieu du séjour' => ['2026-12-01 12:00', GuestStayPhase::Stay];
        yield 'juste avant la veille du départ' => ['2026-12-02 15:59', GuestStayPhase::Stay];
        yield 'la veille du départ, 18 h avant' => ['2026-12-02 16:00', GuestStayPhase::Departure];
        yield 'le matin du départ' => ['2026-12-03 09:59', GuestStayPhase::Departure];
        yield 'le départ est passé' => ['2026-12-03 10:00', GuestStayPhase::Ended];
        yield 'bien après' => ['2026-12-20 10:00', GuestStayPhase::Ended];
    }

    #[DataProvider('moments')]
    public function testThePhaseFollowsTheClock(string $now, GuestStayPhase $expected): void
    {
        self::assertSame($expected, GuestStayPhase::at(
            new DateTimeImmutable($now),
            new DateTimeImmutable(self::CHECK_IN),
            new DateTimeImmutable(self::CHECK_OUT),
        ));
    }

    public function testDepartureWinsOverArrivalForAOneNightStay(): void
    {
        $checkIn = new DateTimeImmutable('2026-11-29 16:00');
        $checkOut = new DateTimeImmutable('2026-11-30 10:00');

        // Arrivée +1 h : encore la fenêtre d'arrivée. À 18 h avant le départ (16:00 la veille), le départ est déjà là.
        self::assertSame(GuestStayPhase::Departure, GuestStayPhase::at(new DateTimeImmutable('2026-11-29 17:00'), $checkIn, $checkOut));
        self::assertSame(GuestStayPhase::Arrival, GuestStayPhase::at(new DateTimeImmutable('2026-11-29 15:00'), $checkIn, $checkOut));
    }
}
