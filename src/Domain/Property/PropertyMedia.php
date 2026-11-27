<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

/** Un fichier (photo ou vidéo) d'un logement, à une position d'une collection. */
final readonly class PropertyMedia
{
    public function __construct(
        public string $id,
        public string $propertyId,
        public MediaCollection $collection,
        public MediaKind $kind,
        /** À partir de 1. */
        public int $position,
        public ?string $label,
        /** Référence opaque du stockage (jamais exposée). */
        public string $path,
        public string $mime,
        public int $sizeBytes,
        public string $sha256,
    ) {}
}
