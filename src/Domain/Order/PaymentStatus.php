<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

/** État du paiement d'une commande. `expired` : panier abandonné ou remplacé avant paiement. */
enum PaymentStatus: string
{
    case Awaiting = 'awaiting';
    case Paid = 'paid';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
}
