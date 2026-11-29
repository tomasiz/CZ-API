<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

/** Photo réduite, en WebP. */
final readonly class ProcessedImage
{
    public function __construct(public string $webp, public int $width, public int $height) {}
}
