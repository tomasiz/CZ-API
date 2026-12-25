<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use Casamiza\Domain\Payment\CheckoutGatewayInterface;
use Casamiza\Shared\Exception\ServiceUnavailableException;
use Casamiza\Shared\Transaction;

/** Recopie l'état d'un remboursement, **relu** chez Stripe : le message d'un webhook ne fait jamais foi. */
final readonly class RefundReconciler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private CheckoutGatewayInterface $checkout,
        private Transaction $transaction,
    ) {}

    /** @throws ServiceUnavailableException `payment_unavailable` */
    public function reconcile(string $refundId, string $secretKey): PaymentOutcome
    {
        // Un remboursement fait depuis Stripe, ou qu'on n'a pas encore enregistré : rien à mettre à jour.
        if ($this->orders->findByRefundId($refundId) === null) {
            return PaymentOutcome::Ignored;
        }
        $state = $this->checkout->refundState($secretKey, $refundId);
        if ($state === null) {
            return PaymentOutcome::Ignored;
        }
        $status = RefundStatus::fromStripe($state->status);

        return $this->transaction->run(function () use ($refundId, $status): PaymentOutcome {
            $order = $this->orders->findByRefundId($refundId);
            foreach ($order->sales ?? [] as $sale) {
                $followUp = $sale->followUp;
                if ($followUp->refundId !== $refundId) {
                    continue;
                }
                $this->orders->updateSale($sale->with($sale->status, new SaleFollowUp(
                    $followUp->assigneeId,
                    $followUp->note,
                    $followUp->returnedAt,
                    $followUp->cancelledAt,
                    $refundId,
                    $status,
                    $followUp->refundedAmount,
                )));

                return PaymentOutcome::RefundUpdated;
            }

            return PaymentOutcome::Ignored;
        });
    }
}
