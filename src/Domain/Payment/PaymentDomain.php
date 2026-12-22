<?php

declare(strict_types=1);

namespace Casamiza\Domain\Payment;

/** Domaine de la guest-app déclaré chez Stripe : sans lui, Apple Pay, Google Pay et Link ne s'affichent pas. */
final readonly class PaymentDomain
{
    /**
     * @param string $applePay état chez Stripe (`active`, `inactive`…)
     */
    public function __construct(
        public string $id,
        public string $name,
        public bool $enabled,
        public string $applePay,
        public string $googlePay,
        public string $link,
    ) {}
}
