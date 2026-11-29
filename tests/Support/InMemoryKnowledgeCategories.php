<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Knowledge\KnowledgeCategory;
use Casamiza\Domain\Knowledge\KnowledgeCategoryRepositoryInterface;
use Casamiza\Shared\TenantContext;
use DateTimeImmutable;

/** Catégories d'informations en mémoire, bornées au tenant courant (suppression logique comprise). */
final class InMemoryKnowledgeCategories implements KnowledgeCategoryRepositoryInterface
{
    /** @var array<string, KnowledgeCategory> clé « tenant|id » */
    public array $rows = [];

    /** @var array<string, DateTimeImmutable> catégories supprimées, clé « tenant|id » */
    public array $deleted = [];

    public function __construct(private readonly TenantContext $context) {}

    public function all(): array
    {
        $prefix = $this->context->id() . '|';
        $categories = [];
        foreach ($this->rows as $key => $category) {
            if (str_starts_with($key, $prefix) && !isset($this->deleted[$key])) {
                $categories[] = $category;
            }
        }
        usort($categories, static fn(KnowledgeCategory $a, KnowledgeCategory $b): int => $a->position <=> $b->position);

        return $categories;
    }

    public function find(string $id): ?KnowledgeCategory
    {
        $key = $this->context->id() . '|' . $id;

        return isset($this->deleted[$key]) ? null : ($this->rows[$key] ?? null);
    }

    public function add(KnowledgeCategory $category): void
    {
        $this->rows[$this->context->id() . '|' . $category->id] = $category;
    }

    public function update(KnowledgeCategory $category): void
    {
        $this->rows[$this->context->id() . '|' . $category->id] = $category;
    }

    public function delete(string $id, DateTimeImmutable $at): bool
    {
        $key = $this->context->id() . '|' . $id;
        if (!isset($this->rows[$key]) || isset($this->deleted[$key])) {
            return false;
        }
        $this->deleted[$key] = $at;

        return true;
    }

    public function nextPosition(): int
    {
        $positions = array_map(static fn(KnowledgeCategory $c): int => $c->position, $this->all());

        return ($positions === [] ? 0 : max($positions)) + 1;
    }
}
