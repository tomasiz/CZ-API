<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use DateTimeImmutable;

/** État de l'accès au logement (Wi-Fi, codes, photos du chemin d'arrivée) pour un séjour : pas encore ouvert, ouvert, ou terminé. */
enum GuestAccessWindow: string
{
    case Locked = 'locked';
    case Open = 'open';
    case Ended = 'ended';

    /** Règle unique de la fenêtre : ouverte de {@see GuestGuideService::LEAD_HOURS} heures avant l'arrivée jusqu'au départ. */
    public static function at(DateTimeImmutable $now, DateTimeImmutable $checkIn, DateTimeImmutable $checkOut): self
    {
        return match (true) {
            $now >= $checkOut => self::Ended,
            $now >= $checkIn->modify('-' . GuestGuideService::LEAD_HOURS . ' hours') => self::Open,
            default => self::Locked,
        };
    }
}
