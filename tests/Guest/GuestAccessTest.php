<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Domain\Guest\GuestAccessService;
use Casamiza\Domain\Guesty\GuestyReservation;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Domain\Tenant\Tenant;
use Casamiza\Domain\Tenant\TenantStatus;
use Casamiza\Shared\Exception\UnprocessableException;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\ResetsTenantContext;
use Psr\Http\Message\ResponseInterface;

/** Accès d'un voyageur : émission du lien, échange contre un jeton d'accès, séjour lu avec ce jeton, isolation entre tenants. */
final class GuestAccessTest extends AuthTestCase
{
    use ResetsTenantContext;

    private const ORIGIN_A = 'http://alpha.localhost:5174';
    private const ORIGIN_B = 'http://beta.localhost:5174';

    protected function setUp(): void
    {
        parent::setUp();
        $this->addReservation('tenant-a', 'res-a', 'Jean DUPONT');
        $this->addReservation('tenant-b', 'res-b', 'Bruno Autre');
    }

    /** @param non-empty-string $id */
    private function addReservation(string $tenantId, string $id, string $guest, string $source = 'airbnb2'): void
    {
        $now = $this->clock->now();
        $this->context->set($tenantId);
        $this->properties->add(new Property('prop-' . $id, 'L-' . $id, null, 'Villa ' . $id, '1 rue Secrète', 48.0, 17.0, null));
        $this->reservations->add(Reservation::fromGuesty($id, new GuestyReservation(
            'G-' . $id,
            'L-' . $id,
            $source,
            [],
            '',
            $guest,
            $now->modify('-3 days'),
            $now->modify('+2 days'),
            5,
            2,
            100.0,
            10.0,
            0.0,
            0.0,
            0.0,
            0.0,
            0.0,
            0.0,
            [],
            [],
        ), null, 'prop-' . $id));
        $this->context->reset();
    }

    private function access(): GuestAccessService
    {
        $container = $this->app->getContainer();
        self::assertNotNull($container);
        $service = $container->get(GuestAccessService::class);
        self::assertInstanceOf(GuestAccessService::class, $service);

        return $service;
    }

    /** Émet le lien d'une réservation et renvoie son jeton. */
    private function token(string $tenantId, string $reservationId): string
    {
        $this->context->set($tenantId);
        $url = $this->access()->linkFor($reservationId)->url;
        $this->context->reset();
        self::assertMatchesRegularExpression('#/r/[A-Za-z0-9_-]{43}$#', $url);

        return substr($url, -43);
    }

    private function exchange(string $token, ?string $origin = self::ORIGIN_A): ResponseInterface
    {
        return $this->request($this->app, 'POST', '/v1/guest/session', $origin === null ? [] : ['Origin' => $origin], ['token' => $token]);
    }

    private function accessToken_(string $token, string $origin = self::ORIGIN_A): string
    {
        $response = $this->exchange($token, $origin);
        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return (string) $data['accessToken'];
    }

    private function me(string $guestToken): ResponseInterface
    {
        return $this->request($this->app, 'GET', '/v1/guest/me', ['Origin' => self::ORIGIN_A] + $this->bearer($guestToken));
    }

    public function testALinkIsIssuedOnceAndNeverStoredInClear(): void
    {
        $this->context->set('tenant-a');
        $first = $this->access()->linkFor('res-a');
        $second = $this->access()->linkFor('res-a');
        $this->context->reset();

        self::assertTrue($first->created);
        self::assertFalse($second->created);
        self::assertSame($first->url, $second->url, 'Le lien actif est relu à l\'identique.');
        self::assertStringStartsWith('http://alpha.localhost:5174/r/', $first->url);

        self::assertCount(1, $this->guestTokens->rows);
        $stored = array_values($this->guestTokens->rows)[0];
        $token = substr($first->url, strlen('http://alpha.localhost:5174/r/'));
        self::assertSame(hash('sha256', $token), $stored->tokenHash);
        self::assertStringNotContainsString($token, $stored->tokenEncrypted);
        self::assertSame('tenant-a', $stored->tenantId);
    }

