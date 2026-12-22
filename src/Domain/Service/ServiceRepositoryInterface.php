<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

use DateTimeImmutable;

/** Catalogue du tenant courant. Les services supprimés (suppression logique) n'apparaissent jamais. */
interface ServiceRepositoryInterface
{
    /** @return list<Service> dans l'ordre d'affichage (position, puis ordre de création) */
    public function all(): array;

    public function find(string $id): ?Service;

    /**
     * Services actifs qui s'appliquent à ce logement, dans l'ordre d'affichage.
     *
     * @return list<Service>
     */
    public function activeFor(string $propertyId): array;

    /** Un service **actif** (non supprimé) consomme-t-il ce matériel, directement ou par une de ses options ? */
    public function activeUsingStockItem(string $stockItemId): bool;

    /** Position à donner à un nouveau service (après les existants). */
    public function nextPosition(): int;

    public function add(Service $service): void;

    /** Réécrit le service et remplace ses logements. */
    public function update(Service $service): void;

    /** Suppression logique. @return bool faux si le service n'existe pas (ou est déjà supprimé) */
    public function delete(string $id, DateTimeImmutable $at): bool;
}
