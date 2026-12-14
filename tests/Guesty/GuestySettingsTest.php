<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guesty;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Guesty\GuestyWebhookService;
use Casamiza\Domain\Webhook\WebhookEndpoint;
use Casamiza\Infrastructure\Security\Encryptor;
use Casamiza\Shared\Settings;
use Casamiza\Tests\Auth\AuthTestCase;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/** Panneau de réglages Guesty : lecture en direct des webhooks et des champs, activation du webhook (administrateurs seulement). */
final class GuestySettingsTest extends AuthTestCase
{
    private const WEBHOOKS = '/v1/settings/integrations/guesty/webhooks';
    private const FIELDS = '/v1/settings/integrations/guesty/custom-fields';
    private const SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    /** @param array<string, mixed> $overrides */
    protected function settings(string $env = 'dev', array $overrides = []): Settings
    {
        return parent::settings($env, $overrides + ['publicUrl' => 'https://api.casamiza.test']);
    }

    /** @param array<array-key, mixed> $body */
    private static function ok(array $body, int $status = 200): Response
    {
        return new Response($status, [], (string) json_encode($body));
    }

    private function connect(string $email = 'alice@a.test'): void
    {
        $this->thirdParty->append(self::ok(['access_token' => 'guesty-token', 'expires_in' => 86400, 'token_type' => 'Bearer']), self::ok(['_id' => 'acc-1']));
        $response = $this->request($this->app, 'PUT', '/v1/settings/integrations/guesty', $this->bearer($this->accessToken($email)), ['clientId' => 'id-1', 'clientSecret' => 'secret-1']);
        self::assertSame(200, $response->getStatusCode());
    }

    /** Chaque ouverture de session Guesty commence par la sonde du compte (le jeton, lui, est en cache). */
    private function probe(): void
    {
        $this->thirdParty->append(self::ok(['_id' => 'acc-1']));
    }

    private function get(string $path, string $email = 'alice@a.test'): ResponseInterface
    {
        return $this->request($this->app, 'GET', $path, $this->bearer($this->accessToken($email)));
    }

    private function post(string $path, string $email = 'alice@a.test'): ResponseInterface
    {
        return $this->request($this->app, 'POST', $path, $this->bearer($this->accessToken($email)));
    }

    private function delete(string $path, string $email = 'alice@a.test'): ResponseInterface
    {
        return $this->request($this->app, 'DELETE', $path, $this->bearer($this->accessToken($email)));
    }

