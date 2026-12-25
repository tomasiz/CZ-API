<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use Casamiza\Domain\Owner\Owner;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Domain\User\User;
use DateTimeImmutable;

/** Une vente avec ce qu'il faut pour la traiter : commande, séjour **actuel**, logement, responsable. */
final readonly class SaleView
{
    /** @param list<array{itemId: string, name: string, quantity: int}> $stock */
    public function __construct(
        public Sale $sale,
        public Order $order,
        public ?Reservation $reservation,
        public ?Property $property,
        public ?Owner $owner,
        public ?User $assignee,
        public DateTimeImmutable $executionAt,
        public array $stock,
    ) {}
}
