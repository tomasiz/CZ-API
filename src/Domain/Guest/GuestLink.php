<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

/** Lien d'accès d'un voyageur à sa réservation (le secret est dans l'adresse : ne jamais le journaliser). */
final readonly class GuestLink
{
    public function __construct(
        public string $url,
        /** Vrai si ce lien vient d'être émis, faux si c'est le lien déjà actif qui est relu. */
        public bool $created,
    ) {}
}
