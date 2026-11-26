<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use DateTimeImmutable;

/**
 * Recherché par hash (secret de 256 bits) avant que le tenant ne soit connu : volontairement non borné par tenant, comme les
 * refresh tokens. Les autres méthodes reçoivent le tenant explicitement.
 */
interface GuestAccessTokenRepositoryInterface
{
    public function add(GuestAccessToken $token): void;

    public function findByHash(string $hash): ?GuestAccessToken;

    /** Le jeton non révoqué de la réservation, s'il existe. */
    public function findActive(string $tenantId, string $reservationId): ?GuestAccessToken;

    public function markUsed(string $id, DateTimeImmutable $at): void;

    /** Révoque le jeton actif de la réservation. @return int jetons révoqués (0 ou 1) */
    public function revoke(string $tenantId, string $reservationId, DateTimeImmutable $at): int;
}
