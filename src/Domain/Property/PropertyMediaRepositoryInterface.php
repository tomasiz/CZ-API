<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

/** Médias des logements du tenant courant. */
interface PropertyMediaRepositoryInterface
{
    /** @return list<PropertyMedia> dans l'ordre des positions */
    public function listFor(string $propertyId, MediaCollection $collection): array;

    public function find(string $propertyId, MediaCollection $collection, int $position): ?PropertyMedia;

    /** Nombre de médias d'une collection, sans les lire. */
    public function countFor(string $propertyId, MediaCollection $collection): int;

    /**
     * Remplace toute la collection d'un logement (à appeler dans une transaction).
     *
     * @param list<PropertyMedia> $media positions 1, 2, 3… sans trou
     */
    public function replace(string $propertyId, MediaCollection $collection, array $media): void;
}
