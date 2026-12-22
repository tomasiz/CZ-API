<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Guest\GuestOptionOffer;
use Casamiza\Domain\Guest\GuestServiceOffer;

/** Service du catalogue vu par un voyageur : texte dans sa langue, prix TTC pour son séjour, mode et disponibilité. Rien de plus. */
final class GuestServiceResource
{
    /** @return array<string, mixed> */
    public static function toArray(GuestServiceOffer $o): array
    {
        return [
            'id' => $o->id,
            'name' => $o->name,
            'description' => $o->description,
            'icon' => $o->icon,
            'moment' => $o->moment->value,
            'pricing' => $o->pricing->value,
            'slotKind' => $o->slotKind?->value,
            'mode' => $o->mode->value,
            'instantUntil' => $o->instantUntil?->format('c'),
            'available' => $o->available,
            'fixedPrice' => $o->fixedPrice,
            'unitPrice' => $o->unitPrice,
            'maxQuantity' => $o->maxQuantity,
            'options' => array_map(static fn(GuestOptionOffer $option): array => [
                'id' => $option->id,
                'label' => $option->label,
                'description' => $option->description,
                'time' => $option->time,
                'price' => $option->price,
                'strikePrice' => $option->strikePrice,
                'available' => $option->available,
                'maxQuantity' => $option->maxQuantity,
            ], $o->options),
        ];
    }
}
