<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

/** Contenu vérifié d'un lien de lecture vidéo : le tenant, la réservation et l'unique média qu'il ouvre. */
final readonly class GuestMediaClaims
{
    public function __construct(
        public string $tenantId,
        public string $reservationId,
        public string $mediaId,
    ) {}
}
