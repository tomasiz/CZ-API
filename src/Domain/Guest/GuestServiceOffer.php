<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Service\ServiceMoment;
use DateTimeImmutable;

/**
 * Un service du catalogue tel que le voit un voyageur : textes dans sa langue, prix TTC, et jusqu'à quand il peut le
 * commander pour ce séjour. Aucun identifiant de logement, aucune TVA, aucune donnée de gestion.
 */
final readonly class GuestServiceOffer
{
    public function __construct(
        public string $id,
        public string $name,
        public string $description,
        public string $icon,
        public float $price,
        public ServiceMoment $moment,
        public bool $needsValidation,
        public int $deadlineHours,
        /** Dernier moment où la commande est possible pour ce séjour. */
        public DateTimeImmutable $orderUntil,
        /** Faux quand ce moment est passé. */
        public bool $available,
    ) {}
}
