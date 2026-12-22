<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Persistence;

use Casamiza\Domain\Stock\StockItem;
use Casamiza\Domain\Stock\StockItemRepositoryInterface;
use DateTimeImmutable;

final class PdoStockItemRepository extends BaseRepository implements StockItemRepositoryInterface
{
    protected function table(): string
    {
        return 'stock_items';
    }

    public function all(): array
    {
        return array_map($this->hydrate(...), $this->select('*', 'deleted_at IS NULL', [], 'ORDER BY name, created_at, id'));
    }

    public function find(string $id): ?StockItem
    {
        $row = $this->selectOne('id = :id AND deleted_at IS NULL', ['id' => $id]);

        return $row === null ? null : $this->hydrate($row);
    }

    public function findForUpdate(string $id): ?StockItem
    {
        $rows = $this->select('*', 'id = :id AND deleted_at IS NULL', ['id' => $id], 'LIMIT 1 FOR UPDATE');

        return $rows === [] ? null : $this->hydrate($rows[0]);
    }

    public function add(StockItem $item): void
    {
        $this->insertRow(['id' => $item->id] + $this->values($item));
    }

    public function update(StockItem $item): void
    {
        $this->updateRow($item->id, $this->values($item));
    }

    public function delete(string $id, DateTimeImmutable $at): bool
    {
        $statement = $this->pdo()->prepare('UPDATE stock_items SET deleted_at = :at WHERE tenant_id = :tenant AND id = :id AND deleted_at IS NULL');
        $statement->execute(['at' => DbDate::toDb($at), 'tenant' => $this->tenant->id(), 'id' => $id]);

        return $statement->rowCount() === 1;
    }

    /** @return array<string, mixed> */
    private function values(StockItem $item): array
    {
        return ['name' => $item->name, 'quantity' => $item->quantity, 'buffer_days' => $item->bufferDays];
    }

    /** @param array<array-key, mixed> $row */
    private function hydrate(array $row): StockItem
    {
        return new StockItem((string) $row['id'], (string) $row['name'], (int) $row['quantity'], (int) $row['buffer_days']);
    }
}
