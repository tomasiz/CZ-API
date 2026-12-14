<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Webhook\WebhookEndpoint;
use Casamiza\Domain\Webhook\WebhookEndpointRepositoryInterface;
use DateTimeImmutable;

final class InMemoryWebhookEndpoints implements WebhookEndpointRepositoryInterface
{
    /** @var array<string, WebhookEndpoint> par identifiant */
    public array $rows = [];

    public function add(WebhookEndpoint $endpoint): void
    {
        $this->rows[$endpoint->id] = $endpoint;
    }

    public function findByKeyHash(string $keyHash): ?WebhookEndpoint
    {
        foreach ($this->rows as $row) {
            if ($row->keyHash === $keyHash) {
                return $row;
            }
        }

        return null;
    }

    public function findForTenant(string $tenantId, string $provider): ?WebhookEndpoint
    {
        foreach ($this->rows as $row) {
            if ($row->tenantId === $tenantId && $row->provider === $provider) {
                return $row;
            }
        }

        return null;
    }

    public function remove(string $tenantId, string $id): void
    {
        if (isset($this->rows[$id]) && $this->rows[$id]->tenantId === $tenantId) {
            unset($this->rows[$id]);
        }
    }

    public function markReceived(string $id, DateTimeImmutable $at): void
    {
        $r = $this->rows[$id];
        $this->rows[$id] = new WebhookEndpoint($r->id, $r->tenantId, $r->provider, $r->keyHash, $r->providerWebhookId, $r->signingSecretEncrypted, $r->events, $r->createdAt, $at, $r->rejectedCount, $r->lastRejectionCode, $r->lastRejectedAt);
    }

    public function markRejected(string $id, string $code, DateTimeImmutable $at): void
    {
        $r = $this->rows[$id];
        $this->rows[$id] = new WebhookEndpoint($r->id, $r->tenantId, $r->provider, $r->keyHash, $r->providerWebhookId, $r->signingSecretEncrypted, $r->events, $r->createdAt, $r->lastReceivedAt, $r->rejectedCount + 1, $code, $at);
    }
}
