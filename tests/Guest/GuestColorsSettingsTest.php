<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Tests\Auth\AuthTestCase;
use Psr\Http\Message\ResponseInterface;

/** Réglage des couleurs de la guest-app dans `PATCH /settings/company` (administrateurs seulement). */
final class GuestColorsSettingsTest extends AuthTestCase
{
    /** @param array<string, mixed>|null $json */
    private function call(string $method, ?array $json = null, string $email = 'alice@a.test'): ResponseInterface
    {
        return $this->request($this->app, $method, '/v1/settings/company', $this->bearer($this->accessToken($email)), $json);
    }

    /** @return array<string, mixed> */
    private function data(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return $data;
    }

    public function testNoColorByDefault(): void
    {
        $data = $this->data($this->call('GET'));

        self::assertSame('', $data['guestPrimaryColor']);
        self::assertSame('', $data['guestPrimaryColorDark']);
    }

    public function testColorsAreNormalisedAndAppearOnThePublicBranding(): void
    {
        $data = $this->data($this->call('PATCH', ['guestPrimaryColor' => ' #0F766E ', 'guestPrimaryColorDark' => '#5EEAD4']));
        self::assertSame('#0f766e', $data['guestPrimaryColor']);
        self::assertSame('#5eead4', $data['guestPrimaryColorDark']);

        $public = $this->request($this->app, 'GET', '/v1/guest/branding?slug=alpha');
        $branding = $this->json($public)['data'];
        self::assertIsArray($branding);
        self::assertSame('#0f766e', $branding['primaryColor']);
        self::assertSame('#ffffff', $branding['primaryForeground']);
    }

    public function testChangingOneColorLeavesTheOtherAndEmptyClears(): void
    {
        $this->call('PATCH', ['guestPrimaryColor' => '#0f766e', 'guestPrimaryColorDark' => '#5eead4']);

        $data = $this->data($this->call('PATCH', ['guestPrimaryColor' => '#b91c1c']));
        self::assertSame('#b91c1c', $data['guestPrimaryColor']);
        self::assertSame('#5eead4', $data['guestPrimaryColorDark']);

        $cleared = $this->data($this->call('PATCH', ['guestPrimaryColorDark' => '']));
        self::assertSame('#b91c1c', $cleared['guestPrimaryColor']);
        self::assertSame('', $cleared['guestPrimaryColorDark']);
    }

    public function testOnlyAHexColorIsAccepted(): void
    {
        foreach (['red', '#fff', '#12345g', '0f766e', '#0f766e; x', 'rgb(1,2,3)', '#0f766e0'] as $value) {
            $response = $this->call('PATCH', ['guestPrimaryColor' => $value]);
            self::assertSame(422, $response->getStatusCode(), $value);
            self::assertSame('validation_failed', $this->errorCode($response));
            $error = $this->json($response)['error'];
            self::assertIsArray($error);
            self::assertIsArray($error['fields']);
            self::assertArrayHasKey('guestPrimaryColor', $error['fields']);
        }
        self::assertSame('', $this->data($this->call('GET'))['guestPrimaryColor']);
    }

    public function testManagersCannotChangeTheColors(): void
    {
        $response = $this->call('PATCH', ['guestPrimaryColor' => '#0f766e'], 'marc@a.test');

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('', $this->data($this->call('GET'))['guestPrimaryColor']);
    }

    public function testAnotherTenantsColorsAreUntouched(): void
    {
        $this->call('PATCH', ['guestPrimaryColor' => '#0f766e']);

        $other = $this->request($this->app, 'GET', '/v1/settings/company', $this->bearer($this->accessToken('bob@b.test')));
        self::assertSame('', $this->data($other)['guestPrimaryColor']);
    }
}
