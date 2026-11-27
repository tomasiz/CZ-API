<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Property\PropertyAccess;
use Casamiza\Domain\Property\PropertyGuide;
use DateTimeImmutable;

/**
 * Livret d'accueil du voyageur. Les informations pratiques sont toujours données ; l'**accès** (Wi-Fi, codes, consignes
 * d'arrivée) n'est rempli que pendant la fenêtre d'ouverture (`GuestGuideService`) : avant et après, seul son état et l'heure
 * d'ouverture sortent.
 */
final readonly class GuestGuide
{
    public function __construct(
        public string $address,
        public PropertyGuide $guide,
        public GuestAccessWindow $window,
        /** Présent seulement quand la fenêtre est ouverte. */
        public ?PropertyAccess $access,
        public DateTimeImmutable $availableFrom,
        /**
         * Ce que le logement propose, **sans en révéler la valeur** : permet d'annoncer « disponible la veille de l'arrivée »
         * pour le Wi-Fi ou les codes avant l'ouverture, et de ne rien afficher quand le logement n'en a pas.
         */
        public bool $hasWifi = false,
        public bool $hasCodes = false,
        public bool $hasArrivalNotes = false,
        /** Le logement a des photos du chemin d'arrivée (sans en donner le nombre avant l'ouverture). */
        public bool $hasArrivalSteps = false,
        /** Nombre d'étapes : seulement quand la fenêtre est ouverte, 0 sinon. */
        public int $arrivalSteps = 0,
    ) {}
}
