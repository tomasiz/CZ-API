<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use DateTimeImmutable;

/**
 * Jeton d'accès d'un voyageur à sa réservation. Le jeton lui-même n'est jamais stocké en clair : son hash SHA-256 sert à le
 * retrouver, sa version chiffrée (libsodium) à réécrire le même lien chez Guesty.
 */
final readonly class GuestAccessToken
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $reservationId,
        public string $tokenHash,
        public string $tokenEncrypted,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $revokedAt = null,
        public ?DateTimeImmutable $lastUsedAt = null,
        public int $usesCount = 0,
    ) {}
}
