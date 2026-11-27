<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Persistence;

use Casamiza\Domain\Property\MediaCollection;
use Casamiza\Domain\Property\MediaKind;
use Casamiza\Domain\Property\PropertyMedia;
use Casamiza\Domain\Property\PropertyMediaRepositoryInterface;

final class PdoPropertyMediaRepository extends BaseRepository implements PropertyMediaRepositoryInterface
{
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
            $this->insertRow([
                'id' => $item->id,
                'property_id' => $propertyId,
                'collection' => $collection->value,
                'kind' => $item->kind->value,
                'position' => $item->position,
                'label' => $item->label,
                'path' => $item->path,
                'mime' => $item->mime,
                'size_bytes' => $item->sizeBytes,
                'sha256' => $item->sha256,
            ]);
        }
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
        );
    }
}
