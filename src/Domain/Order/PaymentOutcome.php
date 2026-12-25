<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

/** Ce qu'a donné la relecture d'un paiement. */
enum PaymentOutcome: string
{
    case Paid = 'paid';
    case AlreadyPaid = 'already_paid';
    case Expired = 'expired';
    case Pending = 'pending';
    case RefundUpdated = 'refund_updated';
    case Ignored = 'ignored';
}
