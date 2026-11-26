<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guesty;

use Casamiza\Domain\Property\PropertyAccess;
use Casamiza\Domain\Property\PropertyGuide;

/** Logement tel que Guesty le décrit (lecture seule). */
final readonly class GuestyListing
{
    public function __construct(
        public string $guestyId,
        public string $name,
        public string $address,
        public bool $active,
        /** Identifiant Guesty du propriétaire (le premier si Guesty en désigne plusieurs). */
        public ?string $ownerGuestyId,
        /** Coût du ménage (€), champ personnalisé `cout_ménage` ; 0 s'il n'est pas renseigné. */
        public float $cleaningFee,
        /** Coût du linge (€), champ personnalisé `cout_linge` ; 0 s'il n'est pas renseigné. */
        public float $linenFee,
        /** Titre public de l'annonce (`title`), nul s'il est vide. Le nom interne est `$name` (`nickname`). */
        public ?string $title = null,
        /** Adresse https de la première photo de l'annonce (`pictures[0]`), nulle sans photo. */
        public ?string $coverUrl = null,
        /** Informations pratiques (couchages, horaires, parking…). */
        public PropertyGuide $guide = new PropertyGuide(),
        /** Wi-Fi et codes d'accès (secrets). */
        public PropertyAccess $access = new PropertyAccess(),
    ) {}
}
