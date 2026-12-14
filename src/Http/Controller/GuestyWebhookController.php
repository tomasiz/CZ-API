<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Webhook\GuestyWebhookReceiver;
use Casamiza\Http\Response\JsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Point d'entrée des webhooks Guesty (`POST /v1/webhooks/guesty/{clé}`) : public, sans jeton ni cookie. L'authenticité vient de la
 * clé de l'adresse et de la signature Svix, calculée sur le **corps brut** (jamais sur le JSON relu).
 */
final readonly class GuestyWebhookController
{
    public function __construct(
        private GuestyWebhookReceiver $receiver,
        private JsonResponder $json,
    ) {}

    /** @param array<string, string> $args */
    public function receive(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        // En-têtes Svix, ou leur variante `webhook-*` (même contenu, noms de la norme Standard Webhooks).
        $header = static fn(string $name): string => $request->getHeaderLine('svix-' . $name) ?: $request->getHeaderLine('webhook-' . $name);

        $result = $this->receiver->receive(
            $args['key'] ?? '',
            $header('id'),
            $header('timestamp'),
            $header('signature'),
            (string) $body,
        );

        return $this->json->data($response, $result->toArray())->withHeader('Cache-Control', 'no-store');
    }
}
