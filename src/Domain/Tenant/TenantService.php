<?php

declare(strict_types=1);

namespace Casamiza\Domain\Tenant;

use Casamiza\Domain\User\PasswordPolicy;
use Casamiza\Domain\User\Role;
use Casamiza\Domain\User\User;
use Casamiza\Domain\User\UserRepositoryInterface;
use Casamiza\Infrastructure\Security\PasswordHasher;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Exception\ValidationException;
use Casamiza\Shared\TenantContext;
use Casamiza\Shared\Transaction;
use Ramsey\Uuid\Uuid;

/** Création d'un tenant et de son premier administrateur (CLI : pas d'inscription publique). */
final readonly class TenantService
{
    public function __construct(
        private TenantRepositoryInterface $tenants,
        private UserRepositoryInterface $users,
        private PasswordHasher $hasher,
        private TenantContext $context,
        private Transaction $transaction,
    ) {}

    /**
     * @param string $slug identifiant public de la guest-app ; vide = dérivé du nom
     * @throws ValidationException `slug` : `invalid_format`, `reserved`, `already_taken`
     */
    public function createWithAdmin(
        string $tenantName,
        string $firstName,
        string $lastName,
        string $email,
        string $password,
        string $slug = '',
    ): Tenant {
        PasswordPolicy::assert($password);

        $slug = $slug === '' ? TenantSlug::suggest($tenantName) : strtolower($slug);
        TenantSlug::assertValid($slug);
        if ($this->tenants->findBySlug($slug) !== null) {
            throw new ValidationException(['slug' => ['already_taken']]);
        }

        $tenant = new Tenant(Uuid::uuid7()->toString(), $tenantName, $slug);
        $admin = new User(
            Uuid::uuid7()->toString(),
            $tenant->id,
            $firstName,
            $lastName,
            strtolower($email),
            $this->hasher->hash($password),
            Role::Admin,
        );

        $this->transaction->run(function () use ($tenant, $admin): void {
            $this->tenants->add($tenant);
            $this->context->set($tenant->id);
            $this->users->add($admin);
        });

        return $tenant;
    }

    /**
     * Change l'adresse publique de la guest-app d'un tenant. **Les liens déjà envoyés aux voyageurs cessent de fonctionner**
     * (le slug de l'adresse doit correspondre à celui du tenant) : à faire avant le premier envoi, ou à rattraper en
     * réécrivant les liens chez Guesty.
     *
     * @throws ValidationException `slug` : `invalid_format`, `reserved`, `already_taken`
     * @throws \Casamiza\Shared\Exception\NotFoundException `tenant_not_found`
     */
    public function changeSlug(string $tenantId, string $slug): Tenant
    {
        $slug = strtolower($slug);
        TenantSlug::assertValid($slug);

        $tenant = $this->tenants->find($tenantId) ?? throw new NotFoundException('tenant_not_found');
        $owner = $this->tenants->findBySlug($slug);
        if ($owner !== null && $owner->id !== $tenantId) {
            throw new ValidationException(['slug' => ['already_taken']]);
        }
        if (!$this->tenants->changeSlug($tenantId, $slug)) {
            throw new ValidationException(['slug' => ['already_taken']]);
        }

        return new Tenant($tenant->id, $tenant->name, $slug, $tenant->status);
    }
}
