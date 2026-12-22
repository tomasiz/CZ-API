<?php

declare(strict_types=1);

namespace Casamiza\Domain\Payment;

final readonly class CheckoutSession
{
    public function __construct(
        public string $id,
        public string $clientSecret,
    ) {}
}
