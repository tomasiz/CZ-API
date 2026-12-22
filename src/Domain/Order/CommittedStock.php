<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use DateTimeImmutable;

/** Unités d'un matériel engagées par les ventes d'une réservation, avec les dates **actuelles** du séjour. */
final readonly class CommittedStock
{
    public function __construct(
        public string $reservationId,
        public DateTimeImmutable $checkIn,
        public DateTimeImmutable $checkOut,
        /** Fuseau du logement ; nul s'il n'est pas renseigné. */
        public ?string $timezone,
        public int $quantity,
    ) {}
}
