<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\ServiceMoment;
use DateTimeImmutable;

/** Un service vendu. Tout est figé à la vente : modifier ou supprimer le catalogue ne change jamais l'historique. */
final readonly class Sale
{
    /** @param array<string, int> $stock unités consommées par identifiant de matériel */
    public function __construct(
        public string $id,
        public string $propertyId,
        public string $serviceId,
        public ?string $optionId,
        public SaleStatus $status,
        public LocalizedText $serviceName,
        /** Vide pour un service sans option. */
        public LocalizedText $optionLabel,
        public ?string $optionTime,
        public int $quantity,
        public float $fixedPrice,
        public float $unitPrice,
        /** Palier de nuits appliqué. */
        public int $minNights,
        public float $total,
        public float $vatRate,
        public ServiceMoment $moment,
        /** Arrivée ou départ du séjour, selon le moment du service. */
        public DateTimeImmutable $executionAt,
        public array $stock = [],
        public SaleFollowUp $followUp = new SaleFollowUp(),
    ) {}

    public function withStatus(SaleStatus $status): self
    {
        return $this->with($status, $this->followUp);
    }

    public function with(SaleStatus $status, SaleFollowUp $followUp): self
    {
        return new self(
            $this->id,
            $this->propertyId,
            $this->serviceId,
            $this->optionId,
            $status,
            $this->serviceName,
            $this->optionLabel,
            $this->optionTime,
            $this->quantity,
            $this->fixedPrice,
            $this->unitPrice,
            $this->minNights,
            $this->total,
            $this->vatRate,
            $this->moment,
            $this->executionAt,
            $this->stock,
            $followUp,
        );
    }
}
