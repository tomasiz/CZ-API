<?php

declare(strict_types=1);

namespace Casamiza\Domain\Stock;

use DateTimeImmutable;

/** Matériel du tenant courant. Les matériels supprimés (suppression logique) n'apparaissent jamais. */
interface StockItemRepositoryInterface
{
    /** @return list<StockItem> par nom */
    public function all(): array;

    public function find(string $id): ?StockItem;

    /** Comme `find`, en verrouillant la ligne jusqu'à la fin de la transaction (deux ajustements simultanés ne s'écrasent pas). */
    public function findForUpdate(string $id): ?StockItem;

    public function add(StockItem $item): void;

    public function update(StockItem $item): void;

    /** Suppression logique. @return bool faux si le matériel n'existe pas (ou est déjà supprimé) */
    public function delete(string $id, DateTimeImmutable $at): bool;
}
