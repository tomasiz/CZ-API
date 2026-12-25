<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use DateTimeImmutable;

/** Ce qui arrive à une vente après sa conclusion : le reste de la vente est figé. */
final readonly class SaleFollowUp
{
    public function __construct(
        /** Membre de l'équipe qui s'en charge. */
        public ?string $assigneeId = null,
        public string $note = '',
        /** Matériel récupéré après le séjour. */
        public ?DateTimeImmutable $returnedAt = null,
        public ?DateTimeImmutable $cancelledAt = null,
        public ?string $refundId = null,
        /** Nul : rien à rembourser par Stripe. */
        public ?RefundStatus $refundStatus = null,
        public float $refundedAmount = 0.0,
    ) {}
}
