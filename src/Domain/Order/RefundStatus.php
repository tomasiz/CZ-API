<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

/** Où en est le remboursement d'une vente annulée. */
enum RefundStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    /** Depuis le statut d'un remboursement Stripe ; tout état non final reste « en cours ». */
    public static function fromStripe(string $status): self
    {
        return match ($status) {
            'succeeded' => self::Succeeded,
            'failed', 'canceled' => self::Failed,
            default => self::Pending,
        };
    }
}
