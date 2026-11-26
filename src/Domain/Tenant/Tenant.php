<?php

declare(strict_types=1);

namespace Casamiza\Domain\Tenant;

final readonly class Tenant
{
    public function __construct(
        public string $id,
        public string $name,
        /** Identifiant public dans l'adresse de la guest-app (voir TenantSlug). */
        public string $slug,
        public TenantStatus $status = TenantStatus::Active,
    ) {}
}
