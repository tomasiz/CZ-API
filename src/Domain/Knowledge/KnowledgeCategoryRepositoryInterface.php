<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

use DateTimeImmutable;

/** Catégories d'informations du tenant courant (suppression logique). */
interface KnowledgeCategoryRepositoryInterface
{
    /** @return list<KnowledgeCategory> non supprimées, dans l'ordre des positions */
    public function all(): array;

    public function find(string $id): ?KnowledgeCategory;

    public function add(KnowledgeCategory $category): void;

    public function update(KnowledgeCategory $category): void;

    /** @return bool vrai si la catégorie existait et n'était pas déjà supprimée */
    public function delete(string $id, DateTimeImmutable $at): bool;

    public function nextPosition(): int;
}
