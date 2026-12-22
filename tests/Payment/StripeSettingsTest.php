<?php

declare(strict_types=1);

namespace Casamiza\Tests\Payment;

use Casamiza\Shared\GuestSettings;
use Casamiza\Tests\Auth\AuthTestCase;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/** Connexion du compte Stripe de la conciergerie, adresse du webhook et domaine de la guest-app. */
final class StripeSettingsTest extends AuthTestCase
{
    private const URI = '/v1/settings/integrations';

    private const KEYS = ['publishableKey' => 'pk_test_abc123', 'secretKey' => 'rk_test_secret123'];

    private bool $local = false;

    /** Adresses de production par défaut : un domaine `localhost` ne s'enregistre pas chez Stripe. */
    protected function settingsOverrides(): array
    {
        return $this->local ? [] : ['guest' => new GuestSettings(), 'publicUrl' => 'https://api.casamiza.fr'];
    }

    public function testALocalDomainCannotBeRegistered(): void
    {
        $this->local = true;
        $this->setUp();
        $this->connect();

        $domain = $this->data($this->call('GET', '/stripe/setup'))['domain'];
        self::assertIsArray($domain);
        self::assertFalse($domain['registrable']);

        $response = $this->call('POST', '/stripe/domain');

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('domain_not_registrable', $this->errorCode($response));
        // Rien n'a été demandé à Stripe en plus des quatre lectures de la connexion.
        self::assertCount(4, $this->thirdPartyCalls);
    }

    /** @param array<string, mixed>|null $json */
    private function call(string $method, string $uri, ?array $json = null, string $email = 'alice@a.test'): ResponseInterface
    {
        return $this->request($this->app, $method, self::URI . $uri, $this->bearer($this->accessToken($email)), $json);
    }

    /** @param array<string, string> $keys */
    private function connect(array $keys = self::KEYS, string $email = 'alice@a.test'): ResponseInterface
    {
        // Une lecture par ressource dont la clé a besoin.
        for ($i = 0; $i < 4; ++$i) {
            $this->thirdParty->append(new Response(200, [], '{"object":"list","data":[]}'));
        }

        return $this->call('PUT', '/stripe', $keys, $email);
    }

    /** @param array<string, mixed> $overrides */
    private function domainResponse(array $overrides = []): Response
    {
        return new Response(200, [], (string) json_encode($overrides + [
            'id' => 'pmd_1',
            'object' => 'payment_method_domain',
            'domain_name' => 'alpha.casamiza.app',
            'enabled' => true,
            'apple_pay' => ['status' => 'active'],
            'google_pay' => ['status' => 'active'],
            'link' => ['status' => 'inactive'],
        ]));
    }

    /** @param list<Response> $domains */
    private function domainList(array $domains = []): Response
    {
        return new Response(200, [], (string) json_encode([
            'object' => 'list',
            'data' => array_map(static fn(Response $r): mixed => json_decode((string) $r->getBody(), true), $domains),
        ]));
    }

    /** @return array<string, mixed> */
    private function data(ResponseInterface $response): array
    {
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return $data;
    }

    public function testManagersCannotReachStripe(): void
    {
        foreach ([['PUT', '/stripe'], ['GET', '/stripe/setup'], ['POST', '/stripe/domain']] as [$method, $path]) {
            $response = $this->call($method, $path, null, 'marc@a.test');
            self::assertSame(403, $response->getStatusCode(), $path);
        }
        self::assertCount(0, $this->thirdPartyCalls);
    }

    public function testSavingKeysChecksThemAndNeverReturnsASecret(): void
    {
        $response = $this->connect();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('connected', $this->data($response)['status']);
        self::assertSame(['publishableKey' => 'pk_test_abc123'], $this->data($response)['settings']);
        self::assertStringNotContainsString('rk_test_secret123', (string) $response->getBody());
        self::assertSame(['/v1/checkout/sessions', '/v1/payment_intents', '/v1/charges', '/v1/payment_method_domains'], $this->thirdPartyPaths());
        $request = $this->thirdPartyCalls->getArrayCopy()[0]['request'] ?? null;
        self::assertNotNull($request);
        self::assertSame('Bearer rk_test_secret123', $request->getHeaderLine('Authorization'));
        self::assertSame('2026-12-16.endive', $request->getHeaderLine('Stripe-Version'));
    }

    public function testMalformedKeysAreRefusedBeforeAnyCall(): void
    {
        $response = $this->call('PUT', '/stripe', ['publishableKey' => 'sk_test_oops', 'secretKey' => 'pk_test_oops', 'webhookSecret' => 'nope']);

        self::assertSame(422, $response->getStatusCode());
        $error = $this->json($response)['error'];
        self::assertIsArray($error);
        self::assertSame(
            ['publishableKey' => ['invalid_format'], 'secretKey' => ['invalid_format'], 'webhookSecret' => ['invalid_format']],
            $error['fields'],
        );
        self::assertCount(0, $this->thirdPartyCalls);
    }

