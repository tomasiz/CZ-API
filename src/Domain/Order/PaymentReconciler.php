<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use Casamiza\Domain\Payment\CheckoutGatewayInterface;
use Casamiza\Shared\Exception\ServiceUnavailableException;
use Casamiza\Shared\Transaction;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Met une commande à l'heure de Stripe en **relisant** sa session : ni le navigateur ni le contenu d'un webhook ne disent
 * qu'une commande est payée. Un seul chemin pour le webhook, le rattrapage et la liste du voyageur ; rejouable sans effet.
 */
final readonly class PaymentReconciler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private CheckoutGatewayInterface $checkout,
        private Transaction $transaction,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /** @throws ServiceUnavailableException `payment_unavailable` */
    public function reconcile(Order $order, string $secretKey): PaymentOutcome
    {
        if ($order->paymentStatus === PaymentStatus::Paid) {
            return PaymentOutcome::AlreadyPaid;
        }
        if ($order->checkoutSessionId === null) {
            return PaymentOutcome::Ignored;
        }
        $state = $this->checkout->state($secretKey, $order->checkoutSessionId);
        if ($state === null) {
            return PaymentOutcome::Ignored;
        }
        if ($state->paid) {
            $paid = $this->transaction->run(fn(): bool => $this->orders->markPaid($order->id, $state->paymentIntentId, $this->clock->now()));
            if ($paid && $order->paymentStatus !== PaymentStatus::Awaiting) {
                // Ne devrait pas arriver : une session fermée ne se paie pas. À vérifier (stock, remboursement).
                $this->logger->warning('order_paid_after_closing', ['order_id' => $order->id, 'previous' => $order->paymentStatus->value]);
            }

            return $paid ? PaymentOutcome::Paid : PaymentOutcome::AlreadyPaid;
        }
        if ($state->status === 'expired') {
            $this->orders->close($order->id, PaymentStatus::Expired);

            return PaymentOutcome::Expired;
        }

        return PaymentOutcome::Pending;
    }
}
