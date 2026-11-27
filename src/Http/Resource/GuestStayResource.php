<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Guest\GuestStay;

/** Séjour vu par le voyageur : prénom, logement, dates. Aucun identifiant interne ni montant. */
final class GuestStayResource
{
    /** @return array<string, mixed> */
    public static function toArray(GuestStay $s): array
    {
        return [
            'firstName' => $s->firstName,
            'property' => ['name' => $s->propertyName, 'hasCover' => $s->hasCover],
            'checkIn' => $s->checkIn->format('c'),
            'checkOut' => $s->checkOut->format('c'),
            'nights' => $s->nights,
            'guests' => $s->guests,
            'phase' => $s->phase->value,
        ];
    }
}
