<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

/** Un fichier (photo ou vidéo) d'un logement, à une position d'une collection (et d'une catégorie pour la base de connaissance). */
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
        /** Catégorie de la base de connaissance ; nulle pour les étapes d'arrivée. */
        public ?string $categoryId = null,
        /** Durée d'une vidéo, en secondes. */
        public ?int $durationSeconds = null,
        /** Image d'aperçu d'une vidéo (référence opaque du stockage). */
        public ?string $posterPath = null,
    ) {}

    public function withPosition(int $position): self
    {
        return new self(
            $this->id,
            $this->propertyId,
            $this->collection,
            $this->kind,
            $position,
            $this->label,
            $this->path,
            $this->mime,
            $this->sizeBytes,
            $this->sha256,
            $this->categoryId,
            $this->durationSeconds,
            $this->posterPath,
        );
    }

    public function withLabel(?string $label): self
    {
        return new self(
            $this->id,
            $this->propertyId,
            $this->collection,
            $this->kind,
            $this->position,
            $label,
            $this->path,
            $this->mime,
            $this->sizeBytes,
            $this->sha256,
            $this->categoryId,
            $this->durationSeconds,
            $this->posterPath,
        );
    }
}
