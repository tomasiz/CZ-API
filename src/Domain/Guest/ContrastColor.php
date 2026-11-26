<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

/**
 * Couleur du texte à poser sur une couleur de fond choisie par un tenant : blanc ou noir, selon le meilleur contraste
 * (WCAG 2.x). Le pire cas, entre noir et blanc, dépasse toujours 4,5:1 : le texte d'un bouton reste lisible (AA) quelle que
 * soit la couleur choisie.
 */
final class ContrastColor
{
    public const WHITE = '#ffffff';
    public const BLACK = '#000000';

    /** @param string $background `#rrggbb` */
    public static function foreground(string $background): string
    {
        $luminance = self::luminance($background);
        $withWhite = 1.05 / ($luminance + 0.05);
        $withBlack = ($luminance + 0.05) / 0.05;

        return $withWhite >= $withBlack ? self::WHITE : self::BLACK;
    }

    /** Luminance relative WCAG d'une couleur `#rrggbb` (0 = noir, 1 = blanc). */
    public static function luminance(string $hex): float
    {
        $channels = array_map(
            static function (string $pair): float {
                $value = hexdec($pair) / 255;

                return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
            },
            [substr($hex, 1, 2), substr($hex, 3, 2), substr($hex, 5, 2)],
        );

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
