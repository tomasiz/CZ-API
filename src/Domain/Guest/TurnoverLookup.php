<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Domain\Service\SlotKind;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Y a-t-il une rotation le jour de l'arrivée (une autre réservation du logement s'y termine) ou du départ (une autre y commence) ?
 * « Le jour » est celui du fuseau du logement ; une lecture par côté, faite seulement si un créneau « sans rotation » la demande.
 */
final class TurnoverLookup
{
    /** @var array<string, bool> */
    private array $cache = [];

    public function __construct(
        private readonly ReservationRepositoryInterface $reservations,
        private readonly Reservation $stay,
        private readonly string $timezone,
    ) {}

    public function hasTurnover(SlotKind $kind): bool
    {
        return $this->cache[$kind->value] ??= $this->lookup($kind);
    }

    private function lookup(SlotKind $kind): bool
    {
        $zone = $this->zone();
        $early = $kind === SlotKind::EarlyCheckin;
        $day = ($early ? $this->stay->checkIn : $this->stay->checkOut)->setTimezone($zone)->format('Y-m-d');
        $start = new DateTimeImmutable($day . ' 00:00:00', $zone);
        $from = $start->setTimezone(new DateTimeZone('UTC'));
        $to = $start->modify('+1 day')->setTimezone(new DateTimeZone('UTC'));

        foreach ($this->reservations->touchingWindow($this->stay->propertyId, $from, $to) as $other) {
            if ($other->id === $this->stay->id) {
                continue;
            }
            $moment = $early ? $other->checkOut : $other->checkIn;
            if ($moment >= $from && $moment < $to) {
                return true;
            }
        }

        return false;
    }

    private function zone(): DateTimeZone
    {
        try {
            return new DateTimeZone($this->timezone);
        } catch (Exception) {
            return new DateTimeZone('Europe/Paris');
        }
    }
}
