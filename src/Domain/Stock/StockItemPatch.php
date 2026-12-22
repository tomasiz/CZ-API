<?php

declare(strict_types=1);

namespace Casamiza\Domain\Stock;

/** Modification partielle d'un matériel : un champ nul reste inchangé. */
final readonly class StockItemPatch
{
    public function __construct(
        public ?string $name = null,
        public ?int $quantity = null,
        public ?int $bufferDays = null,
    ) {}
}
