<?php

declare(strict_types=1);

namespace Casamiza\Domain\Webhook;

use DateTimeImmutable;

/**
 * Abonnements webhook. `findByKeyHash` traverse les tenants (la clé de l'adresse est ce qui désigne le tenant d'un message) :
 * exception assumée à la règle de `BaseRepository`, comme pour les jetons de la guest-app. Le reste est borné au tenant donné.
 */
interface WebhookEndpointRepositoryInterface
{
    public function add(WebhookEndpoint $endpoint): void;

    /** Cherche par le hash de la clé de l'adresse, tous tenants confondus. */
    public function findByKeyHash(string $keyHash): ?WebhookEndpoint;

    public function findForTenant(string $tenantId, string $provider): ?WebhookEndpoint;

    public function remove(string $tenantId, string $id): void;

    public function markReceived(string $id, DateTimeImmutable $at): void;

    /** Compte un message rejeté et retient son code (diagnostic : signature invalide, horodatage…). */
    public function markRejected(string $id, string $code, DateTimeImmutable $at): void;
}
