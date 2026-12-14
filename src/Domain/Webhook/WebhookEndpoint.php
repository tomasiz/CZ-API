<?php

declare(strict_types=1);

namespace Casamiza\Domain\Webhook;

use DateTimeImmutable;

/** Abonnement webhook de Casamiza chez un tiers. La clé de l'adresse n'est jamais conservée, seulement son hash. */
final readonly class WebhookEndpoint
{
    /** @param list<string> $events */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $provider,
        public string $keyHash,
        public string $providerWebhookId,
        public string $signingSecretEncrypted,
        public array $events,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $lastReceivedAt = null,
        public int $rejectedCount = 0,
        public ?string $lastRejectionCode = null,
        public ?DateTimeImmutable $lastRejectedAt = null,
    ) {}
}
