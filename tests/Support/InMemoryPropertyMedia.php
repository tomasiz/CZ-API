<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Property\MediaCollection;
use Casamiza\Domain\Property\PropertyMedia;
use Casamiza\Domain\Property\PropertyMediaRepositoryInterface;
use Casamiza\Shared\TenantContext;

/** Médias des logements en mémoire, bornés au tenant courant comme en base. */
final class InMemoryPropertyMedia implements PropertyMediaRepositoryInterface
{
    /** @var array<string, list<PropertyMedia>> clé « tenant|logement|collection » (étapes d'arrivée) */
    public array $rows = [];

    /** @var array<string, PropertyMedia> médias de la base de connaissance, clé « tenant|identifiant » */
    public array $knowledge = [];

    public function __construct(private readonly TenantContext $context) {}

    private function key(string $propertyId, MediaCollection $collection): string
    {
        return $this->context->id() . '|' . $propertyId . '|' . $collection->value;
    }

    public function listFor(string $propertyId, MediaCollection $collection): array
    {
        $rows = $this->rows[$this->key($propertyId, $collection)] ?? [];
        usort($rows, static fn(PropertyMedia $a, PropertyMedia $b): int => $a->position <=> $b->position);

        return $rows;
    }

    public function find(string $propertyId, MediaCollection $collection, int $position): ?PropertyMedia
    {
        foreach ($this->listFor($propertyId, $collection) as $media) {
            if ($media->position === $position) {
                return $media;
            }
        }

        return null;
    }

    public function countFor(string $propertyId, MediaCollection $collection): int
    {
        return count($this->rows[$this->key($propertyId, $collection)] ?? []);
    }

    public function replace(string $propertyId, MediaCollection $collection, array $media): void
    {
        $this->rows[$this->key($propertyId, $collection)] = $media;
    }

    public function knowledgeOf(string $propertyId): array
    {
        $prefix = $this->context->id() . '|';
        $rows = array_values(array_filter(
            $this->knowledge,
            static fn(PropertyMedia $m, string $key): bool => str_starts_with($key, $prefix) && $m->propertyId === $propertyId,
            ARRAY_FILTER_USE_BOTH,
        ));
        usort($rows, static fn(PropertyMedia $a, PropertyMedia $b): int => $a->position <=> $b->position);

        return $rows;
    }

    public function findKnowledge(string $propertyId, string $mediaId): ?PropertyMedia
    {
        $media = $this->knowledge[$this->context->id() . '|' . $mediaId] ?? null;

        return $media !== null && $media->propertyId === $propertyId ? $media : null;
    }

    public function add(PropertyMedia $media): void
    {
        $this->knowledge[$this->context->id() . '|' . $media->id] = $media;
    }

    public function update(PropertyMedia $media): void
    {
        $key = $this->context->id() . '|' . $media->id;
        if (isset($this->knowledge[$key])) {
            $this->knowledge[$key] = $media;
        }
    }

    public function remove(string $propertyId, string $mediaId): bool
    {
        if ($this->findKnowledge($propertyId, $mediaId) === null) {
            return false;
        }
        unset($this->knowledge[$this->context->id() . '|' . $mediaId]);

        return true;
    }

    public function reorder(string $propertyId, string $categoryId, array $orderedIds): void
    {
        foreach ($orderedIds as $index => $id) {
            $media = $this->findKnowledge($propertyId, $id);
            if ($media !== null && $media->categoryId === $categoryId) {
                $this->knowledge[$this->context->id() . '|' . $id] = $media->withPosition($index + 1);
            }
        }
    }

    public function countInCategory(string $propertyId, string $categoryId): int
    {
        return count(array_filter($this->knowledgeOf($propertyId), static fn(PropertyMedia $m): bool => $m->categoryId === $categoryId));
    }

    public function countForCategory(string $categoryId): int
    {
        $prefix = $this->context->id() . '|';

        return count(array_filter(
            $this->knowledge,
            static fn(PropertyMedia $m, string $key): bool => str_starts_with($key, $prefix) && $m->categoryId === $categoryId,
            ARRAY_FILTER_USE_BOTH,
        ));
    }
}
