<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/**
 * Matériel qu'un service ou une option consomme. `optionId` nul pour un service au prix unitaire : la consommation est alors
 * `quantity` par unité commandée. Une option qui regroupe d'autres options (`includes`) n'a pas de ligne propre : elle consomme
 * ce que consomment les options regroupées. Sans ligne, le service ou l'option est illimité.
 */
final readonly class ServiceStockLine
{
    public const MAX_QUANTITY = 1000;

    public function __construct(
        public ?string $optionId,
        public string $stockItemId,
        public int $quantity,
    ) {}

    public function remapped(?string $optionId): self
    {
        return new self($optionId, $this->stockItemId, $this->quantity);
    }

    /** @return array{optionId: ?string, stockItemId: string, quantity: int} */
    public function toArray(): array
    {
        return ['optionId' => $this->optionId, 'stockItemId' => $this->stockItemId, 'quantity' => $this->quantity];
    }
}
