<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Persistence;

use Casamiza\Domain\Knowledge\PropertyKnowledgeRepositoryInterface;
use Casamiza\Domain\Service\LocalizedText;
use Ramsey\Uuid\Uuid;

final class PdoPropertyKnowledgeRepository extends BaseRepository implements PropertyKnowledgeRepositoryInterface
{
    protected function table(): string
    {
        return 'property_knowledge';
    }

    public function forProperty(string $propertyId): array
    {
        $texts = [];
        foreach ($this->select('category_id, text', 'property_id = :property', ['property' => $propertyId]) as $row) {
            $texts[(string) $row['category_id']] = LocalizedText::fromJson($row['text']);
        }

        return $texts;
    }

    public function set(string $propertyId, string $categoryId, LocalizedText $text): void
    {
        $delete = $this->pdo()->prepare('DELETE FROM property_knowledge WHERE tenant_id = :tenant AND property_id = :property AND category_id = :category');
        $delete->execute(['tenant' => $this->tenant->id(), 'property' => $propertyId, 'category' => $categoryId]);

        if ($text->values === []) {
            return;
        }
        $this->insertRow([
            'id' => Uuid::uuid7()->toString(),
            'property_id' => $propertyId,
            'category_id' => $categoryId,
            'text' => $text->toJson(),
        ]);
    }

    public function countForCategory(string $categoryId): int
    {
        $row = $this->selectOne('category_id = :category', ['category' => $categoryId], 'COUNT(*) AS total');

        return (int) ($row['total'] ?? 0);
    }
}
