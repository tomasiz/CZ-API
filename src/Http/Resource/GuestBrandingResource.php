<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Guest\GuestBranding;

/** Habillage public d'un tenant : rien de plus que ce que la page affiche. Le logo se lit sur `/guest/branding/logo`. */
final class GuestBrandingResource
{
    /** @return array<string, mixed> */
    public static function toArray(GuestBranding $b): array
    {
        return [
            'name' => $b->name,
            'primaryColor' => $b->primaryColor,
            'primaryForeground' => $b->primaryForeground,
            'primaryColorDark' => $b->primaryColorDark,
            'primaryForegroundDark' => $b->primaryForegroundDark,
            'hasLogo' => $b->hasLogo,
        ];
    }
}
