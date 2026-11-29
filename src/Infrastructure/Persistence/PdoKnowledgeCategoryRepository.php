<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Persistence;

use Casamiza\Domain\Knowledge\KnowledgeCategory;
use Casamiza\Domain\Knowledge\KnowledgeCategoryRepositoryInterface;
use Casamiza\Domain\Knowledge\PredefinedCategory;
use Casamiza\Domain\Service\LocalizedText;
use DateTimeImmutable;

final class PdoKnowledgeCategoryRepository extends BaseRepository implements KnowledgeCategoryRepositoryInterface
{
    protected function table(): string
    {
        return 'knowledge_categories';
    }

    public function all(): array
    {
        return array_map($this->hydrate(...), $this->select('*', 'deleted_at IS NULL', [], 'ORDER BY position, created_at, id'));
    }

    public function find(string $id): ?KnowledgeCategory
    {
        $row = $this->selectOne('id = :id AND deleted_at IS NULL', ['id' => $id]);

        return $row === null ? null : $this->hydrate($row);
    }

    public function add(KnowledgeCategory $category): void
    {
        $this->insertRow(['id' => $category->id] + $this->values($category));
    }

    public function update(KnowledgeCategory $category): void
    {
        $this->updateRow($category->id, $this->values($category));
    }

    public function delete(string $id, DateTimeImmutable $at): bool
    {
        $statement = $this->pdo()->prepare('UPDATE knowledge_categories SET deleted_at = :at WHERE tenant_id = :tenant AND id = :id AND deleted_at IS NULL');
        $statement->execute(['at' => DbDate::toDb($at), 'tenant' => $this->tenant->id(), 'id' => $id]);

        return $statement->rowCount() === 1;
    }

    public function nextPosition(): int
    {
        $row = $this->selectOne('deleted_at IS NULL', [], 'COALESCE(MAX(position), 0) AS highest');

        return (int) ($row['highest'] ?? 0) + 1;
    }

    /** @return array<string, mixed> */
    private function values(KnowledgeCategory $c): array
    {
        return [
            'code' => $c->predefined?->value,
            'name' => $c->name->toJson(),
            'icon' => $c->icon,
            'position' => $c->position,
            'active' => $c->active ? 1 : 0,
        ];
    }

    /** @param array<array-key, mixed> $row */
    private function hydrate(array $row): KnowledgeCategory
    {
        return new KnowledgeCategory(
            (string) $row['id'],
            is_string($row['code'] ?? null) ? PredefinedCategory::tryFrom($row['code']) : null,
            LocalizedText::fromJson($row['name']),
            (string) $row['icon'],
            (int) $row['position'],
            (bool) $row['active'],
        );
    }
}
