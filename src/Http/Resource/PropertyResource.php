<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Extra\VatRates;
use Casamiza\Domain\Property\Property;

/** Représentation JSON d'un logement. */
final class PropertyResource
{
    /**
     * Fiche d'un logement : la ligne de liste + les informations pratiques lues dans Guesty (`guide`) et, **pour un administrateur
     * seulement**, le Wi-Fi et les codes d'accès (`access`, déchiffrés à la lecture ; `null` pour un gestionnaire).
     *
     * @return array<string, mixed>
     */
    public static function detail(Property $property, ?string $ownerName, bool $ownerActive, VatRates $vatRates, bool $admin): array
    {
        return self::toArray($property, $ownerName, $ownerActive, $vatRates) + [
            'guide' => $property->guide->toArray(),
            'access' => $admin ? $property->access->toArray() : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function toArray(Property $property, ?string $ownerName, bool $ownerActive, VatRates $vatRates = new VatRates()): array
    {
        return [
            'id' => $property->id,
            'guestyId' => $property->guestyId,
            'ownerId' => $property->ownerId,
            'ownerName' => $ownerName,
            'ownerActive' => $ownerActive,
            // Vrai quand un administrateur a choisi le propriétaire : la synchronisation Guesty n'y touche plus.
            'ownerManual' => $property->ownerManual,
            'name' => $property->name,
            'address' => $property->address,
            // Nom montré au voyageur : `displayName` (saisi dans Casamiza, jamais écrasé), à défaut `guestyTitle`, à défaut `name`.
            'guestyTitle' => $property->guestyTitle,
            'displayName' => $property->displayName,
            'guestName' => $property->guestName(),
            'hasCover' => $property->coverSourceUrl !== null,
            'cleaningFee' => $property->cleaningFee,
            'linenFee' => $property->linenFee,
            // Les coûts sont saisis TTC dans Guesty ; ces taux (réglages de l'entreprise) servent à afficher leur HT.
            'vatRateCleaning' => $vatRates->cleaning,
            'vatRateLinen' => $vatRates->linen,
            // Faux pour un logement désactivé (ou disparu) dans Guesty.
            'active' => !$property->isArchived(),
        ];
    }
}
