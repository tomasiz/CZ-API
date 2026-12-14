<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Persistence;

use Casamiza\Domain\Webhook\WebhookEndpoint;
use Casamiza\Domain\Webhook\WebhookEndpointRepositoryInterface;
use DateTimeImmutable;

final readonly class PdoWebhookEndpointRepository implements WebhookEndpointRepositoryInterface
{
    public function __construct(private Database $database) {}

    public function add(WebhookEndpoint $endpoint): void
    {
        $this->database->pdo()->prepare(
            'INSERT INTO webhook_endpoints (id, tenant_id, provider, key_hash, provider_webhook_id, signing_secret_encrypted, events, created_at)
             VALUES (:id, :tenant, :provider, :hash, :webhook, :secret, :events, :created)',
        )->execute([
            'id' => $endpoint->id,
            'tenant' => $endpoint->tenantId,
            'provider' => $endpoint->provider,
            'hash' => $endpoint->keyHash,
            'webhook' => $endpoint->providerWebhookId,
            'secret' => $endpoint->signingSecretEncrypted,
            'events' => json_encode($endpoint->events, JSON_THROW_ON_ERROR),
            'created' => DbDate::toDb($endpoint->createdAt),
        ]);
    }

    public function findByKeyHash(string $keyHash): ?WebhookEndpoint
    {
        $statement = $this->database->pdo()->prepare('SELECT * FROM webhook_endpoints WHERE key_hash = :hash');
        $statement->execute(['hash' => $keyHash]);

        return $this->hydrate($statement->fetch());
    }

    public function findForTenant(string $tenantId, string $provider): ?WebhookEndpoint
    {
        $statement = $this->database->pdo()->prepare('SELECT * FROM webhook_endpoints WHERE tenant_id = :tenant AND provider = :provider');
        $statement->execute(['tenant' => $tenantId, 'provider' => $provider]);

        return $this->hydrate($statement->fetch());
    }

    public function remove(string $tenantId, string $id): void
    {
        $this->database->pdo()
            ->prepare('DELETE FROM webhook_endpoints WHERE tenant_id = :tenant AND id = :id')
            ->execute(['tenant' => $tenantId, 'id' => $id]);
    }

    public function markReceived(string $id, DateTimeImmutable $at): void
    {
        $this->database->pdo()
            ->prepare('UPDATE webhook_endpoints SET last_received_at = :at WHERE id = :id')
            ->execute(['at' => DbDate::toDb($at), 'id' => $id]);
    }

    public function markRejected(string $id, string $code, DateTimeImmutable $at): void
    {
        $this->database->pdo()
            ->prepare('UPDATE webhook_endpoints SET rejected_count = rejected_count + 1, last_rejection_code = :code, last_rejected_at = :at WHERE id = :id')
            ->execute(['code' => $code, 'at' => DbDate::toDb($at), 'id' => $id]);
    }

    private function hydrate(mixed $row): ?WebhookEndpoint
    {
        if (!is_array($row)) {
            return null;
        }
        $events = json_decode((string) $row['events'], true);

        return new WebhookEndpoint(
            id: (string) $row['id'],
            tenantId: (string) $row['tenant_id'],
            provider: (string) $row['provider'],
            keyHash: (string) $row['key_hash'],
            providerWebhookId: (string) $row['provider_webhook_id'],
            signingSecretEncrypted: (string) $row['signing_secret_encrypted'],
            events: is_array($events) ? array_values(array_filter($events, is_string(...))) : [],
            createdAt: DbDate::fromDb($row['created_at']),
            lastReceivedAt: DbDate::fromDbOrNull($row['last_received_at']),
            rejectedCount: (int) $row['rejected_count'],
            lastRejectionCode: $row['last_rejection_code'] === null ? null : (string) $row['last_rejection_code'],
            lastRejectedAt: DbDate::fromDbOrNull($row['last_rejected_at']),
        );
    }
}
