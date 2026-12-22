<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Integration;

use Casamiza\Domain\Payment\WebhookEvent;
use Casamiza\Domain\Payment\WebhookVerifierInterface;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

/** Signature `Stripe-Signature` (HMAC et horodatage, 5 minutes de tolérance), vérifiée par la bibliothèque officielle. */
final readonly class StripeWebhookVerifier implements WebhookVerifierInterface
{
    public function verify(string $payload, string $signature, string $secret): ?WebhookEvent
    {
        try {
            $event = Webhook::constructEvent($payload, $signature, $secret);
        } catch (SignatureVerificationException|UnexpectedValueException) {
            return null;
        }
        $object = $event->data->object ?? null;
        $id = $object->id ?? null;
        if (!is_string($id)) {
            return null;
        }
        $reference = $object->client_reference_id ?? null;

        return new WebhookEvent((string) $event->type, $id, is_string($reference) ? $reference : null);
    }
}
