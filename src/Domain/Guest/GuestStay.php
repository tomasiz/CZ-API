<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use DateTimeImmutable;

/**
 * Ce qu'un voyageur voit de son séjour : son prénom, le logement (nom d'affichage, présence d'une photo), les dates. Rien
 * d'autre (ni montants, ni plateforme, ni propriétaire, ni coordonnées) : toute donnée ajoutée ici sort sur une page publique.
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
        /** Le logement a une photo de couverture (à lire sur `GET /guest/property-photo`). */
        public bool $hasCover = false,
        /** Moment du séjour : l'application met en avant ce qu'il appelle. */
        public GuestStayPhase $phase = GuestStayPhase::Before,
    ) {}
}
