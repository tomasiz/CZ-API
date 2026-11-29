<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

/** Vidéo normalisée : un fichier MP4 temporaire (supprimé par l'appelant après usage) et son image d'aperçu en WebP. */
final readonly class ProcessedVideo
{
    public function __construct(public string $mp4Path, public string $posterWebp, public int $durationSeconds) {}
}
