<?php

declare(strict_types=1);

namespace Casamiza\Domain\Payment;

/** Un remboursement chez Stripe. */
final readonly class RefundState
{
    public function __construct(
        /** Nul quand le paiement avait déjà été remboursé en entier hors de Casamiza. */
        public ?string $id,
        /** Statut de Stripe (`pending`, `succeeded`, `failed`…). */
        public string $status,
    ) {}
}
