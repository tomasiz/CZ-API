<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Order\StripeWebhookReceiver;
use Casamiza\Http\Response\JsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** `POST /v1/webhooks/stripe/{tenant}` : public ; la signature est calculée sur le **corps brut**. */
final readonly class StripeWebhookController
{
    public function __construct(
        private StripeWebhookReceiver $receiver,
        private JsonResponder $json,
    ) {}

    /** @param array<string, string> $args */
    public function receive(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $outcome = $this->receiver->receive($args['tenant'] ?? '', $request->getHeaderLine('Stripe-Signature'), (string) $body);

        return $this->json->data($response, ['outcome' => $outcome->value])->withHeader('Cache-Control', 'no-store');
    }
}
