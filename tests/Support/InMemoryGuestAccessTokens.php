<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Guest\GuestAccessToken;
use Casamiza\Domain\Guest\GuestAccessTokenRepositoryInterface;
use DateTimeImmutable;

final class InMemoryGuestAccessTokens implements GuestAccessTokenRepositoryInterface
{
    /** @var array<string, GuestAccessToken> par identifiant */
    public array $rows = [];

    public function add(GuestAccessToken $token): void
    {
        $this->rows[$token->id] = $token;
    }

    public function findByHash(string $hash): ?GuestAccessToken
    {
        foreach ($this->rows as $token) {
            if ($token->tokenHash === $hash) {
                return $token;
            }
        }

        return null;
    }

    public function findActive(string $tenantId, string $reservationId): ?GuestAccessToken
    {
        foreach ($this->rows as $token) {
            if ($token->tenantId === $tenantId && $token->reservationId === $reservationId && $token->revokedAt === null) {
                return $token;
            }
        }

        return null;
    }

    public function markUsed(string $id, DateTimeImmutable $at): void
    {
        $t = $this->rows[$id];
        $this->rows[$id] = new GuestAccessToken($t->id, $t->tenantId, $t->reservationId, $t->tokenHash, $t->tokenEncrypted, $t->createdAt, $t->revokedAt, $at, $t->usesCount + 1);
    }

    public function revoke(string $tenantId, string $reservationId, DateTimeImmutable $at): int
    {
        $active = $this->findActive($tenantId, $reservationId);
        if ($active === null) {
            return 0;
        }
        $this->rows[$active->id] = new GuestAccessToken($active->id, $active->tenantId, $active->reservationId, $active->tokenHash, $active->tokenEncrypted, $active->createdAt, $at, $active->lastUsedAt, $active->usesCount);

        return 1;
    }
}
