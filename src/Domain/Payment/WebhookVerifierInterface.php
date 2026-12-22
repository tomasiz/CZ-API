<?php

declare(strict_types=1);

namespace Casamiza\Domain\Payment;

interface WebhookVerifierInterface
{
    /**
     * @param string $payload corps **brut** de la requête
     * @return ?WebhookEvent nul si la signature ou le message est refusé
     */
    public function verify(string $payload, string $signature, string $secret): ?WebhookEvent;
}
