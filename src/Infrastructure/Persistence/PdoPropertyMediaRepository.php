<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Persistence;

use Casamiza\Domain\Property\MediaCollection;
use Casamiza\Domain\Property\MediaKind;
use Casamiza\Domain\Property\PropertyMedia;
use Casamiza\Domain\Property\PropertyMediaRepositoryInterface;

final class PdoPropertyMediaRepository extends BaseRepository implements PropertyMediaRepositoryInterface
{
    /** Décalage temporaire des positions pendant un réordonnancement (l'index unique interdit deux médias à la même position). */
    private const REORDER_OFFSET = 100000;

    protected function table(): string
    {
        return 'property_media';
    }

    public function listFor(string $propertyId, MediaCollection $collection): array
    {
        $rows = $this->select(
            '*',
            'property_id = :property AND collection = :collection',
            ['property' => $propertyId, 'collection' => $collection->value],
            'ORDER BY position',
        );

        return array_map($this->hydrate(...), $rows);
    }

    public function find(string $propertyId, MediaCollection $collection, int $position): ?PropertyMedia
    {
        $row = $this->selectOne(
            'property_id = :property AND collection = :collection AND position = :position',
            ['property' => $propertyId, 'collection' => $collection->value, 'position' => $position],
        );

        return $row === null ? null : $this->hydrate($row);
    }

    public function countFor(string $propertyId, MediaCollection $collection): int
    {
        $row = $this->selectOne(
            'property_id = :property AND collection = :collection',
            ['property' => $propertyId, 'collection' => $collection->value],
            'COUNT(*) AS total',
        );

        return (int) ($row['total'] ?? 0);
    }

    public function replace(string $propertyId, MediaCollection $collection, array $media): void
    {
        $delete = $this->pdo()->prepare('DELETE FROM property_media WHERE tenant_id = :tenant AND property_id = :property AND collection = :collection');
        $delete->execute(['tenant' => $this->tenant->id(), 'property' => $propertyId, 'collection' => $collection->value]);

        foreach ($media as $item) {
            $this->add($item);
        }
    }

    public function knowledgeOf(string $propertyId): array
    {
        $rows = $this->select(
            '*',
            'property_id = :property AND collection = :collection',
            ['property' => $propertyId, 'collection' => MediaCollection::Knowledge->value],
            'ORDER BY position, created_at, id',
        );

        return array_map($this->hydrate(...), $rows);
    }

    public function findKnowledge(string $propertyId, string $mediaId): ?PropertyMedia
    {
        $row = $this->selectOne(
            'property_id = :property AND collection = :collection AND id = :id',
            ['property' => $propertyId, 'collection' => MediaCollection::Knowledge->value, 'id' => $mediaId],
        );

        return $row === null ? null : $this->hydrate($row);
    }

    public function add(PropertyMedia $media): void
    {
        $this->insertRow([
            'id' => $media->id,
            'property_id' => $media->propertyId,
            'collection' => $media->collection->value,
            'category_id' => $media->categoryId,
            'kind' => $media->kind->value,
            'position' => $media->position,
            'label' => $media->label,
            'path' => $media->path,
            'mime' => $media->mime,
            'size_bytes' => $media->sizeBytes,
            'sha256' => $media->sha256,
            'duration_seconds' => $media->durationSeconds,
            'poster_path' => $media->posterPath,
        ]);
    }

    public function update(PropertyMedia $media): void
    {
        $this->updateRow($media->id, ['label' => $media->label, 'position' => $media->position]);
    }

    public function remove(string $propertyId, string $mediaId): bool
    {
        $statement = $this->pdo()->prepare('DELETE FROM property_media WHERE tenant_id = :tenant AND property_id = :property AND id = :id');
        $statement->execute(['tenant' => $this->tenant->id(), 'property' => $propertyId, 'id' => $mediaId]);

        return $statement->rowCount() === 1;
    }

    public function reorder(string $propertyId, string $categoryId, array $orderedIds): void
    {
        $shift = $this->pdo()->prepare(
            'UPDATE property_media SET position = position + :offset WHERE tenant_id = :tenant AND property_id = :property AND collection = :collection AND category_id = :category',
        );
        $shift->execute([
            'offset' => self::REORDER_OFFSET,
            'tenant' => $this->tenant->id(),
            'property' => $propertyId,
            'collection' => MediaCollection::Knowledge->value,
            'category' => $categoryId,
        ]);

        $set = $this->pdo()->prepare(
            'UPDATE property_media SET position = :position WHERE tenant_id = :tenant AND property_id = :property AND category_id = :category AND id = :id',
        );
        foreach ($orderedIds as $index => $id) {
            $set->execute([
                'position' => $index + 1,
                'tenant' => $this->tenant->id(),
                'property' => $propertyId,
                'category' => $categoryId,
                'id' => $id,
            ]);
        }
    }

    public function countInCategory(string $propertyId, string $categoryId): int
    {
        $row = $this->selectOne(
            'property_id = :property AND category_id = :category',
            ['property' => $propertyId, 'category' => $categoryId],
            'COUNT(*) AS total',
        );

        return (int) ($row['total'] ?? 0);
    }

    public function countForCategory(string $categoryId): int
    {
        $row = $this->selectOne('category_id = :category', ['category' => $categoryId], 'COUNT(*) AS total');

        return (int) ($row['total'] ?? 0);
    }

    /** @param array<array-key, mixed> $row */
    private function hydrate(array $row): PropertyMedia
    {
        return new PropertyMedia(
            (string) $row['id'],
            (string) $row['property_id'],
            MediaCollection::from((string) $row['collection']),
            MediaKind::from((string) $row['kind']),
            (int) $row['position'],
            is_string($row['label'] ?? null) ? $row['label'] : null,
            (string) $row['path'],
            (string) $row['mime'],
            (int) $row['size_bytes'],
            (string) $row['sha256'],
            is_string($row['category_id'] ?? null) ? $row['category_id'] : null,
            isset($row['duration_seconds']) ? (int) $row['duration_seconds'] : null,
            is_string($row['poster_path'] ?? null) ? $row['poster_path'] : null,
        );
    }
}
