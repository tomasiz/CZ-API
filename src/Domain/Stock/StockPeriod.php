<?php

declare(strict_types=1);

namespace Casamiza\Domain\Stock;

use DateTimeImmutable;

/**
 * Matériel occupé par un séjour : `quantity` unités de l'arrivée (incluse) au départ (exclu), plus les jours de tampon.
 * Les jours sont des numéros de jour depuis le 01/01/1970 : l'appelant fournit des dates **déjà exprimées dans le fuseau du
 * logement**, aucune heure n'entre dans le calcul.
 */
final readonly class StockPeriod
{
    private const SECONDS_PER_DAY = 86400;

    public function __construct(
        /** Réservation concernée (affichée à l'administrateur quand un ajustement est bloqué). */
        public string $reservationId,
        public int $startDay,
        /** Jour du départ (exclu : le matériel peut repartir ce jour-là vers une autre arrivée). */
        public int $endDay,
        public int $quantity,
        public int $bufferDays = 0,
    ) {}

    /** Jour calendaire (AAAA-MM-JJ lu tel quel dans la date fournie) → numéro de jour. */
    public static function dayOf(DateTimeImmutable $date): int
    {
        return intdiv((int) (new DateTimeImmutable($date->format('Y-m-d') . ' 00:00:00 UTC'))->format('U'), self::SECONDS_PER_DAY);
    }

    public static function fromStay(string $reservationId, DateTimeImmutable $checkIn, DateTimeImmutable $checkOut, int $quantity, int $bufferDays = 0): self
    {
        return new self($reservationId, self::dayOf($checkIn), self::dayOf($checkOut), $quantity, $bufferDays);
    }

    /** Premier jour où le matériel est de nouveau libre (départ + tampon). */
    public function freeFromDay(): int
    {
        return $this->endDay + $this->bufferDays;
    }

    public function withBuffer(int $bufferDays): self
    {
        return new self($this->reservationId, $this->startDay, $this->endDay, $this->quantity, $bufferDays);
    }

    public function occupiesDay(int $day): bool
    {
        return $day >= $this->startDay && $day < $this->freeFromDay();
    }

    public static function dateOf(int $day): string
    {
        return gmdate('Y-m-d', $day * self::SECONDS_PER_DAY);
    }
}
