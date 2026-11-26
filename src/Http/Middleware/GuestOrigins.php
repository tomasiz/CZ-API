<?php

declare(strict_types=1);

namespace Casamiza\Http\Middleware;

use Casamiza\Domain\Tenant\TenantRepositoryInterface;
use Casamiza\Domain\Tenant\TenantStatus;
use Casamiza\Shared\Settings;

/**
 * Origines autorisées par CORS sur les routes `/v1/guest/*` : l'adresse d'un tenant existant et actif
 * (`https://<slug>.casamiza.app`). Le motif est strict (jamais `*`), et le slug doit désigner un tenant.
 */
final readonly class GuestOrigins
{
    public function __construct(private Settings $settings, private TenantRepositoryInterface $tenants) {}

    public function allows(string $origin): bool
    {
        $slug = $this->settings->guest->slugFromOrigin($origin);

        return $slug !== null && $this->tenants->findBySlug($slug)?->status === TenantStatus::Active;
    }
}
