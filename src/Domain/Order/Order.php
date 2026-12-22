<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use DateTimeImmutable;

/** Une commande = un paiement, portant une ou plusieurs ventes d'un même séjour. */
final readonly class Order
{
    /** @param list<Sale> $sales */
    public function __construct(
        public string $id,
        public string $reservationId,
        public OrderOrigin $origin,
        public PaymentMethod $paymentMethod,
        public PaymentStatus $paymentStatus,
        public float $amount,
        public ?string $checkoutSessionId,
        /** Fin de la retenue du matériel d'un panier non payé ; nul pour une vente sans échéance. */
        public ?DateTimeImmutable $expiresAt,
        public DateTimeImmutable $createdAt,
        public array $sales = [],
        /** Paiement chez Stripe : sert aux remboursements. */
        public ?string $paymentIntentId = null,
        public ?DateTimeImmutable $paidAt = null,
    ) {}
}
