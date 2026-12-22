<?php

declare(strict_types=1);

namespace Casamiza\Domain\Payment;

/** État d'une session de paiement, **relu chez Stripe**. */
final readonly class CheckoutState
{
    public function __construct(
        /** `open`, `complete` ou `expired`. */
        public string $status,
        public bool $paid,
        public ?string $paymentIntentId = null,
    ) {}
}
