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
     * Remplace toute la collection d'un logement (à appeler dans une transaction). Réservé aux collections sans catégorie
     * (les étapes d'arrivée).
     *
     * @param list<PropertyMedia> $media positions 1, 2, 3… sans trou
     */
    public function replace(string $propertyId, MediaCollection $collection, array $media): void;

    /** @return list<PropertyMedia> médias de la base de connaissance d'un logement, toutes catégories, dans l'ordre des positions */
    public function knowledgeOf(string $propertyId): array;

    public function findKnowledge(string $propertyId, string $mediaId): ?PropertyMedia;

    public function add(PropertyMedia $media): void;

    /** Modifie la légende et la position d'un média existant. */
    public function update(PropertyMedia $media): void;

    /** @return bool vrai si le média existait */
    public function remove(string $propertyId, string $mediaId): bool;

    /**
     * Range les médias d'une catégorie d'un logement dans l'ordre donné (positions 1, 2, 3…). À appeler dans une transaction ;
     * la liste contient exactement les médias de la catégorie.
     *
     * @param list<string> $orderedIds
     */
    public function reorder(string $propertyId, string $categoryId, array $orderedIds): void;

    public function countInCategory(string $propertyId, string $categoryId): int;

    /** Nombre de médias d'une catégorie, tous logements confondus. */
    public function countForCategory(string $categoryId): int;
}
