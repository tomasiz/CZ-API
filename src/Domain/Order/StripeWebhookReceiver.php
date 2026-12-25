<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use Casamiza\Domain\Integration\IntegrationService;
use Casamiza\Domain\Payment\WebhookVerifierInterface;
use Casamiza\Domain\Tenant\TenantRepositoryInterface;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Exception\ServiceUnavailableException;
use Casamiza\Shared\TenantContext;
use Psr\Log\LoggerInterface;

/**
 * Message de Stripe reçu sur l'adresse d'un tenant : l'adresse désigne le tenant, **la signature authentifie**. Un tenant
 * inconnu, sans secret, ou une signature refusée donnent la même réponse. Une erreur de traitement remonte (5xx) pour que
 * Stripe réessaie ; tout est rejouable.
 */
final readonly class StripeWebhookReceiver
{
    private const SESSION_EVENTS = ['checkout.session.completed', 'checkout.session.expired'];

    private const REFUND_EVENTS = ['refund.created', 'refund.updated', 'refund.failed'];

    public function __construct(
        private RefundReconciler $refunds,
        private TenantRepositoryInterface $tenants,
        private TenantContext $context,
        private IntegrationService $integrations,
        private WebhookVerifierInterface $verifier,
        private OrderRepositoryInterface $orders,
        private PaymentReconciler $payments,
        private LoggerInterface $logger,
    ) {}

    /**
     * @throws NotFoundException `webhook_not_found`
     * @throws ServiceUnavailableException `payment_unavailable`
     */
    public function receive(string $tenantId, string $signature, string $payload): PaymentOutcome
    {
        if ($this->tenants->find($tenantId) === null) {
            throw new NotFoundException('webhook_not_found');
        }
        $this->context->set($tenantId);
        try {
            $values = $this->integrations->values('stripe');
        } catch (NotFoundException) {
            throw new NotFoundException('webhook_not_found');
        }
        $secret = $values['webhookSecret'] ?? '';
        $event = $secret === '' ? null : $this->verifier->verify($payload, $signature, $secret);
        if ($event === null) {
            $this->logger->warning('stripe_webhook_rejected', ['reason' => $secret === '' ? 'no_secret' : 'invalid_signature']);
            throw new NotFoundException('webhook_not_found');
        }

        $outcome = PaymentOutcome::Ignored;
        if (in_array($event->type, self::REFUND_EVENTS, true)) {
            $outcome = $this->refunds->reconcile($event->objectId, $values['secretKey'] ?? '');
        } elseif (in_array($event->type, self::SESSION_EVENTS, true) && $event->reference !== null) {
            $order = $this->orders->find($event->reference);
            if ($order !== null && $order->checkoutSessionId === $event->objectId) {
                $outcome = $this->payments->reconcile($order, $values['secretKey'] ?? '');
            }
        }
        $this->logger->info('stripe_webhook_processed', ['event' => $event->type, 'order_id' => $event->reference, 'outcome' => $outcome->value]);

        return $outcome;
    }
}
