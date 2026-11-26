<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Service\Service;

/** Service du catalogue vu par l'administration : textes dans toutes les langues renseignées. */
final class ServiceResource
{
    /** @return array<string, mixed> */
    public static function toArray(Service $s): array
    {
        return [
            'id' => $s->id,
            // Objets JSON même vides (`{}` et non `[]`) : une carte langue → texte.
            'name' => (object) $s->name->values,
            'description' => (object) $s->description->values,
            'icon' => $s->icon,
            'price' => $s->price,
            'vatRate' => $s->vatRate,
            'needsValidation' => $s->needsValidation,
            'moment' => $s->moment->value,
            'deadlineHours' => $s->deadlineHours,
            'active' => $s->active,
            'position' => $s->position,
            'propertyIds' => $s->propertyIds,
        ];
    }
}
