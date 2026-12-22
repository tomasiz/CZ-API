<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Stock\StockItem;
use Casamiza\Domain\Stock\StockItemRepositoryInterface;
use Casamiza\Shared\TenantContext;
use DateTimeImmutable;

/** Matériel en mémoire, borné au tenant courant comme en base (suppression logique comprise). */
final class InMemoryStockItems implements StockItemRepositoryInterface
{
    /** @var array<string, StockItem> clé « tenant|id » */
    public array $rows = [];

    /** @var array<string, DateTimeImmutable> matériels supprimés, clé « tenant|id » */
    public array $deleted = [];

    public function __construct(private readonly TenantContext $context) {}

    public function all(): array
    {
        $prefix = $this->context->id() . '|';
        $items = [];
        foreach ($this->rows as $key => $item) {
            if (str_starts_with($key, $prefix) && !isset($this->deleted[$key])) {
                $items[] = $item;
            }
        }
        usort($items, static fn(StockItem $a, StockItem $b): int => $a->name <=> $b->name);

        return $items;
    }

    public function find(string $id): ?StockItem
    {
        $key = $this->context->id() . '|' . $id;

        return isset($this->deleted[$key]) ? null : ($this->rows[$key] ?? null);
    }

    public function findForUpdate(string $id): ?StockItem
    {
        return $this->find($id);
    }

    public function add(StockItem $item): void
    {
        $this->rows[$this->context->id() . '|' . $item->id] = $item;
    }

    public function update(StockItem $item): void
    {
        $this->rows[$this->context->id() . '|' . $item->id] = $item;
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
