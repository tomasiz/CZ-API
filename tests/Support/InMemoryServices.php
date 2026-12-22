<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceRepositoryInterface;
use Casamiza\Domain\Service\ServiceStockLine;
use Casamiza\Shared\TenantContext;
use DateTimeImmutable;

/** Catalogue en mémoire, borné au tenant courant comme en base (suppression logique comprise). */
final class InMemoryServices implements ServiceRepositoryInterface
{
    /** @var array<string, Service> clé « tenant|id » */
    public array $rows = [];

    /** @var array<string, DateTimeImmutable> services supprimés, clé « tenant|id » */
    public array $deleted = [];

    public function __construct(private readonly TenantContext $context) {}

    public function all(): array
    {
        $prefix = $this->context->id() . '|';
        $services = [];
        foreach ($this->rows as $key => $service) {
            if (str_starts_with($key, $prefix) && !isset($this->deleted[$key])) {
                $services[] = $service;
            }
        }
        // Tri stable : position, puis ordre de création
        usort($services, static fn(Service $a, Service $b): int => $a->position <=> $b->position);

        return $services;
    }

    public function find(string $id): ?Service
    {
        $key = $this->context->id() . '|' . $id;

        return isset($this->deleted[$key]) ? null : ($this->rows[$key] ?? null);
    }

    public function activeFor(string $propertyId): array
    {
        return array_values(array_filter($this->all(), static fn(Service $s): bool => $s->active && $s->appliesTo($propertyId)));
    }

    public function activeUsingStockItem(string $stockItemId): bool
    {
        return array_any(
            $this->all(),
            static fn(Service $s): bool => $s->active && array_any($s->stock, static fn(ServiceStockLine $l): bool => $l->stockItemId === $stockItemId),
        );
    }

    public function nextPosition(): int
    {
        return max([0, ...array_map(static fn(Service $s): int => $s->position, $this->all())]) + 1;
    }

    public function add(Service $service): void
    {
        $this->rows[$this->context->id() . '|' . $service->id] = $service;
    }

    public function update(Service $service): void
    {
        $this->rows[$this->context->id() . '|' . $service->id] = $service;
    }

    public function delete(string $id, DateTimeImmutable $at): bool
    {
        if ($this->find($id) === null) {
            return false;
        }
        $this->deleted[$this->context->id() . '|' . $id] = $at;

        return true;
    }
}
