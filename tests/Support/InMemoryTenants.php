<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Integration\Provider;
use Casamiza\Domain\Tenant\Tenant;
use Casamiza\Domain\Tenant\TenantRepositoryInterface;
use Casamiza\Domain\Tenant\TenantStatus;

final class InMemoryTenants implements TenantRepositoryInterface
{
    /** @var array<string, Tenant> */
    public array $tenants = [];

    /** @var array<string, list<Provider>> services configurés par tenant */
    public array $integrations = [];

    public function find(string $id): ?Tenant
    {
        return $this->tenants[$id] ?? null;
    }

    public function findBySlug(string $slug): ?Tenant
    {
        foreach ($this->tenants as $tenant) {
            if ($tenant->slug === $slug) {
                return $tenant;
            }
        }

        return null;
    }

    public function add(Tenant $tenant): void
    {
        $this->tenants[$tenant->id] = $tenant;
    }

    public function changeSlug(string $id, string $slug): bool
    {
        $tenant = $this->tenants[$id] ?? null;
        $owner = $this->findBySlug($slug);
        if ($tenant === null || ($owner !== null && $owner->id !== $id)) {
            return false;
        }
        $this->tenants[$id] = new Tenant($tenant->id, $tenant->name, $slug, $tenant->status);

        return true;
    }

    public function isActive(string $id): bool
    {
        return ($this->tenants[$id]->status ?? null) === TenantStatus::Active;
    }

    public function idsWithIntegration(Provider $provider): array
    {
        $ids = [];
        foreach ($this->integrations as $tenantId => $providers) {
            if (in_array($provider, $providers, true) && $this->isActive($tenantId)) {
                $ids[] = $tenantId;
            }
        }

        return $ids;
    }
}
