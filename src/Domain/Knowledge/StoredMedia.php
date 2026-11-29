<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

/** Fichier d'un média prêt à être servi : référence de stockage, type et taille. */
final readonly class StoredMedia
{
    public function __construct(public string $path, public string $mime, public int $size) {}
}
