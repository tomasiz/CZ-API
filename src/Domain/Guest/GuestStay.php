<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use DateTimeImmutable;

/**
 * Ce qu'un voyageur voit de son séjour : son prénom, le logement, les dates. Rien d'autre (ni montants, ni plateforme, ni
 * propriétaire, ni coordonnées) : toute donnée ajoutée ici sort sur une page publique.
 */
final readonly class GuestStay
{
    public function __construct(
        public string $firstName,
        public string $propertyName,
        public DateTimeImmutable $checkIn,
        public DateTimeImmutable $checkOut,
        public int $nights,
        public int $guests,
    ) {}
}
