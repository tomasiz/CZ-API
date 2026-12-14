<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guesty;

use Casamiza\Domain\Guesty\GuestyWebhookService;
use Casamiza\Domain\Integration\Provider;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Reservation\Platform;
use Casamiza\Domain\Tenant\Tenant;
use Casamiza\Domain\Tenant\TenantStatus;
use Casamiza\Domain\Webhook\WebhookEndpoint;
use Casamiza\Infrastructure\Security\Encryptor;
use Casamiza\Tests\Auth\AuthTestCase;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * Récepteur des webhooks Guesty (`POST /v1/webhooks/guesty/{clé}`) : authenticité (clé + signature Svix), relecture et enregistrement de
 * la réservation, lien guest app, annulation, boucle d'écriture, isolation entre tenants, diagnostic des rejets.
 */
final class GuestyWebhookReceiverTest extends AuthTestCase
{
    private const RESERVATION = '6779adcbe3f1ea001218a80a';
    private const SECRET_BYTES = 'un-secret-de-test-svix-32-octets!';

    private string $key;

    /** @param array<array-key, mixed> $body */
    private static function ok(array $body): Response
    {
        return new Response(200, [], (string) json_encode($body));
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function guestyReservation(string $status = 'confirmed', string $listing = 'L1', string $source = 'airbnb2', array $overrides = []): array
    {
        return $overrides + [
            '_id' => self::RESERVATION,
            'listingId' => $listing,
            'source' => $source,
            'status' => $status,
            'checkIn' => '2026-09-30T14:00:00.000Z',
            'checkOut' => '2026-10-04T08:00:00.000Z',
            'nightsCount' => 4,
            'guestsCount' => 2,
            'guest' => ['fullName' => 'Jean Dupont'],
            'integration' => ['platform' => 'airbnb2', 'airbnb2' => ['id' => 'HMABC']],
            'money' => ['hostPayout' => 500.5, 'hostServiceFee' => 90, 'totalPaymentFees' => 0, 'totalTaxes' => 0, 'fareCleaning' => 80, 'totalFees' => 80, 'transientOccupancyTax' => 12, 'fareAccommodationAdjusted' => 600, 'payments' => []],
            'atTimeOfConfirmation' => ['taxes' => []],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->thirdParty->append(self::ok(['access_token' => 't', 'expires_in' => 86400, 'token_type' => 'Bearer']), self::ok(['_id' => 'acc-1']));
        $response = $this->request($this->app, 'PUT', '/v1/settings/integrations/guesty', $this->bearer($this->accessToken('alice@a.test')), ['clientId' => 'id-1', 'clientSecret' => 'secret-1']);
        self::assertSame(200, $response->getStatusCode());
        $this->tenants->integrations['tenant-a'] = [Provider::Guesty];
        $this->context->reset();
        $this->context->set('tenant-a');
        $this->properties->add(new Property('prop-a', 'L1', 'owner-a', 'Villa', '', 80.0, 0.0, null));
        $this->context->reset();

        $this->key = $this->storeEndpoint('tenant-a');
    }

    /** Enregistre un abonnement pour ce tenant et renvoie la clé de son adresse (seul son hash est conservé). */
    private function storeEndpoint(string $tenantId): string
    {
        $key = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->webhookEndpoints->add(new WebhookEndpoint(
            'ep-' . $tenantId,
            $tenantId,
            GuestyWebhookService::PROVIDER,
            GuestyWebhookService::hashKey($key),
            'W-' . $tenantId,
            (new Encryptor(str_repeat('k', 32)))->encrypt('whsec_' . base64_encode(self::SECRET_BYTES)),
            GuestyWebhookService::EVENTS,
            new DateTimeImmutable('2026-12-01 10:00:00 UTC'),
        ));

        return $key;
    }

    /** Signature Svix, recalculée ici avec sa propre implémentation (indépendante de celle du code testé). */
    private static function sign(string $id, string $timestamp, string $body): string
    {
        return 'v1,' . base64_encode(hash_hmac('sha256', "$id.$timestamp.$body", self::SECRET_BYTES, true));
    }

    /**
     * @param array<string, mixed>|string $payload
     * @param array<string, string|null> $headers remplace ou (si null) retire un en-tête
     */
    private function deliver(array|string $payload, ?string $key = null, array $headers = [], ?string $signedBody = null): ResponseInterface
    {
        $body = is_string($payload) ? $payload : (string) json_encode($payload);
        $id = 'msg_test';
        $timestamp = (string) $this->clock->now()->getTimestamp();
        $all = array_merge(['svix-id' => $id, 'svix-timestamp' => $timestamp, 'svix-signature' => self::sign($id, $timestamp, $signedBody ?? $body)], $headers);

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/v1/webhooks/guesty/' . ($key ?? $this->key), ['REMOTE_ADDR' => '203.0.113.7'])
            ->withBody((new StreamFactory())->createStream($body))
            ->withHeader('Content-Type', 'application/json');
        foreach ($all as $name => $value) {
            if ($value !== null) {
                $request = $request->withHeader($name, $value);
            }
        }

        return $this->app->handle($request);
    }

    /**
     * @param list<string>|null $changed
     * @return array<string, mixed>
     */
    private static function message(string $event = 'reservation.updated.v2', string $subType = 'CONFIRMED', ?array $changed = null): array
    {
        return [
            'event' => $event,
            'data' => ['reservationId' => self::RESERVATION, 'status' => 'confirmed'],
            'meta' => ['eventId' => 'b708e831-d9fc-44d5-b94a-3ff72a0ef815', 'publishedAt' => '2026-10-07T09:00:00.000Z', 'subType' => $subType] + ($changed === null ? [] : ['changedFields' => $changed]),
        ];
    }

    /** @return array<string, mixed> */
    private function outcomeOf(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return $data;
    }

    private function probe(): void
    {
        $this->thirdParty->append(self::ok(['_id' => 'acc-1']));
    }

    /**
     * Lecture de la réservation chez Guesty (sonde puis résultat).
     *
     * @param array<string, mixed> $reservation
     */
    private function guestyReturns(array $reservation): void
    {
        $this->probe();
        $this->thirdParty->append(self::ok(['results' => [$reservation], 'count' => 1, 'limit' => 100, 'skip' => 0]));
    }

    /**
     * Écriture du lien : sonde, définitions des champs, valeurs actuelles de la réservation, puis (si besoin) la réponse de l'écriture.
     *
     * @param list<array<string, mixed>> $current valeurs actuelles des champs de la réservation
     */
    private function linkFlow(array $current = [], bool $withField = true, bool $write = true): void
    {
        $this->probe();
        $this->thirdParty->append(self::ok($withField ? [['fieldId' => 'F-URL', 'key' => 'casamiza_app_url', 'displayName' => 'casamiza_app_url', 'object' => 'reservation', 'type' => 'text']] : [['fieldId' => 'F-X', 'key' => 'lien_gps', 'displayName' => 'lien_gps', 'object' => 'listing', 'type' => 'longtext']]));
        if (!$withField) {
            return;
        }
        $this->thirdParty->append(self::ok(['reservationId' => self::RESERVATION, 'customFields' => $current]));
        if ($write) {
            $this->thirdParty->append(self::ok(['reservationId' => self::RESERVATION, 'customFields' => []]));
        }
    }

    /** Lien écrit chez Guesty par le dernier PUT de la session de test. */
    private function writtenLink(): string
    {
        foreach (array_reverse($this->thirdPartyCalls->getArrayCopy()) as $call) {
            if ($call['request']->getMethod() === 'PUT' && str_ends_with($call['request']->getUri()->getPath(), '/custom-fields')) {
                $body = json_decode((string) $call['request']->getBody(), true);
                self::assertSame('F-URL', $body['customFields'][0]['fieldId']);

                return (string) $body['customFields'][0]['value'];
            }
        }
        self::fail('Aucun lien écrit chez Guesty.');
    }

    public function testANewConfirmedReservationIsStoredAndItsLinkIsWrittenToGuesty(): void
    {
        $this->guestyReturns(self::guestyReservation());
        $this->linkFlow();

        $response = $this->deliver(self::message('reservation.created.v2'));

        self::assertSame(['outcome' => 'reservation_created', 'link' => 'written'], $this->outcomeOf($response));
        $stored = $this->reservations->byGuestyId('tenant-a', self::RESERVATION);
        self::assertNotNull($stored);
        self::assertSame('prop-a', $stored->propertyId);
        self::assertSame(Platform::Airbnb, $stored->platform);
        self::assertFalse($stored->isArchived());

        // Un seul lien actif, celui qui est écrit chez Guesty, à l'adresse de la guest app du tenant.
        $link = $this->writtenLink();
        self::assertMatchesRegularExpression('#^http://alpha\.localhost:5174/r/[A-Za-z0-9_-]{43}$#', $link);
        $active = array_filter($this->guestTokens->rows, static fn($t): bool => $t->revokedAt === null);
        self::assertCount(1, $active);
        // Le lien est un secret : il n'est ni dans la réponse, ni dans l'état du diagnostic.
        self::assertStringNotContainsString(basename($link), (string) $response->getBody());
        self::assertNotNull($this->webhookEndpoints->rows['ep-tenant-a']->lastReceivedAt);
        self::assertSame(0, $this->webhookEndpoints->rows['ep-tenant-a']->rejectedCount);
    }

    public function testTheSameMessageTwiceChangesNothingAndDoesNotRewriteTheField(): void
    {
        $this->guestyReturns(self::guestyReservation());
        $this->linkFlow();
        $this->outcomeOf($this->deliver(self::message('reservation.created.v2')));
        $link = $this->writtenLink();
        $calls = count($this->thirdPartyCalls);

        // Guesty renvoie le message (doublon) : la réservation est relue, le champ porte déjà ce lien.
        $this->guestyReturns(self::guestyReservation());
        $this->linkFlow([['_id' => 'v1', 'fieldId' => 'F-URL', 'value' => $link]], write: false);
        $result = $this->outcomeOf($this->deliver(self::message('reservation.created.v2')));

        self::assertSame(['outcome' => 'reservation_unchanged', 'link' => 'unchanged'], $result);
        $methods = array_map(static fn(array $c): string => $c['request']->getMethod(), array_slice($this->thirdPartyCalls->getArrayCopy(), $calls));
        self::assertNotContains('PUT', $methods);
        self::assertCount(1, $this->guestTokens->rows);
    }

    public function testAModifiedReservationIsUpdated(): void
    {
        $this->guestyReturns(self::guestyReservation());
        $this->linkFlow();
        $this->outcomeOf($this->deliver(self::message('reservation.created.v2')));
        $link = $this->writtenLink();

        $this->guestyReturns(self::guestyReservation(overrides: ['checkOut' => '2026-10-06T08:00:00.000Z', 'nightsCount' => 6]));
        $this->linkFlow([['_id' => 'v1', 'fieldId' => 'F-URL', 'value' => $link]], write: false);
        $result = $this->outcomeOf($this->deliver(self::message(changed: ['checkOut'])));

        self::assertSame('reservation_updated', $result['outcome']);
        $stored = $this->reservations->byGuestyId('tenant-a', self::RESERVATION);
        self::assertNotNull($stored);
        self::assertSame(6, $stored->nights);
    }

    public function testOurOwnWriteOfTheFieldIsIgnoredSoThereIsNoLoop(): void
    {
        $calls = count($this->thirdPartyCalls);

        $result = $this->outcomeOf($this->deliver(self::message(subType: 'CUSTOM_FIELDS_ALTERED', changed: ['customFields'])));

        self::assertSame(['outcome' => 'ignored_custom_fields_only', 'link' => 'none'], $result);
        // Rien n'est relu chez Guesty ni enregistré.
        self::assertCount($calls, $this->thirdPartyCalls);
        self::assertNull($this->reservations->byGuestyId('tenant-a', self::RESERVATION));
    }

    /** Constaté en prod le 14/12/2026 : l'écho de notre écriture arrive avec `subType` mais sans liste `changedFields`. */
    public function testTheEchoOfOurWriteIsRecognisedByItsSubTypeWhenThereIsNoChangedFieldsList(): void
    {
        $calls = count($this->thirdPartyCalls);

        $result = $this->outcomeOf($this->deliver(self::message(subType: 'CUSTOM_FIELDS_ALTERED')));

        self::assertSame(['outcome' => 'ignored_custom_fields_only', 'link' => 'none'], $result);
        self::assertCount($calls, $this->thirdPartyCalls);
    }

    /**
     * Guesty ne documente pas la forme de `changedFields` : liste de noms, objet dont les clés sont les noms, ou liste d'objets.
     * L'écho de notre écriture est reconnu dans toutes ces formes, tant que `customFields` est seul.
     */
    public function testTheEchoIsRecognisedWhateverTheShapeOfChangedFields(): void
    {
        $shapes = [
            // Forme réelle constatée en prod le 14/12/2026 pour l'écho de notre écriture.
            'legacyCustomFields (réel)' => ['legacyCustomFields'],
            'les deux noms' => ['customFields', 'legacyCustomFields'],
            'objet nom → détail' => ['customFields' => ['from' => [], 'to' => ['x']]],
            'liste d\'objets' => [['field' => 'customFields', 'from' => 1, 'to' => 2]],
            'sous-champ' => ['customFields.6b0857276f083800148d2d86'],
        ];
        foreach ($shapes as $label => $changed) {
            $calls = count($this->thirdPartyCalls);
            $body = [
                'event' => 'reservation.updated.v2',
                'data' => ['reservationId' => self::RESERVATION],
                'meta' => ['subType' => 'CUSTOM_FIELDS_ALTERED', 'changedFields' => $changed],
            ];

            $result = $this->outcomeOf($this->deliver($body));

            self::assertSame('ignored_custom_fields_only', $result['outcome'], $label);
            self::assertCount($calls, $this->thirdPartyCalls, $label);
        }
    }

    public function testAnotherFieldInAnyShapeMakesTheMessageProcessed(): void
    {
        $shapes = [
            'objet' => ['customFields' => [], 'checkOut' => []],
            'liste d\'objets' => [['field' => 'customFields'], ['field' => 'checkOut']],
            'élément illisible' => ['customFields', 12],
            'champs personnalisés et notes' => ['legacyCustomFields', 'notes'],
        ];
        foreach ($shapes as $label => $changed) {
            $this->guestyReturns(self::guestyReservation('reserved'));
            $body = [
                'event' => 'reservation.updated.v2',
                'data' => ['reservationId' => self::RESERVATION],
                'meta' => ['subType' => 'CUSTOM_FIELDS_ALTERED', 'changedFields' => $changed],
            ];

            $result = $this->outcomeOf($this->deliver($body));

            // Relu chez Guesty (pas confirmé et inconnu : ignoré à ce stade, mais bien traité).
            self::assertSame('ignored_not_confirmed', $result['outcome'], $label);
        }
    }

    public function testACustomFieldsSubTypeWithAnotherChangedFieldIsStillProcessed(): void
    {
        $this->guestyReturns(self::guestyReservation());
        $this->linkFlow();

        $result = $this->outcomeOf($this->deliver(self::message(subType: 'CUSTOM_FIELDS_ALTERED', changed: ['customFields', 'checkIn'])));

        self::assertSame('reservation_created', $result['outcome']);
    }

    public function testACustomFieldChangeAlongsideAnotherChangeIsProcessed(): void
    {
        $this->guestyReturns(self::guestyReservation());
        $this->linkFlow();

        $result = $this->outcomeOf($this->deliver(self::message(changed: ['customFields', 'checkOut'])));

        self::assertSame('reservation_created', $result['outcome']);
    }

    public function testAReservationNotYetConfirmedIsIgnored(): void
    {
        $this->guestyReturns(self::guestyReservation('reserved'));

        $result = $this->outcomeOf($this->deliver(self::message('reservation.created.v2')));

        self::assertSame(['outcome' => 'ignored_not_confirmed', 'link' => 'none'], $result);
        self::assertNull($this->reservations->byGuestyId('tenant-a', self::RESERVATION));
        self::assertSame([], $this->guestTokens->rows);
    }

    public function testACancellationArchivesTheReservationAndRevokesItsLink(): void
    {
        $this->guestyReturns(self::guestyReservation());
        $this->linkFlow();
        $this->outcomeOf($this->deliver(self::message('reservation.created.v2')));

        $this->guestyReturns(self::guestyReservation('canceled'));
        $result = $this->outcomeOf($this->deliver(self::message(subType: 'CANCELED')));

        self::assertSame(['outcome' => 'reservation_archived', 'link' => 'revoked'], $result);
        $stored = $this->reservations->byGuestyId('tenant-a', self::RESERVATION);
        self::assertNotNull($stored);
        self::assertTrue($stored->isArchived());
        $token = array_values($this->guestTokens->rows)[0];
        self::assertNotNull($token->revokedAt);
    }

    public function testAReservationOnAnUnknownListingIsLeftToTheNightlySync(): void
    {
        $this->guestyReturns(self::guestyReservation(listing: 'L-UNKNOWN'));

        $result = $this->outcomeOf($this->deliver(self::message('reservation.created.v2')));

        self::assertSame(['outcome' => 'property_unknown', 'link' => 'none'], $result);
        self::assertNull($this->reservations->byGuestyId('tenant-a', self::RESERVATION));
    }

    public function testAnOwnerStayIsStoredWithoutALink(): void
    {
        $this->guestyReturns(self::guestyReservation(source: 'owner'));
        $calls = count($this->thirdPartyCalls);

        $result = $this->outcomeOf($this->deliver(self::message('reservation.created.v2')));

        self::assertSame(['outcome' => 'reservation_created', 'link' => 'not_available'], $result);
        self::assertNotNull($this->reservations->byGuestyId('tenant-a', self::RESERVATION));
        self::assertSame([], $this->guestTokens->rows);
        // Seule la relecture de la réservation a eu lieu chez Guesty (sonde + lecture).
        self::assertCount($calls + 2, $this->thirdPartyCalls);
    }

    public function testTheReservationIsStoredEvenWhenTheGuestyFieldDoesNotExist(): void
    {
        $this->guestyReturns(self::guestyReservation());
        $this->linkFlow(withField: false);

        $result = $this->outcomeOf($this->deliver(self::message('reservation.created.v2')));

        self::assertSame(['outcome' => 'reservation_created', 'link' => 'field_missing'], $result);
        self::assertNotNull($this->reservations->byGuestyId('tenant-a', self::RESERVATION));
    }

    public function testAnUnknownKeyGetsTheSameAnswerAsABadSignature(): void
    {
        $calls = count($this->thirdPartyCalls);

        $unknown = $this->deliver(self::message(), key: str_repeat('a', 43));
        $malformed = $this->deliver(self::message(), key: 'trop-court');
        $badSignature = $this->deliver(self::message(), headers: ['svix-signature' => 'v1,' . base64_encode('faux')]);

        foreach ([$unknown, $malformed, $badSignature] as $response) {
            self::assertSame(404, $response->getStatusCode());
            self::assertSame('webhook_not_found', $this->errorCode($response));
        }
        self::assertCount($calls, $this->thirdPartyCalls);
        self::assertNull($this->reservations->byGuestyId('tenant-a', self::RESERVATION));
    }

    public function testEveryKindOfRejectionIsCountedAndExplained(): void
    {
        $body = (string) json_encode(self::message());
        $cases = [
            'invalid_signature' => ['headers' => ['svix-signature' => 'v1,' . base64_encode('faux')]],
            'missing_headers' => ['headers' => ['svix-id' => null]],
            'timestamp_out_of_range' => ['headers' => ['svix-timestamp' => (string) ($this->clock->now()->getTimestamp() - 3600)]],
        ];
        foreach ($cases as $code => $case) {
            $response = $this->deliver($body, headers: $case['headers']);
            self::assertSame(404, $response->getStatusCode(), $code);
            self::assertSame($code, $this->webhookEndpoints->rows['ep-tenant-a']->lastRejectionCode);
        }
        // Un corps modifié après la signature est refusé.
        $tampered = $this->deliver($body, signedBody: str_replace('CONFIRMED', 'CANCELED', $body));
        self::assertSame(404, $tampered->getStatusCode());

        $endpoint = $this->webhookEndpoints->rows['ep-tenant-a'];
        self::assertSame(4, $endpoint->rejectedCount);
        self::assertSame('invalid_signature', $endpoint->lastRejectionCode);
        self::assertNull($endpoint->lastReceivedAt);
    }

    public function testASignatureListWithAnotherVersionIsAccepted(): void
    {
        $this->guestyReturns(self::guestyReservation('reserved'));
        $body = (string) json_encode(self::message());
        $timestamp = (string) $this->clock->now()->getTimestamp();

        $response = $this->deliver($body, headers: ['svix-signature' => 'v2,autre v1,' . base64_encode('faux') . ' ' . self::sign('msg_test', $timestamp, $body)]);

        self::assertSame('ignored_not_confirmed', $this->outcomeOf($response)['outcome']);
    }

    public function testTheWebhookPrefixedHeadersAreAcceptedToo(): void
    {
        $this->guestyReturns(self::guestyReservation('reserved'));
        $body = (string) json_encode(self::message());
        $timestamp = (string) $this->clock->now()->getTimestamp();
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/v1/webhooks/guesty/' . $this->key)
            ->withBody((new StreamFactory())->createStream($body))
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('webhook-id', 'msg_w')
            ->withHeader('webhook-timestamp', $timestamp)
            ->withHeader('webhook-signature', self::sign('msg_w', $timestamp, $body));

        self::assertSame('ignored_not_confirmed', $this->outcomeOf($this->app->handle($request))['outcome']);
    }

    public function testASignedMessageWithoutAReservationIdIsAcknowledgedButCounted(): void
    {
        $response = $this->deliver(['event' => 'reservation.updated.v2', 'data' => ['reservationId' => 'pas-un-objectid'], 'meta' => []]);

        self::assertSame('ignored_invalid_payload', $this->outcomeOf($response)['outcome']);
        self::assertSame('invalid_payload', $this->webhookEndpoints->rows['ep-tenant-a']->lastRejectionCode);
    }

    public function testAProcessingFailureAsksGuestyToRetryAndIsRecorded(): void
    {
        $this->probe();
        $this->thirdParty->append(new Response(500));

        $response = $this->deliver(self::message('reservation.created.v2'));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('integration_unreachable', $this->errorCode($response));
        $endpoint = $this->webhookEndpoints->rows['ep-tenant-a'];
        self::assertSame('processing_failed', $endpoint->lastRejectionCode);
        self::assertSame(1, $endpoint->rejectedCount);
        // Le message était authentique : il compte comme reçu.
        self::assertNotNull($endpoint->lastReceivedAt);
        self::assertNull($this->reservations->byGuestyId('tenant-a', self::RESERVATION));
    }

    public function testTheTenantComesFromTheKeyNeverFromTheMessage(): void
    {
        // Le tenant B a son abonnement, mais ni Guesty branché ni logement « L1 » : la réservation de A ne peut pas y atterrir.
        $keyB = $this->storeEndpoint('tenant-b');
        $this->tenants->integrations['tenant-b'] = [Provider::Guesty];

        $response = $this->deliver(self::message(), key: $keyB);

        // Sans intégration Guesty pour B : l'erreur est celle de B, et rien n'est enregistré chez A.
        self::assertSame(404, $response->getStatusCode());
        self::assertNull($this->reservations->byGuestyId('tenant-a', self::RESERVATION));
        self::assertNull($this->reservations->byGuestyId('tenant-b', self::RESERVATION));
        self::assertSame(0, $this->webhookEndpoints->rows['ep-tenant-a']->rejectedCount);
    }

    public function testASuspendedTenantIsIgnored(): void
    {
        $this->tenants->tenants['tenant-a'] = new Tenant('tenant-a', 'Conciergerie A', 'alpha', TenantStatus::Suspended);

        $result = $this->outcomeOf($this->deliver(self::message()));

        self::assertSame('ignored_tenant_inactive', $result['outcome']);
    }
}
