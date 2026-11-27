<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

/** Petites images WebP valides pour les tests (la couleur distingue deux images). */
final class Webp
{
    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    public static function bytes(int $shade = 0, int $width = 12, int $height = 20): string
    {
        $image = imagecreatetruecolor($width, $height);
        if ($image === false) {
            throw new \RuntimeException('GD indisponible.');
        }
        imagefill($image, 0, 0, (int) imagecolorallocate($image, abs($shade) % 256, 80, 160));
        ob_start();
        imagewebp($image, null, 80);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
