<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

/** État de l'accès au logement (Wi-Fi, codes) pour un séjour : pas encore ouvert, ouvert, ou terminé. */
enum GuestAccessWindow: string
{
    case Locked = 'locked';
    case Open = 'open';
    case Ended = 'ended';
}
