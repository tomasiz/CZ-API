<?php

declare(strict_types=1);

namespace Casamiza\Domain\Stock;

/** Matériel physique prêté aux voyageurs. `name` est interne (texte simple, jamais montré au voyageur). */
final readonly class StockItem
{
    public function __construct(
        public string $id,
        public string $name,
        /** Quantité totale possédée (jamais négative). */
        public int $quantity,
        /** Jours de nettoyage entre deux séjours, ajoutés à l'occupation. */
        public int $bufferDays = 0,
    ) {}

    public function patched(StockItemPatch $patch): self
    {
        return new self(
            $this->id,
            $patch->name ?? $this->name,
            $patch->quantity ?? $this->quantity,
            $patch->bufferDays ?? $this->bufferDays,
        );
    }

    public function withQuantity(int $quantity): self
    {
        return new self($this->id, $this->name, $quantity, $this->bufferDays);
    }
}
