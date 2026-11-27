<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use DateTimeImmutable;

/**
 * Moment du séjour, **calculé par l'API** : l'application n'a aucune règle de date, elle met en avant ce que ce moment appelle
 * (l'arrivée, le Wi-Fi, le départ…).
 *
 * - `before` : plus de {@see self::ARRIVAL_LEAD_HOURS} h avant l'arrivée ;
 * - `arrival` : de {@see self::ARRIVAL_LEAD_HOURS} h avant l'arrivée à {@see self::ARRIVAL_TAIL_HOURS} h après ;
 * - `stay` : ensuite, jusqu'à la veille du départ ;
 * - `departure` : à partir de {@see self::DEPARTURE_LEAD_HOURS} h avant le départ (la veille au soir pour un départ le matin) ;
 * - `ended` : le départ est passé.
 *
 * Le départ l'emporte sur l'arrivée : pour une seule nuit, les deux fenêtres se chevauchent.
 */
enum GuestStayPhase: string
{
    case Before = 'before';
    case Arrival = 'arrival';
    case Stay = 'stay';
    case Departure = 'departure';
    case Ended = 'ended';

    /** Identique à l'ouverture des codes ({@see GuestGuideService::LEAD_HOURS}) : le code apparaît quand l'arrivée est mise en avant. */
    public const ARRIVAL_LEAD_HOURS = GuestGuideService::LEAD_HOURS;
    public const ARRIVAL_TAIL_HOURS = 6;
    public const DEPARTURE_LEAD_HOURS = 18;

    public static function at(DateTimeImmutable $now, DateTimeImmutable $checkIn, DateTimeImmutable $checkOut): self
    {
        return match (true) {
            $now >= $checkOut => self::Ended,
            $now >= $checkOut->modify('-' . self::DEPARTURE_LEAD_HOURS . ' hours') => self::Departure,
            $now >= $checkIn->modify('+' . self::ARRIVAL_TAIL_HOURS . ' hours') => self::Stay,
            $now >= $checkIn->modify('-' . self::ARRIVAL_LEAD_HOURS . ' hours') => self::Arrival,
            default => self::Before,
        };
    }
}
