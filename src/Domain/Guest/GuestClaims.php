<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

/** Contenu vérifié du jeton d'accès d'un voyageur : le tenant et l'unique réservation qu'il peut lire. */
final readonly class GuestClaims
{
    public function __construct(
        public string $tenantId,
        public string $reservationId,
    ) {}
}
