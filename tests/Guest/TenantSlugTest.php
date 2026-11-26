<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Domain\Tenant\TenantService;
use Casamiza\Domain\Tenant\TenantSlug;
use Casamiza\Shared\Exception\ValidationException;
use Casamiza\Shared\GuestSettings;
use Casamiza\Tests\Auth\AuthTestCase;
use InvalidArgumentException;

/** Slug d'un tenant (adresse de la guest-app) : format, noms réservés, unicité, adresses reconnues. */
final class TenantSlugTest extends AuthTestCase
{
    public function testFormat(): void
    {
        foreach (['casamea', 'ma-conciergerie', 'a1', 'x-9', str_repeat('a', 63)] as $slug) {
            self::assertTrue(TenantSlug::isValid($slug), $slug);
        }
        foreach (['', 'a', '-ab', 'ab-', 'A', 'Casamea', 'a b', 'a_b', 'é', 'a.b', str_repeat('a', 64), 'api', 'www', 'admin'] as $slug) {
            self::assertFalse(TenantSlug::isValid($slug), $slug);
        }
    }

    public function testSuggestion(): void
    {
        self::assertSame('casamea-conciergerie', TenantSlug::suggest('Casamea · Conciergerie'));
        self::assertSame('epicerie-fine', TenantSlug::suggest('  Épicerie   Fine '));
        self::assertSame('', TenantSlug::suggest('···'));
    }

    private function tenantService(): TenantService
    {
        $container = $this->app->getContainer();
        self::assertNotNull($container);
        $service = $container->get(TenantService::class);
        self::assertInstanceOf(TenantService::class, $service);

        return $service;
    }

    public function testCreationDerivesAndChecksTheSlug(): void
    {
        $tenant = $this->tenantService()->createWithAdmin('Maison du Cap', 'Ada', 'Admin', 'ada@cap.test', 'a-long-test-password');
        self::assertSame('maison-du-cap', $tenant->slug);
        $this->context->reset();

        foreach ([['api', 'reserved'], ['Nope!', 'invalid_format'], ['alpha', 'already_taken'], ['maison-du-cap', 'already_taken']] as [$slug, $code]) {
            try {
                $this->tenantService()->createWithAdmin('Autre', 'Bo', 'Admin', 'bo@x.test', 'a-long-test-password', $slug);
                self::fail($slug);
            } catch (ValidationException $e) {
                self::assertSame(['slug' => [$code]], $e->errors(), $slug);
            }
        }
        self::assertNull($this->tenants->findBySlug('nope!'));
    }

    public function testChangingASlugKeepsItUnique(): void
    {
        $changed = $this->tenantService()->changeSlug('tenant-a', 'Casamea');
        self::assertSame('casamea', $changed->slug);
        self::assertSame('tenant-a', $this->tenants->findBySlug('casamea')?->id);
        self::assertNull($this->tenants->findBySlug('alpha'));

        $this->expectException(ValidationException::class);
        $this->tenantService()->changeSlug('tenant-b', 'casamea');
    }

    public function testGuestAddressesAreRecognisedStrictly(): void
    {
        $guest = new GuestSettings('https://{slug}.casamiza.app', 14, 15);

        self::assertSame('casamea', $guest->slugFromOrigin('https://casamea.casamiza.app'));
        self::assertSame('https://casamea.casamiza.app/r/tok', $guest->linkFor('casamea', 'tok'));
        foreach (['http://casamea.casamiza.app', 'https://casamea.casamiza.app/', 'https://casamea.casamiza.app:8443', 'https://casamiza.app', 'https://a.b.casamiza.app', 'https://casamea.casamiza.app.evil.test', 'https://Casamea.casamiza.app', 'https://-x.casamiza.app', ''] as $origin) {
            self::assertNull($guest->slugFromOrigin($origin), $origin);
        }
    }

    public function testTheAddressTemplateMustContainTheSlugOnce(): void
    {
        foreach (['https://casamiza.app', 'https://{slug}.{slug}.casamiza.app', 'https://{slug}.casamiza.app/path', 'ftp://{slug}.x.app', '{slug}'] as $template) {
            try {
                new GuestSettings($template);
                self::fail($template);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
