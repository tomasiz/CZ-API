<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

use Casamiza\Domain\Property\Property;

/**
 * Catégories prédéfinies de la base de connaissance, celles dont Guesty fournit le texte. Elles ne se renomment ni ne se
 * suppriment ; leur nom est traduit par l'application. Arrivée, départ et codes n'en font **pas** partie (décidé le
 * 28/11/2026) : ils ont leurs propres écrans.
 */
enum PredefinedCategory: string
{
    case Wifi = 'wifi';
    case Coffee = 'coffee';
    case Parking = 'parking';
    case Trash = 'trash';
    case Luggage = 'luggage';

    /** Clé d'icône (l'application choisit le dessin). */
    public function icon(): string
    {
        return match ($this) {
            self::Wifi => 'wifi',
            self::Coffee => 'coffee',
            self::Parking => 'car',
            self::Trash => 'trash-2',
            self::Luggage => 'luggage',
        };
    }

    /** Ordre d'origine (à partir de 1). */
    public function position(): int
    {
        return array_search($this, self::cases(), true) + 1;
    }

    /** Ce que Guesty renseigne pour ce logement ; nul si rien. */
    public function guesty(Property $property): ?GuestyKnowledge
    {
        $guide = $property->guide;
        $knowledge = match ($this) {
            self::Wifi => new GuestyKnowledge(wifiName: $guide->wifiName, wifiPassword: $property->access->wifiPassword),
            self::Coffee => new GuestyKnowledge(text: $guide->coffeeMachine),
            self::Parking => new GuestyKnowledge(text: $guide->parkingInstructions),
            self::Trash => new GuestyKnowledge(text: $guide->trashInstructions),
            self::Luggage => new GuestyKnowledge(text: $guide->luggageStorage),
        };

        return $knowledge->isEmpty() ? null : $knowledge;
    }
}
