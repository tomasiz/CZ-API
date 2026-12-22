<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/** Sens d'un service à créneaux : arrivée plus tôt ou départ plus tard. Un tel service est toujours une demande. */
enum SlotKind: string
{
    case EarlyCheckin = 'early-checkin';
    case LateCheckout = 'late-checkout';
}