    /** @return array<array-key, mixed> */
    private function data(ResponseInterface $response, int $status = 200): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return $data;
    }

    /** Un abonnement de Casamiza déjà enregistré pour le tenant A (clé « KEY-A » dans l'adresse). */
    private function storedEndpoint(string $tenantId = 'tenant-a', string $webhookId = 'W-OWN', string $key = 'KEY-A'): WebhookEndpoint
    {
        $endpoint = new WebhookEndpoint(
            'ep-' . $tenantId,
            $tenantId,
            GuestyWebhookService::PROVIDER,
            GuestyWebhookService::hashKey($key),
            $webhookId,
            (new Encryptor(str_repeat('k', 32)))->encrypt(self::SECRET),
            GuestyWebhookService::EVENTS,
            new DateTimeImmutable('2026-12-01 10:00:00 UTC'),
        );
        $this->webhookEndpoints->add($endpoint);

        return $endpoint;
    }

    public function testRoutesNeedAnAuthenticatedAdministrator(): void
    {
        foreach ([['GET', self::WEBHOOKS], ['GET', self::FIELDS], ['POST', self::WEBHOOKS], ['DELETE', self::WEBHOOKS . '/W1']] as [$method, $path]) {
            self::assertSame(401, $this->request($this->app, $method, $path)->getStatusCode());

            $manager = $this->request($this->app, $method, $path, $this->bearer($this->accessToken('marc@a.test')));
            self::assertSame(403, $manager->getStatusCode(), "$method $path");
            self::assertSame('forbidden', $this->errorCode($manager));
        }
    }

    public function testRoutesFailWhenGuestyIsNotConfigured(): void
    {
        $response = $this->get(self::WEBHOOKS);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('integration_not_configured', $this->errorCode($response));
    }

    public function testWebhooksAreListedWithoutSecretsInTheirAddress(): void
    {
        $this->connect();
        $this->probe();
        $this->thirdParty->append(self::ok([
            ['_id' => 'W1', 'url' => 'https://hooks.example.test/in?token=SECRET-QUERY', 'events' => ['reservation.created.v2', 'reservation.updated.v2']],
            ['_id' => 'W2', 'url' => 'https://user:pass@api.casamiza.fr/v1/webhooks/guesty/CLE-SECRETE', 'events' => ['reservation.updated.v2']],
        ]));

        $response = $this->get(self::WEBHOOKS);
        $body = (string) $response->getBody();
        $data = $this->data($response);

        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame([
            ['id' => 'W1', 'url' => 'https://hooks.example.test/in', 'events' => ['reservation.created.v2', 'reservation.updated.v2'], 'own' => false],
            ['id' => 'W2', 'url' => 'https://api.casamiza.fr/v1/webhooks/guesty/••••', 'events' => ['reservation.updated.v2'], 'own' => true],
        ], $data['items']);
        self::assertSame('available', $data['activation']);
        self::assertNull($data['endpoint']);
        foreach (['SECRET-QUERY', 'CLE-SECRETE', 'pass'] as $secret) {
            self::assertStringNotContainsString($secret, $body);
        }
        self::assertSame('/v1/webhooks', $this->thirdPartyPaths()[3]);
    }

    public function testNoWebhookGivesAnEmptyList(): void
    {
        $this->connect();
        $this->probe();
        $this->thirdParty->append(self::ok([]));

        $data = $this->data($this->get(self::WEBHOOKS));

        self::assertSame([], $data['items']);
        self::assertSame('available', $data['activation']);
    }

    public function testOurEndpointShowsItsDiagnosticState(): void
    {
        $this->connect();
        $endpoint = $this->storedEndpoint();
        $this->webhookEndpoints->markReceived($endpoint->id, new DateTimeImmutable('2026-12-10 09:00:00 UTC'));
        $this->webhookEndpoints->markRejected($endpoint->id, 'invalid_signature', new DateTimeImmutable('2026-12-11 09:00:00 UTC'));
        $this->probe();
        $this->thirdParty->append(self::ok([
            ['_id' => 'W-OWN', 'url' => 'https://api.casamiza.test/v1/webhooks/guesty/KEY-A', 'events' => GuestyWebhookService::EVENTS],
        ]));

        $data = $this->data($this->get(self::WEBHOOKS));

        self::assertSame('already_active', $data['activation']);
        self::assertTrue($data['items'][0]['own']);
        self::assertSame(['id' => 'W-OWN', 'listed' => true, 'lastReceivedAt' => '2026-12-10T09:00:00+00:00', 'rejectedCount' => 1, 'lastRejectionCode' => 'invalid_signature', 'lastRejectedAt' => '2026-12-11T09:00:00+00:00'], $data['endpoint']);
        self::assertStringNotContainsString('KEY-A', (string) json_encode($data));
    }

    public function testAnEndpointGuestyNoLongerListsIsReported(): void
    {
        $this->connect();
        $this->storedEndpoint();
        $this->probe();
        $this->thirdParty->append(self::ok([]));

        $data = $this->data($this->get(self::WEBHOOKS));

        self::assertFalse($data['endpoint']['listed']);
    }

    public function testCustomFieldsMarkWhatCasamizaUsesAndWhatIsMissing(): void
    {
        $this->connect();
        $this->probe();
        $this->thirdParty->append(self::ok([
            ['fieldId' => 'F1', 'key' => 'cout_ménage', 'displayName' => 'cout_mnage', 'object' => 'listing', 'type' => 'number'],
            ['fieldId' => 'F2', 'key' => 'lien_gps', 'displayName' => 'lien_gps', 'object' => 'listing', 'type' => 'longtext'],
            // Même nom que le champ attendu, mais sur le mauvais objet : ne compte pas.
            ['fieldId' => 'F3', 'key' => 'casamiza_app_url', 'displayName' => 'casamiza_app_url', 'object' => 'listing', 'type' => 'text'],
            ['fieldId' => 'F4', 'key' => 'Machine Cafe', 'displayName' => 'machine_cafe', 'object' => 'listing', 'type' => 'longtext'],
        ]));

        $data = $this->data($this->get(self::FIELDS));

        self::assertSame(['cleaning_cost', null, null, 'coffee_machine'], array_column($data['fields'], 'usedFor'));
        self::assertSame(['F1', 'F2', 'F3', 'F4'], array_column($data['fields'], 'fieldId'));
        // La capsule est facultative : elle ne figure jamais parmi les manquants.
        self::assertSame(['linen_cost', 'guest_app_url'], $data['missing']);
        self::assertSame('/v1/accounts/me/custom-fields', $this->thirdPartyPaths()[3]);
    }

    public function testNothingIsMissingWhenEveryFieldExists(): void
    {
        $this->connect();
        $this->probe();
        $this->thirdParty->append(self::ok([
            ['fieldId' => 'F1', 'key' => 'cout_ménage', 'displayName' => 'cout_mnage', 'object' => 'listing', 'type' => 'number'],
            ['fieldId' => 'F2', 'key' => 'cout_linge', 'displayName' => 'cout_linge', 'object' => 'listing', 'type' => 'number'],
            ['fieldId' => 'F3', 'key' => 'casamiza_app_url', 'displayName' => 'casamiza_app_url', 'object' => 'reservation', 'type' => 'text'],
        ]));

        $data = $this->data($this->get(self::FIELDS));

        self::assertSame([], $data['missing']);
        self::assertSame(['cleaning_cost', 'linen_cost', 'guest_app_url'], array_column($data['fields'], 'usedFor'));
    }

    public function testEachTenantReadsItsOwnGuestyAccount(): void
    {
        // Le tenant B n'a pas branché Guesty : il ne peut pas lire le compte du tenant A.
        $this->connect();

        $response = $this->get(self::WEBHOOKS, 'bob@b.test');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('integration_not_configured', $this->errorCode($response));
    }

    public function testActivationCreatesTheSubscriptionAndKeepsOnlyTheKeyHash(): void
    {
        $this->connect();
        $this->probe();
        $this->thirdParty->append(self::ok(['_id' => 'W9', 'url' => 'x', 'events' => GuestyWebhookService::EVENTS], 201));
        $this->probe();
        $this->thirdParty->append(self::ok(['secret' => self::SECRET]));

        $response = $this->post(self::WEBHOOKS);
        $data = $this->data($response, 201);

        self::assertSame(['id' => 'W9', 'events' => ['reservation.created.v2', 'reservation.updated.v2']], $data);
        $calls = $this->thirdPartyCalls->getArrayCopy();
        $create = $calls[3]['request'];
        self::assertSame('POST', $create->getMethod());
        self::assertSame('/v1/webhooks', $create->getUri()->getPath());
        $sent = json_decode((string) $create->getBody(), true);
        self::assertSame(['reservation.created.v2', 'reservation.updated.v2'], $sent['events']);
        self::assertMatchesRegularExpression('#^https://api\.casamiza\.test/v1/webhooks/guesty/[A-Za-z0-9_-]{43}$#', $sent['url']);
        self::assertSame('/v1/webhooks-v2/secret', $calls[5]['request']->getUri()->getPath());
        self::assertStringContainsString('url=', $calls[5]['request']->getUri()->getQuery());

        $key = basename($sent['url']);
        $stored = $this->webhookEndpoints->findByKeyHash(GuestyWebhookService::hashKey($key));
        self::assertNotNull($stored);
        self::assertSame('tenant-a', $stored->tenantId);
        self::assertSame('W9', $stored->providerWebhookId);
        self::assertSame(self::SECRET, (new Encryptor(str_repeat('k', 32)))->decrypt($stored->signingSecretEncrypted));
        // Ni la clé ni le secret ne sont lisibles en base, ni renvoyés, ni audités.
        self::assertStringNotContainsString($key, (string) json_encode($stored));
        self::assertStringNotContainsString(self::SECRET, $stored->signingSecretEncrypted);
        self::assertStringNotContainsString($key, (string) $response->getBody());
        $audit = array_values(array_filter($this->audit->entries, static fn($e): bool => $e->action === AuditAction::WebhookActivated));
        self::assertCount(1, $audit);
        self::assertStringNotContainsString($key, (string) json_encode($audit[0]));
        self::assertStringNotContainsString('whsec_', (string) json_encode($audit[0]));
    }

    /** Guesty publie le secret une ou deux secondes après la création (404 d'abord, constaté en réel le 14/12/2026). */
    public function testActivationWaitsForGuestyToPublishTheSecret(): void
    {
        $this->connect();
        $this->probe();
        $this->thirdParty->append(self::ok(['_id' => 'W9', 'url' => 'x', 'events' => GuestyWebhookService::EVENTS], 201));
        $this->probe();
        // Même session : trois lectures du secret, les deux premières en 404.
        $this->thirdParty->append(new Response(404, [], (string) json_encode(['error' => ['message' => 'Not Found']])), new Response(404), self::ok(['key' => self::SECRET]));

        $data = $this->data($this->post(self::WEBHOOKS), 201);

        self::assertSame('W9', $data['id']);
        // Une pause avant chaque nouvelle tentative, courte au début.
        self::assertSame([1.0, 1.0], $this->pause->pauses);
        $secretCalls = array_filter($this->thirdPartyCalls->getArrayCopy(), static fn(array $c): bool => $c['request']->getUri()->getPath() === '/v1/webhooks-v2/secret');
        self::assertCount(3, $secretCalls);
        $stored = array_values($this->webhookEndpoints->rows)[0];
        self::assertSame(self::SECRET, (new Encryptor(str_repeat('k', 32)))->decrypt($stored->signingSecretEncrypted));
    }

    public function testActivationGivesUpAndRemovesTheSubscriptionWhenTheSecretNeverAppears(): void
    {
        $this->connect();
        $this->probe();
        $this->thirdParty->append(self::ok(['_id' => 'W9'], 201));
        $this->probe();
        // 7 tentatives, toutes en 404.
        $this->thirdParty->append(...array_fill(0, 7, new Response(404)));
        // Nettoyage.
        $this->probe();
        $this->thirdParty->append(new Response(204));

        $response = $this->post(self::WEBHOOKS);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('webhook_secret_unavailable', $this->errorCode($response));
        self::assertSame([1.0, 1.0, 2.0, 3.0, 5.0, 8.0], $this->pause->pauses);
        self::assertSame([], $this->webhookEndpoints->rows);
        $calls = array_values($this->thirdPartyCalls->getArrayCopy());
        $last = $calls[count($calls) - 1]['request'];
        self::assertSame('DELETE', $last->getMethod());
        self::assertSame('/v1/webhooks/W9', $last->getUri()->getPath());
    }

    public function testASecretFailureOtherThanNotFoundIsNotRetried(): void
    {
        $this->connect();
        $this->probe();
        $this->thirdParty->append(self::ok(['_id' => 'W9'], 201));
        $this->probe();
        $this->thirdParty->append(new Response(500));
        $this->probe();
        $this->thirdParty->append(new Response(204));

        $response = $this->post(self::WEBHOOKS);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('integration_unreachable', $this->errorCode($response));
        self::assertSame([], $this->pause->pauses);
        self::assertSame([], $this->webhookEndpoints->rows);
    }

    public function testActivationIsRefusedWhenAnEndpointAlreadyExists(): void
    {
        $this->connect();
        $this->storedEndpoint();

        $response = $this->post(self::WEBHOOKS);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('webhook_already_active', $this->errorCode($response));
        // Rien n'est demandé à Guesty.
        self::assertCount(2, $this->thirdPartyCalls);
    }

    public function testActivationIsUndoneWhenTheSecretCannotBeRead(): void
    {
        $this->connect();
        $this->probe();
        $this->thirdParty->append(self::ok(['_id' => 'W9'], 201));
        $this->probe();
        $this->thirdParty->append(self::ok(['unexpected' => ['nested' => true]]));
        // Nettoyage : suppression de l'abonnement qu'on ne saurait pas vérifier.
        $this->probe();
        $this->thirdParty->append(new Response(204));

        $response = $this->post(self::WEBHOOKS);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('webhook_secret_unavailable', $this->errorCode($response));
        self::assertSame([], $this->webhookEndpoints->rows);
        $last = $this->thirdPartyCalls->getArrayCopy()[7]['request'];
        self::assertSame('DELETE', $last->getMethod());
        self::assertSame('/v1/webhooks/W9', $last->getUri()->getPath());
    }

    public function testDeactivationDeletesOnGuestyThenLocally(): void
    {
        $this->connect();
        $this->storedEndpoint();
        $this->probe();
        $this->thirdParty->append(new Response(204));

        $response = $this->delete(self::WEBHOOKS . '/W-OWN');

        self::assertSame(204, $response->getStatusCode());
        self::assertSame([], $this->webhookEndpoints->rows);
        $call = $this->thirdPartyCalls->getArrayCopy()[3]['request'];
        self::assertSame('DELETE', $call->getMethod());
        self::assertSame('/v1/webhooks/W-OWN', $call->getUri()->getPath());
        self::assertCount(1, array_filter($this->audit->entries, static fn($e): bool => $e->action === AuditAction::WebhookDeactivated));
    }

    public function testOnlyOurOwnSubscriptionCanBeDeleted(): void
    {
        $this->connect();
        $this->storedEndpoint();

        // Un abonnement d'un autre outil du même compte, ou un identifiant mal formé : refusés sans appel à Guesty.
        foreach (['W-OTHER', 'bad%20id'] as $id) {
            $response = $this->delete(self::WEBHOOKS . '/' . $id);
            self::assertSame(404, $response->getStatusCode(), $id);
            self::assertSame('webhook_not_found', $this->errorCode($response));
        }
        self::assertCount(1, $this->webhookEndpoints->rows);
        self::assertCount(2, $this->thirdPartyCalls);
    }

    public function testATenantCannotDeleteAnotherTenantsSubscription(): void
    {
        $this->connect();
        $this->connect('bob@b.test');
        $this->storedEndpoint('tenant-a', 'W-OWN', 'KEY-A');

        // Bob connaît l'identifiant de l'abonnement de A : il n'a pas d'abonnement à lui, donc 404, et celui de A reste.
        $response = $this->delete(self::WEBHOOKS . '/W-OWN', 'bob@b.test');

        self::assertSame(404, $response->getStatusCode());
        self::assertCount(1, $this->webhookEndpoints->rows);
    }
}