    public function testKeysOfDifferentModesAreRefused(): void
    {
        $response = $this->call('PUT', '/stripe', ['publishableKey' => 'pk_live_abc', 'secretKey' => 'rk_test_abc']);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('integration_key_mode_mismatch', $this->errorCode($response));
        self::assertCount(0, $this->thirdPartyCalls);
    }

    public function testAKeyWithoutAPermissionIsNotSaved(): void
    {
        $this->thirdParty->append(
            new Response(200, [], '{"object":"list","data":[]}'),
            new Response(403, [], '{"error":{"type":"invalid_request_error","message":"no permission"}}'),
        );

        $response = $this->call('PUT', '/stripe', self::KEYS);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('integration_forbidden', $this->errorCode($response));
        self::assertArrayNotHasKey('tenant-a|stripe', $this->integrations->rows);
    }

    public function testTheWebhookSecretCanBeAddedLater(): void
    {
        $this->connect();
        $this->thirdParty->append($this->domainList());
        $webhook = $this->data($this->call('GET', '/stripe/setup'))['webhook'];
        self::assertIsArray($webhook);
        self::assertFalse($webhook['secretConfigured']);

        // La clé secrète reste vide : inchangée.
        $this->connect(['publishableKey' => 'pk_test_abc123', 'secretKey' => '', 'webhookSecret' => 'whsec_Zm9vYmFy']);
        $this->thirdParty->append($this->domainList());
        $response = $this->call('GET', '/stripe/setup');
        $webhook = $this->data($response)['webhook'];

        self::assertIsArray($webhook);
        self::assertTrue($webhook['secretConfigured']);
        self::assertStringNotContainsString('whsec_Zm9vYmFy', (string) $response->getBody());
    }

    public function testSetupGivesTheWebhookAddressOfTheTenantAndTheDomainState(): void
    {
        $this->connect();
        $this->thirdParty->append($this->domainList([$this->domainResponse()]));

        $response = $this->call('GET', '/stripe/setup');
        $data = $this->data($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('test', $data['mode']);
        self::assertIsArray($data['webhook']);
        self::assertStringEndsWith('/v1/webhooks/stripe/tenant-a', (string) $data['webhook']['url']);
        self::assertContains('checkout.session.completed', $data['webhook']['events']);
        self::assertSame(
            ['name' => 'alpha.casamiza.app', 'registrable' => true, 'status' => ['enabled' => true, 'applePay' => 'active', 'googlePay' => 'active', 'link' => 'inactive'], 'error' => null],
            $data['domain'],
        );
        self::assertStringNotContainsString('rk_test_secret123', (string) $response->getBody());
    }

    public function testAFailureToReadTheDomainDoesNotHideTheRest(): void
    {
        $this->connect();
        $this->thirdParty->append(new Response(500));

        $data = $this->data($this->call('GET', '/stripe/setup'));

        self::assertIsArray($data['domain']);
        self::assertSame('integration_unreachable', $data['domain']['error']);
        self::assertIsArray($data['webhook']);
    }

    public function testRegisteringCreatesTheDomain(): void
    {
        $this->connect();
        $this->thirdParty->append($this->domainList(), $this->domainResponse());

        $response = $this->call('POST', '/stripe/domain');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('active', $this->data($response)['applePay']);
        $request = $this->thirdPartyCalls->getArrayCopy()[5]['request'] ?? null;
        self::assertNotNull($request);
        self::assertSame('POST', $request->getMethod());
        self::assertSame('domain_name=alpha.casamiza.app', (string) $request->getBody());
        self::assertContains('payment_domain_registered', array_map(static fn($e): string => $e->action->value, $this->audit->entries));
    }

    public function testRegisteringAKnownDomainAsksStripeToCheckItAgain(): void
    {
        $this->connect();
        $this->thirdParty->append(
            $this->domainList([$this->domainResponse(['enabled' => false])]),
            $this->domainResponse(),
            $this->domainResponse(),
        );

        $response = $this->call('POST', '/stripe/domain');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['/v1/payment_method_domains', '/v1/payment_method_domains/pmd_1', '/v1/payment_method_domains/pmd_1/validate'],
            array_slice($this->thirdPartyPaths(), 4),
        );
    }

    public function testEachTenantUsesItsOwnKeyAndAddress(): void
    {
        $this->connect();

        $response = $this->call('GET', '/stripe/setup', null, 'bob@b.test');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('integration_not_configured', $this->errorCode($response));
    }
}
