<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

use Casamiza\Domain\Service\LocalizedText;

/** Textes internes des logements du tenant courant (un par logement et catégorie). */
interface PropertyKnowledgeRepositoryInterface
{
    /** @return array<string, LocalizedText> texte interne par identifiant de catégorie (seulement ceux qui existent) */
    public function forProperty(string $propertyId): array;

    /** Remplace le texte ; un texte vide supprime la ligne. */
    public function set(string $propertyId, string $categoryId, LocalizedText $text): void;

    /** Nombre de logements qui ont un texte interne dans cette catégorie. */
    public function countForCategory(string $categoryId): int;
}
