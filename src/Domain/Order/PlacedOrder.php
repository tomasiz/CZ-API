<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use DateTimeImmutable;

/** Ce dont la guest-app a besoin pour afficher l'écran de paiement. */
final readonly class PlacedOrder
{
    public function __construct(
        public string $orderId,
        public float $amount,
        public DateTimeImmutable $expiresAt,
        /** Secret propre à la session Stripe : remis au seul voyageur, jamais enregistré ni journalisé. */
        public string $clientSecret,
        public string $publishableKey,
        /** Adresse connue par la réservation, pour préremplir le paiement ; vide sinon. */
        public string $email,
    ) {}
}
