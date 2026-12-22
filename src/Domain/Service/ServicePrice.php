<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/**
 * Une ligne de prix TTC : total = `fixedPrice` + `unitPrice` × quantité. `optionId` nul pour un service sans option ;
 * `propertyId` nul = prix par défaut ; `minNights` = palier (la ligne au plus grand seuil qui ne dépasse pas les nuits du séjour).
 * `fixedPrice` nul = partie fixe pas encore renseignée pour ce logement : le service n'est alors pas proposé.
 */
final readonly class ServicePrice
{
    public function __construct(
        public ?string $optionId,
        public ?string $propertyId,
        public int $minNights,
        public ?float $fixedPrice,
        public float $unitPrice,
    ) {}

    public function remapped(?string $optionId): self
    {
        return new self($optionId, $this->propertyId, $this->minNights, $this->fixedPrice, $this->unitPrice);
    }

    /** @return array{optionId: ?string, propertyId: ?string, minNights: int, fixedPrice: ?float, unitPrice: float} */
    public function toArray(): array
    {
        return [
            'optionId' => $this->optionId,
            'propertyId' => $this->propertyId,
            'minNights' => $this->minNights,
            'fixedPrice' => $this->fixedPrice,
            'unitPrice' => $this->unitPrice,
        ];
    }
}
