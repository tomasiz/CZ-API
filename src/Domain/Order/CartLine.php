<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

/** Une ligne du panier telle que la demande le voyageur. Aucun prix : il est toujours recalculé. */
final readonly class CartLine
{
    public function __construct(
        public string $serviceId,
        public ?string $optionId,
        public int $quantity,
    ) {}
}
