<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Persistence;

use Casamiza\Domain\Guest\GuestAccessToken;
use Casamiza\Domain\Guest\GuestAccessTokenRepositoryInterface;
use DateTimeImmutable;

final readonly class PdoGuestAccessTokenRepository implements GuestAccessTokenRepositoryInterface
{
    public function __construct(private Database $database) {}

    public function add(GuestAccessToken $token): void
    {
        $this->database->pdo()->prepare(
            'INSERT INTO guest_access_tokens (id, tenant_id, reservation_id, token_hash, token_encrypted, created_at)
             VALUES (:id, :tenant, :reservation, :hash, :encrypted, :created)',
        )->execute([
            'id' => $token->id,
            'tenant' => $token->tenantId,
            'reservation' => $token->reservationId,
            'hash' => $token->tokenHash,
            'encrypted' => $token->tokenEncrypted,
            'created' => DbDate::toDb($token->createdAt),
        ]);
    }

    public function findByHash(string $hash): ?GuestAccessToken
    {
        $statement = $this->database->pdo()->prepare('SELECT * FROM guest_access_tokens WHERE token_hash = :hash');
        $statement->execute(['hash' => $hash]);

        return $this->hydrate($statement->fetch());
    }

    public function findActive(string $tenantId, string $reservationId): ?GuestAccessToken
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT * FROM guest_access_tokens WHERE tenant_id = :tenant AND reservation_id = :reservation AND revoked_at IS NULL',
        );
        $statement->execute(['tenant' => $tenantId, 'reservation' => $reservationId]);

        return $this->hydrate($statement->fetch());
    }

    public function markUsed(string $id, DateTimeImmutable $at): void
    {
        $this->database->pdo()
            ->prepare('UPDATE guest_access_tokens SET last_used_at = :at, uses_count = uses_count + 1 WHERE id = :id')
            ->execute(['at' => DbDate::toDb($at), 'id' => $id]);
    }

    public function revoke(string $tenantId, string $reservationId, DateTimeImmutable $at): int
    {
        $statement = $this->database->pdo()->prepare(
            'UPDATE guest_access_tokens SET revoked_at = :at WHERE tenant_id = :tenant AND reservation_id = :reservation AND revoked_at IS NULL',
        );
        $statement->execute(['at' => DbDate::toDb($at), 'tenant' => $tenantId, 'reservation' => $reservationId]);

        return $statement->rowCount();
    }

    private function hydrate(mixed $row): ?GuestAccessToken
    {
        if (!is_array($row)) {
            return null;
        }

        return new GuestAccessToken(
            id: (string) $row['id'],
            tenantId: (string) $row['tenant_id'],
            reservationId: (string) $row['reservation_id'],
            tokenHash: (string) $row['token_hash'],
            tokenEncrypted: (string) $row['token_encrypted'],
            createdAt: DbDate::fromDb($row['created_at']),
            revokedAt: DbDate::fromDbOrNull($row['revoked_at']),
            lastUsedAt: DbDate::fromDbOrNull($row['last_used_at']),
            usesCount: (int) $row['uses_count'],
        );
    }
}
