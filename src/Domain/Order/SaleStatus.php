<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

/** `pending` : panier en cours de paiement ; `accepted` : due (payée, ou vente d'un administrateur) ; `done` : rendue. */
enum SaleStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Done = 'done';
    case Cancelled = 'cancelled';
}
