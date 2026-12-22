<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

use Casamiza\Shared\Rounding;

/** Prix effectif d'un service (ou d'une option) pour un logement et un nombre de nuits. */
final readonly class ResolvedPrice
{
    public function __construct(
        public ?float $fixedPrice,
        public float $unitPrice,
        public int $minNights,
    ) {}

    /** Total TTC pour cette quantité ; nul si la partie fixe n'est pas renseignée (service non proposé). */
    public function total(int $quantity = 1): ?float
    {
        return $this->fixedPrice === null ? null : Rounding::cents($this->fixedPrice + $this->unitPrice * $quantity);
    }
}
