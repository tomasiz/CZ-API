<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use Casamiza\Domain\Integration\IntegrationService;
use Casamiza\Shared\Exception\ApiException;
use Psr\Clock\ClockInterface;

/**
 * « Mes commandes » du voyageur. Les paniers en attente sont d'abord relus chez Stripe (un webhook en retard ou perdu ne
 * laisse pas le voyageur sans réponse au retour du paiement). Un panier jamais payé et fermé ou échu n'est pas montré.
 */
final readonly class GuestOrderListService
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private PaymentReconciler $payments,
        private IntegrationService $integrations,
        private ClockInterface $clock,
    ) {}

    /** @return list<Order> */
    public function forReservation(string $reservationId): array
    {
        $awaiting = $this->orders->awaitingCartOrders($reservationId);
        if ($awaiting !== []) {
            try {
                $secretKey = $this->integrations->values('stripe')['secretKey'] ?? '';
                foreach ($awaiting as $order) {
                    $this->payments->reconcile($order, $secretKey);
                }
            } catch (ApiException) {
                // Stripe injoignable ou retiré : la liste reste lisible avec ce qu'on sait.
            }
        }

        $now = $this->clock->now();

        return array_values(array_filter(
            $this->orders->forReservation($reservationId),
            static fn(Order $o): bool => $o->paidAt !== null
                || $o->origin === OrderOrigin::Manual
                || ($o->paymentStatus === PaymentStatus::Awaiting && ($o->expiresAt === null || $o->expiresAt > $now)),
        ));
    }
}
