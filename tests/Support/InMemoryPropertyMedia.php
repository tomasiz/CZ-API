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
    /** @var array<string, list<PropertyMedia>> clé « tenant|logement|collection » */
    public array $rows = [];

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
}
