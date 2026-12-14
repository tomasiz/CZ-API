<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guesty;

use Casamiza\Tests\Auth\AuthTestCase;
use GuzzleHttp\Psr7\Response;

/** En local (sans `API_PUBLIC_URL`), Guesty ne peut pas joindre l'API : l'activation du webhook est refusée avant tout appel. */
final class GuestyWebhookLocalTest extends AuthTestCase
{
    private const WEBHOOKS = '/v1/settings/integrations/guesty/webhooks';

    private function connect(): void
    {
        $this->thirdParty->append(
            new Response(200, [], (string) json_encode(['access_token' => 'guesty-token', 'expires_in' => 86400, 'token_type' => 'Bearer'])),
            new Response(200, [], (string) json_encode(['_id' => 'acc-1'])),
        );
        $response = $this->request($this->app, 'PUT', '/v1/settings/integrations/guesty', $this->bearer($this->accessToken()), ['clientId' => 'id-1', 'clientSecret' => 'secret-1']);
        self::assertSame(200, $response->getStatusCode());
    }

    public function testActivationIsRefusedWithoutAPublicAddress(): void
    {
        $this->connect();

        $response = $this->request($this->app, 'POST', self::WEBHOOKS, $this->bearer($this->accessToken()));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('public_url_unavailable', $this->errorCode($response));
        // Rien n'a été demandé à Guesty en plus de la connexion.
        self::assertCount(2, $this->thirdPartyCalls);
        self::assertSame([], $this->webhookEndpoints->rows);
    }

    public function testTheListSaysActivationIsUnavailable(): void
    {
        $this->connect();
        $this->thirdParty->append(
            new Response(200, [], (string) json_encode(['_id' => 'acc-1'])),
            new Response(200, [], (string) json_encode([])),
        );

        $response = $this->request($this->app, 'GET', self::WEBHOOKS, $this->bearer($this->accessToken()));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('public_url_unavailable', $this->json($response)['data']['activation']);
    }

    public function testWhatCountsAsAPublicAddress(): void
    {
        foreach ([
            'https://api.casamiza.fr' => true,
            'https://api.casamiza.fr/' => false,
            'http://api.casamiza.fr' => false,
            'https://localhost' => false,
            'https://api.localhost' => false,
            'https://casamiza' => false,
            'https://192.168.1.10' => false,
            'https://203.0.113.9' => true,
            'https://api.casamiza.fr/v1' => false,
            '' => false,
        ] as $url => $expected) {
            self::assertSame($expected, $this->settings('dev', ['publicUrl' => (string) $url])->hasPublicUrl(), "« $url »");
        }
    }
}