    public function testRegeneratingRevokesThePreviousLink(): void
    {
        $old = $this->token('tenant-a', 'res-a');
        $this->context->set('tenant-a');
        $new = $this->access()->regenerate('res-a');
        $this->context->reset();

        self::assertTrue($new->created);
        self::assertNotSame($old, substr($new->url, -43));
        $response = $this->exchange($old);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('guest_link_invalid', $this->errorCode($response));
        self::assertSame(200, $this->exchange(substr($new->url, -43))->getStatusCode());
    }

    public function testOwnerStaysAndMissingReservationsGetNoLink(): void
    {
        $this->addReservation('tenant-a', 'res-owner', 'Le Propriétaire', 'owner');
        $this->context->set('tenant-a');
        try {
            $this->access()->linkFor('res-owner');
            self::fail('Un séjour propriétaire ne reçoit aucun lien.');
        } catch (UnprocessableException $e) {
            self::assertSame('guest_link_not_available', $e->errorCode());
        }
        try {
            $this->access()->linkFor('res-b');
            self::fail('La réservation d\'un autre tenant est introuvable.');
        } catch (\Casamiza\Shared\Exception\NotFoundException $e) {
            self::assertSame('reservation_not_found', $e->errorCode());
        }
        $this->context->reset();
        self::assertSame([], $this->guestTokens->rows);
    }

    public function testStaffReadsTheGuestLinkOfAReservation(): void
    {
        $path = '/v1/reservations/res-a/guest-link';
        $admin = $this->bearer($this->accessToken());

        $first = $this->request($this->app, 'POST', $path, $admin);
        self::assertSame(200, $first->getStatusCode());
        self::assertSame('no-store', $first->getHeaderLine('Cache-Control'));
        $data = $this->json($first)['data'];
        self::assertIsArray($data);
        self::assertMatchesRegularExpression('#^http://alpha\.localhost:5174/r/[A-Za-z0-9_-]{43}$#', (string) $data['url']);

        $second = $this->json($this->request($this->app, 'POST', $path, $admin))['data'];
        self::assertIsArray($second);
        self::assertSame($data['url'], $second['url'], 'Le lien actif est relu à l\'identique.');

        // Gestionnaire : même lien ; réservation d'un autre tenant : 404.
        $manager = $this->json($this->request($this->app, 'POST', $path, $this->bearer($this->accessToken('marc@a.test'))))['data'];
        self::assertIsArray($manager);
        self::assertSame($data['url'], $manager['url']);
        $other = $this->request($this->app, 'POST', '/v1/reservations/res-b/guest-link', $admin);
        self::assertSame(404, $other->getStatusCode());
        self::assertSame('reservation_not_found', $this->errorCode($other));
    }

