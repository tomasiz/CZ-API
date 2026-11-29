<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

use Casamiza\Domain\Service\LocalizedText;

/**
 * Catégorie d'informations d'un logement. Prédéfinie (`predefined` renseigné : Guesty fournit son texte, le nom vient de
 * l'application) ou personnalisée (créée par la conciergerie : nom par langue, texte interne seulement).
 */
final readonly class KnowledgeCategory
{
    public function __construct(
        public string $id,
        public ?PredefinedCategory $predefined,
        public LocalizedText $name,
        public string $icon,
        public int $position,
        public bool $active = true,
    ) {}

    public function isPredefined(): bool
    {
        return $this->predefined !== null;
    }

    /** Applique les champs envoyés (les autres restent). Le service refuse avant d'appeler ceci un nom ou une icône sur une prédéfinie. */
    public function patched(KnowledgeCategoryPatch $patch): self
    {
        return new self(
            $this->id,
            $this->predefined,
            $patch->name ?? $this->name,
            $patch->icon ?? $this->icon,
            $patch->position ?? $this->position,
            $patch->active ?? $this->active,
        );
    }
}
