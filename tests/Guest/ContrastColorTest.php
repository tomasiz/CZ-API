<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Domain\Guest\ContrastColor;
use PHPUnit\Framework\TestCase;

final class ContrastColorTest extends TestCase
{
    public function testItPicksTheReadableSide(): void
    {
        self::assertSame(ContrastColor::BLACK, ContrastColor::foreground('#ffffff'));
        self::assertSame(ContrastColor::WHITE, ContrastColor::foreground('#000000'));
        self::assertSame(ContrastColor::WHITE, ContrastColor::foreground('#0f766e'));
        self::assertSame(ContrastColor::BLACK, ContrastColor::foreground('#facc15'));
    }

    /** Quelle que soit la couleur choisie par un tenant, son texte atteint le niveau AA (4,5:1). */
    public function testNoColorEverFallsBelowAa(): void
    {
        $worst = 21.0;
        for ($r = 0; $r < 256; $r += 5) {
            for ($g = 0; $g < 256; $g += 5) {
                for ($b = 0; $b < 256; $b += 5) {
                    $hex = sprintf('#%02x%02x%02x', $r, $g, $b);
                    $background = ContrastColor::luminance($hex);
                    $text = ContrastColor::luminance(ContrastColor::foreground($hex));
                    $ratio = (max($background, $text) + 0.05) / (min($background, $text) + 0.05);
                    $worst = min($worst, $ratio);
                }
            }
        }

        self::assertGreaterThanOrEqual(4.5, $worst);
    }
}
