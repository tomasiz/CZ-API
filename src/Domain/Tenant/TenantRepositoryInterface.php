<?php

declare(strict_types=1);

namespace Casamiza\Domain\Tenant;

use Casamiza\Domain\Integration\Provider;

/** La table `tenants` n'a pas de `tenant_id` : on la lit toujours avec un identifiant déjà vérifié (JWT, session). */
interface TenantRepositoryInterface
{
    public function find(string $id): ?Tenant;

    /** Recherche par adresse publique de la guest-app (route sans authentification : seul le slug désigne le tenant). */
    public function findBySlug(string $slug): ?Tenant;

    public function add(Tenant $tenant): void;

    /** @return bool faux si le slug appartient déjà à un autre tenant (ou si le tenant n'existe pas) */
    public function changeSlug(string $id, string $slug): bool;

    /**
     * Tenants actifs ayant configuré ce service (tâches planifiées, hors de toute requête authentifiée).
     *
     * @return list<string>
     */
    public function idsWithIntegration(Provider $provider): array;
}
