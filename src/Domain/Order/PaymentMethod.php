<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

/** `online` : payé dans la guest-app (Stripe) ; `direct` : encaissé hors application (vente saisie par un administrateur). */
enum PaymentMethod: string
{
    case Online = 'online';
    case Direct = 'direct';
}