    public function testASessionOpensTheStayAndNothingElse(): void
    {
        $guestToken = $this->accessToken_($this->token('tenant-a', 'res-a'));

        $response = $this->me($guestToken);
        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);
        self::assertSame(['firstName', 'property', 'checkIn', 'checkOut', 'nights', 'guests', 'phase'], array_keys($data));
        self::assertSame('Jean', $data['firstName'], 'Le prénom est remis en capitales de nom propre.');
        self::assertSame(['name' => 'Villa res-a', 'hasCover' => false], $data['property'], 'Le nom du logement, pas son adresse.');
        self::assertSame(5, $data['nights']);
        self::assertSame(2, $data['guests']);
        self::assertContains($data['phase'], ['before', 'arrival', 'stay', 'departure', 'ended']);
        // Aucune donnée d'administration ne sort sur une page publique.
        $body = (string) $response->getBody();
        foreach (['G-res-a', '1 rue Secrète', 'owner', 'tenant', 'airbnb', 'Payout', '100'] as $secret) {
            self::assertStringNotContainsString($secret, $body);
        }
    }

    public function testASessionExpiresAfterTheConfiguredLifetime(): void
    {
        $guestToken = $this->accessToken_($this->token('tenant-a', 'res-a'));
        $this->clock->advance('+14 minutes');
        self::assertSame(200, $this->me($guestToken)->getStatusCode());
        $this->clock->advance('+2 minutes');
        $response = $this->me($guestToken);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('token_expired', $this->errorCode($response));
    }

    public function testGuestAndAdminTokensDoNotOpenEachOthersRoutes(): void
    {
        $guestToken = $this->accessToken_($this->token('tenant-a', 'res-a'));

        $asAdminRoute = $this->request($this->app, 'GET', '/v1/me', $this->bearer($guestToken));
        self::assertSame(401, $asAdminRoute->getStatusCode());
        self::assertSame('invalid_token', $this->errorCode($asAdminRoute));
        self::assertSame(401, $this->request($this->app, 'GET', '/v1/reservations', $this->bearer($guestToken))->getStatusCode());

        $asGuestRoute = $this->me($this->accessToken());
        self::assertSame(401, $asGuestRoute->getStatusCode());
        self::assertSame('invalid_token', $this->errorCode($asGuestRoute));

        self::assertSame(401, $this->request($this->app, 'GET', '/v1/guest/me')->getStatusCode());
    }

    public function testALinkOnlyOpensOnItsOwnConciergeriesAddress(): void
    {
        $tokenA = $this->token('tenant-a', 'res-a');

        $response = $this->exchange($tokenA, self::ORIGIN_B);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('guest_link_invalid', $this->errorCode($response));
        self::assertSame(200, $this->exchange($tokenA, self::ORIGIN_A)->getStatusCode());
    }

    public function testTheSessionNeedsAnAddressOfTheGuestApp(): void
    {
        $token = $this->token('tenant-a', 'res-a');

        foreach ([null, 'http://localhost:5173', 'https://alpha.evil.test', 'http://alpha.localhost:5174.evil.test', 'http://ALPHA.localhost:5174'] as $origin) {
            $response = $this->exchange($token, $origin);
            self::assertSame(403, $response->getStatusCode(), (string) $origin);
            self::assertSame('forbidden_origin', $this->errorCode($response));
        }
    }

    public function testUnknownAndMalformedTokensAreIndistinguishable(): void
    {
        foreach ([str_repeat('a', 43), 'short', str_repeat('A-_', 20), "x' OR '1'='1"] as $token) {
            $response = $this->exchange($token);
            self::assertSame(404, $response->getStatusCode());
            self::assertSame('guest_link_invalid', $this->errorCode($response));
        }
        self::assertSame(422, $this->request($this->app, 'POST', '/v1/guest/session', ['Origin' => self::ORIGIN_A], [])->getStatusCode());
        $unknown = $this->request($this->app, 'POST', '/v1/guest/session', ['Origin' => self::ORIGIN_A], ['token' => str_repeat('b', 43), 'tenantId' => 'tenant-b']);
        self::assertSame(422, $unknown->getStatusCode(), 'Un champ inconnu est refusé : le tenant ne vient jamais du corps.');
    }

    public function testRepeatedFailuresAreThrottledPerIp(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(404, $this->exchange(str_repeat('c', 43))->getStatusCode());
        }
        $response = $this->exchange(str_repeat('c', 43));
        self::assertSame(429, $response->getStatusCode());
        self::assertSame('too_many_attempts', $this->errorCode($response));

        // Même un lien valide attend : la limite porte sur l'adresse IP.
        self::assertSame(429, $this->exchange($this->token('tenant-a', 'res-a'))->getStatusCode());
        $this->clock->advance('+16 minutes');
        self::assertSame(200, $this->exchange($this->token('tenant-a', 'res-a'))->getStatusCode());
    }

    public function testALinkExpiresTwoWeeksAfterCheckOut(): void
    {
        $token = $this->token('tenant-a', 'res-a');

        $this->clock->advance('+15 days'); // check-out dans 2 jours, 14 jours de grâce : valable jusqu'à J+16
        self::assertSame(200, $this->exchange($token)->getStatusCode());

        $this->clock->advance('+2 days');
        $response = $this->exchange($token);
        self::assertSame(410, $response->getStatusCode());
        self::assertSame('guest_link_expired', $this->errorCode($response));
    }

    public function testASuspendedConciergerieOrAnArchivedStayOpensNothing(): void
    {
        $token = $this->token('tenant-a', 'res-a');
        $this->context->set('tenant-a');
        $reservation = $this->reservations->find('res-a');
        self::assertNotNull($reservation);
        $this->reservations->update($reservation->archived($this->clock->now()));
        $this->context->reset();
        self::assertSame(404, $this->exchange($token)->getStatusCode());

        $other = $this->token('tenant-b', 'res-b');
        $tenant = $this->tenants->find('tenant-b');
        self::assertNotNull($tenant);
        $this->tenants->tenants['tenant-b'] = new Tenant($tenant->id, $tenant->name, $tenant->slug, TenantStatus::Suspended);
        self::assertSame(404, $this->exchange($other, self::ORIGIN_B)->getStatusCode());
    }

    public function testASessionIsBoundToItsOwnTenantEvenWithTheSameReservationId(): void
    {
        // Même identifiant de réservation dans deux tenants : le jeton désigne le sien, jamais l'autre.
        $this->addReservation('tenant-a', 'shared', 'Alice Voyageuse');
        $this->addReservation('tenant-b', 'shared', 'Bob Voyageur');

        $tokenA = $this->token('tenant-a', 'shared');
        $tokenB = $this->token('tenant-b', 'shared');
        self::assertNotSame($tokenA, $tokenB);

        $stayA = $this->json($this->me($this->accessToken_($tokenA)))['data'];
        $stayB = $this->json($this->request($this->app, 'GET', '/v1/guest/me', $this->bearer($this->accessToken_($tokenB, self::ORIGIN_B))))['data'];
        self::assertIsArray($stayA);
        self::assertIsArray($stayB);
        self::assertSame('Alice', $stayA['firstName']);
        self::assertSame('Bob', $stayB['firstName']);
    }

    public function testCorsOnGuestRoutesServesOnlyAnExistingTenantsAddressWithoutCredentials(): void
    {
        $preflight = static fn(string $origin): array => ['Origin' => $origin, 'Access-Control-Request-Method' => 'POST'];

        $ok = $this->request($this->app, 'OPTIONS', '/v1/guest/session', $preflight(self::ORIGIN_A));
        self::assertSame(204, $ok->getStatusCode());
        self::assertSame(self::ORIGIN_A, $ok->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertFalse($ok->hasHeader('Access-Control-Allow-Credentials'), 'Aucun cookie sur la guest-app.');
        self::assertStringContainsString('Accept-Language', $ok->getHeaderLine('Access-Control-Allow-Headers'));

        foreach (['http://ghost.localhost:5174', 'http://localhost:5173', 'http://alpha.localhost:5174.evil.test', 'https://alpha.casamiza.app'] as $origin) {
            $refused = $this->request($this->app, 'OPTIONS', '/v1/guest/session', $preflight($origin));
            self::assertSame('', $refused->getHeaderLine('Access-Control-Allow-Origin'), $origin);
        }

        // Et la guest-app ne peut pas appeler l'API d'administration.
        $admin = $this->request($this->app, 'OPTIONS', '/v1/me', $preflight(self::ORIGIN_A));
        self::assertSame('', $admin->getHeaderLine('Access-Control-Allow-Origin'));
        $adminOk = $this->request($this->app, 'OPTIONS', '/v1/me', $preflight(self::ORIGIN));
        self::assertSame(self::ORIGIN, $adminOk->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('true', $adminOk->getHeaderLine('Access-Control-Allow-Credentials'));
    }
}
