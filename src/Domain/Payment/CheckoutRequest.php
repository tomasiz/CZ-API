<?php

declare(strict_types=1);

namespace Casamiza\Domain\Payment;

use DateTimeImmutable;

/** Une session de paiement à ouvrir. Les montants viennent de l'API, en centimes. */
final readonly class CheckoutRequest
{
    /** @param list<array{name: string, amountCents: int}> $lines */
    public function __construct(
        public string $orderId,
        public string $tenantId,
        public array $lines,
        public DateTimeImmutable $expiresAt,
        public string $returnUrl,
    ) {}
}
