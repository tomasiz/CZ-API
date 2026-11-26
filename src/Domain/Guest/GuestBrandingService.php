<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Company\CompanySettingsRepositoryInterface;
use Casamiza\Domain\Company\LogoStorageInterface;
use Casamiza\Domain\Tenant\Tenant;
use Casamiza\Domain\Tenant\TenantRepositoryInterface;
use Casamiza\Domain\Tenant\TenantSlug;
use Casamiza\Domain\Tenant\TenantStatus;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\TenantContext;

/**
 * Habillage public d'un tenant, lu **avant toute authentification** : seul le slug de l'adresse désigne le tenant, et tout
 * ce qui sort ici est public par nature (nom, couleurs, logo). Un slug inconnu ou un tenant suspendu donne l'habillage de
 * Casamiza, pas une erreur.
 */
final readonly class GuestBrandingService
{
    public function __construct(
        private TenantRepositoryInterface $tenants,
        private CompanySettingsRepositoryInterface $settings,
        private LogoStorageInterface $logos,
        private TenantContext $context,
    ) {}

    public function forSlug(string $slug): GuestBranding
    {
        $tenant = $this->activeTenant($slug);
        if ($tenant === null) {
            return GuestBranding::neutral();
        }

        $this->context->set($tenant->id);
        $company = $this->settings->find();
        $primary = $this->color($company->guestPrimaryColor ?? '');
        $dark = $this->color($company->guestPrimaryColorDark ?? '');

        return new GuestBranding(
            $tenant->name,
            $primary,
            $primary === null ? null : ContrastColor::foreground($primary),
            $dark,
            $dark === null ? null : ContrastColor::foreground($dark),
            $company?->hasLogo() ?? false,
        );
    }

    /** @throws NotFoundException `logo_not_found` */
    public function logo(string $slug): string
    {
        $tenant = $this->activeTenant($slug) ?? throw new NotFoundException('logo_not_found');
        $this->context->set($tenant->id);
        $path = $this->settings->find()?->logoPath;

        return ($path === null || $path === '' ? null : $this->logos->read($path)) ?? throw new NotFoundException('logo_not_found');
    }

    private function activeTenant(string $slug): ?Tenant
    {
        if (!TenantSlug::isValid($slug)) {
            return null;
        }
        $tenant = $this->tenants->findBySlug($slug);

        return $tenant !== null && $tenant->status === TenantStatus::Active ? $tenant : null;
    }

    /** Une valeur stockée qui n'est pas une couleur `#rrggbb` est ignorée plutôt que servie à un navigateur. */
    private function color(string $value): ?string
    {
        return preg_match('/^#[0-9a-f]{6}$/', $value) === 1 ? $value : null;
    }
}
