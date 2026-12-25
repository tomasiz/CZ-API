<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Integration;

use Casamiza\Domain\Payment\CheckoutGatewayInterface;
use Casamiza\Domain\Payment\CheckoutRequest;
use Casamiza\Domain\Payment\CheckoutSession;
use Casamiza\Domain\Payment\CheckoutState;
use Casamiza\Domain\Payment\RefundState;
use Casamiza\Shared\Exception\ServiceUnavailableException;
use Casamiza\Shared\Exception\UnprocessableException;
use Psr\Log\LoggerInterface;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\ExceptionInterface;
use Stripe\Exception\InvalidRequestException;

/**
 * Checkout Sessions avec éléments intégrés (`ui_mode: elements`) : le formulaire de paiement reste dans la guest-app.
 *
 * @see https://docs.stripe.com/api/checkout/sessions
 */
final readonly class StripeCheckoutClient implements CheckoutGatewayInterface
{
    public function __construct(private LoggerInterface $logger) {}

    public function open(string $secretKey, CheckoutRequest $request): CheckoutSession
    {
        $metadata = ['order_id' => $request->orderId, 'tenant_id' => $request->tenantId];
        try {
            $session = StripeApi::client($secretKey)->checkout->sessions->create([
                'mode' => 'payment',
                'ui_mode' => 'elements',
                'line_items' => array_map(static fn(array $line): array => [
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'eur',
                        'unit_amount' => $line['amountCents'],
                        'product_data' => ['name' => $line['name']],
                    ],
                ], $request->lines),
                'expires_at' => $request->expiresAt->getTimestamp(),
                'return_url' => $request->returnUrl,
                'client_reference_id' => $request->orderId,
                'metadata' => $metadata,
                // Les remboursements (lot 5e) et les événements de paiement retrouvent ainsi la commande.
                'payment_intent_data' => ['metadata' => $metadata],
            ], ['idempotency_key' => 'order-' . $request->orderId]);
        } catch (ExceptionInterface $e) {
            throw $this->failure($e);
        }
        if (!is_string($session->client_secret) || $session->client_secret === '') {
            throw new ServiceUnavailableException('payment_unavailable');
        }

        return new CheckoutSession($session->id, $session->client_secret);
    }

    public function state(string $secretKey, string $sessionId): ?CheckoutState
    {
        try {
            $session = StripeApi::client($secretKey)->checkout->sessions->retrieve($sessionId);
        } catch (InvalidRequestException $e) {
            if ($e->getHttpStatus() === 404) {
                return null;
            }
            throw $this->failure($e);
        } catch (ExceptionInterface $e) {
            throw $this->failure($e);
        }
        $intent = $session->payment_intent ?? null;

        return new CheckoutState(
            (string) $session->status,
            $session->payment_status === 'paid',
            is_string($intent) ? $intent : null,
        );
    }

    public function expire(string $secretKey, string $sessionId): bool
    {
        try {
            StripeApi::client($secretKey)->checkout->sessions->expire($sessionId);

            return true;
        } catch (InvalidRequestException $e) {
            // Session inconnue de ce compte (clés changées depuis) : elle ne peut plus être payée par nous.
            if ($e->getHttpStatus() === 404) {
                return true;
            }
        } catch (ExceptionInterface $e) {
            throw $this->failure($e);
        }

        // Refus : la session n'est plus ouverte. Seul son état dit si elle a été payée.
        $state = $this->state($secretKey, $sessionId);

        return match ($state === null ? 'expired' : $state->status) {
            'complete' => false,
            'expired' => true,
            default => throw new ServiceUnavailableException('payment_unavailable'),
        };
    }

    public function refund(string $secretKey, string $paymentIntentId, int $amountCents, string $saleId): RefundState
    {
        try {
            $refund = StripeApi::client($secretKey)->refunds->create([
                'payment_intent' => $paymentIntentId,
                'amount' => $amountCents,
                'metadata' => ['sale_id' => $saleId],
            ], ['idempotency_key' => 'refund-' . $saleId]);
        } catch (InvalidRequestException $e) {
            // Tout le paiement a déjà été rendu depuis Stripe : la vente peut être annulée.
            if ($e->getStripeCode() === 'charge_already_refunded') {
                return new RefundState(null, 'succeeded');
            }
            $this->failure($e);
            throw new UnprocessableException('refund_refused');
        } catch (ExceptionInterface $e) {
            throw $this->failure($e);
        }

        return new RefundState($refund->id, (string) $refund->status);
    }

    public function refundState(string $secretKey, string $refundId): ?RefundState
    {
        try {
            $refund = StripeApi::client($secretKey)->refunds->retrieve($refundId);
        } catch (InvalidRequestException $e) {
            if ($e->getHttpStatus() === 404) {
                return null;
            }
            throw $this->failure($e);
        } catch (ExceptionInterface $e) {
            throw $this->failure($e);
        }

        return new RefundState($refund->id, (string) $refund->status);
    }

    private function failure(ExceptionInterface $e): ServiceUnavailableException
    {
        // Ni le message ni les paramètres : le message de Stripe peut citer un morceau de la clé.
        $this->logger->warning('stripe_request_failed', [
            'error' => $e::class,
            'status' => $e instanceof ApiErrorException ? $e->getHttpStatus() : null,
            'stripe_code' => $e instanceof ApiErrorException ? $e->getStripeCode() : null,
        ]);

        return new ServiceUnavailableException('payment_unavailable');
    }
}
