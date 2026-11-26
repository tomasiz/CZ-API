<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Guest\GuestServiceOffer;

/** Service du catalogue vu par un voyageur : texte dans sa langue, prix TTC, date limite de commande. Rien de plus. */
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
            'price' => $o->price,
            'moment' => $o->moment->value,
            'needsValidation' => $o->needsValidation,
            'deadlineHours' => $o->deadlineHours,
            'orderUntil' => $o->orderUntil->format('c'),
            'available' => $o->available,
        ];
    }
}
