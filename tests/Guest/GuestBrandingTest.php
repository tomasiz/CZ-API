<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Domain\Company\CompanySettings;
use Casamiza\Domain\Company\CompanySettingsPatch;
use Casamiza\Domain\Tenant\Tenant;
use Casamiza\Domain\Tenant\TenantStatus;
use Casamiza\Tests\Auth\AuthTestCase;
use Psr\Http\Message\ResponseInterface;

/** Habillage public d'un tenant (lu avant tout jeton) : nom, couleurs, logo. */
final class GuestBrandingTest extends AuthTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==';

    /**
     * En production chaque requête repart d'un contexte vide (`RequestIdMiddleware`) ; ici le contexte est partagé avec le
     * test, qui le pose lui-même : on le vide donc après chaque requête.
     *
     * @param \Slim\App<\Psr\Container\ContainerInterface|null> $app
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $json
     * @param array<string, string> $cookies
     */
    protected function request(\Slim\App $app, string $method, string $uri, array $headers = [], ?array $json = null, array $cookies = []): ResponseInterface
    {
        try {
            return parent::request($app, $method, $uri, $headers, $json, $cookies);
        } finally {
            $this->context->reset();
        }
    }

    private function branding(string $slug): ResponseInterface
    {
        return $this->request($this->app, 'GET', '/v1/guest/branding?slug=' . $slug);
    }

    /** @return array<string, mixed> */
    private function data(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return $data;
    }

    private function setColors(string $tenantId, string $light, string $dark = ''): void
    {
        $this->context->set($tenantId);
        $this->company->save(CompanySettings::blank()->patched(new CompanySettingsPatch(guestPrimaryColor: $light, guestPrimaryColorDark: $dark)));
        $this->context->reset();
    }

    public function testATenantWithoutColorsKeepsCasamizasOwn(): void
    {
        $data = $this->data($this->branding('alpha'));

        self::assertSame([
            'name' => 'Conciergerie A',
            'primaryColor' => null,
            'primaryForeground' => null,
            'primaryColorDark' => null,
            'primaryForegroundDark' => null,
            'hasLogo' => false,
        ], $data);
    }

    public function testColorsComeWithAReadableForeground(): void
    {
        $this->setColors('tenant-a', '#0f766e', '#5eead4');

        $data = $this->data($this->branding('alpha'));
        self::assertSame('#0f766e', $data['primaryColor']);
        self::assertSame('#ffffff', $data['primaryForeground'], 'Texte blanc sur un fond sombre.');
        self::assertSame('#5eead4', $data['primaryColorDark']);
        self::assertSame('#000000', $data['primaryForegroundDark'], 'Texte noir sur un fond clair.');
    }

    public function testAnotherTenantsColorsAreNeverServed(): void
    {
        $this->setColors('tenant-b', '#b91c1c');

        self::assertNull($this->data($this->branding('alpha'))['primaryColor']);
        self::assertSame('#b91c1c', $this->data($this->branding('beta'))['primaryColor']);
    }

    public function testAStoredValueThatIsNotAColorIsIgnored(): void
    {
        $this->setColors('tenant-a', 'red; background:url(//evil)', '#12');

        $data = $this->data($this->branding('alpha'));
        self::assertNull($data['primaryColor']);
        self::assertNull($data['primaryColorDark']);
    }

    public function testUnknownMalformedOrSuspendedAddressesGetCasamizasBrandingNotAnError(): void
    {
        $neutral = ['name' => 'Casamiza', 'primaryColor' => null, 'primaryForeground' => null, 'primaryColorDark' => null, 'primaryForegroundDark' => null, 'hasLogo' => false];
        $this->setColors('tenant-b', '#b91c1c');
        $tenant = $this->tenants->find('tenant-b');
        self::assertNotNull($tenant);
        $this->tenants->tenants['tenant-b'] = new Tenant($tenant->id, $tenant->name, $tenant->slug, TenantStatus::Suspended);

        foreach (['ghost', 'beta', '', 'UPPER_case', 'a%27--', str_repeat('a', 80), 'api'] as $slug) {
            self::assertSame($neutral, $this->data($this->branding($slug)), $slug);
        }
        self::assertSame($neutral, $this->data($this->request($this->app, 'GET', '/v1/guest/branding')));
    }

    public function testTheBrandingIsPublicAndCacheable(): void
    {
        $response = $this->branding('alpha');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('public, max-age=300', $response->getHeaderLine('Cache-Control'));
    }

    public function testTheLogoIsServedToEveryoneOnlyWhenTheTenantHasOne(): void
    {
        $missing = $this->request($this->app, 'GET', '/v1/guest/branding/logo?slug=alpha');
        self::assertSame(404, $missing->getStatusCode());
        self::assertSame('logo_not_found', $this->errorCode($missing));

        $png = (string) base64_decode(self::PNG, true);
        $this->context->set('tenant-a');
        $path = $this->logos->put('tenant-a', $png);
        $this->company->save(CompanySettings::blank()->withLogoPath($path));
        $this->context->reset();

        self::assertTrue($this->data($this->branding('alpha'))['hasLogo']);
        self::assertFalse($this->data($this->branding('beta'))['hasLogo']);

        $logo = $this->request($this->app, 'GET', '/v1/guest/branding/logo?slug=alpha');
        self::assertSame(200, $logo->getStatusCode());
        self::assertSame('image/png', $logo->getHeaderLine('Content-Type'));
        self::assertSame($png, (string) $logo->getBody());
        self::assertSame('public, max-age=300', $logo->getHeaderLine('Cache-Control'));

        // Le logo d'un tenant n'est jamais servi pour l'adresse d'un autre.
        self::assertSame(404, $this->request($this->app, 'GET', '/v1/guest/branding/logo?slug=beta')->getStatusCode());
        self::assertSame(404, $this->request($this->app, 'GET', '/v1/guest/branding/logo?slug=ghost')->getStatusCode());
    }
}
