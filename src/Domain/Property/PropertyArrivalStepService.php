<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

use Casamiza\Shared\Exception\NotFoundException;

/** Photos du chemin d'arrivée d'un logement, vues par l'équipe (aucune fenêtre horaire : le voyageur, lui, n'y a accès que de 24 h avant l'arrivée au départ). */
final readonly class PropertyArrivalStepService
{
    public function __construct(
        private PropertyRepositoryInterface $properties,
        private PropertyMediaRepositoryInterface $media,
        private MediaStorageInterface $storage,
    ) {}

    /** @throws NotFoundException `property_not_found` */
    public function count(string $propertyId): int
    {
        $this->properties->find($propertyId) ?? throw new NotFoundException('property_not_found');

        return $this->media->countFor($propertyId, MediaCollection::ArrivalStep);
    }

    /**
     * @return string image WebP
     * @throws NotFoundException `property_not_found`, `photo_not_found`
     */
    public function step(string $propertyId, int $position): string
    {
        $this->properties->find($propertyId) ?? throw new NotFoundException('property_not_found');
        $step = $position >= 1 ? $this->media->find($propertyId, MediaCollection::ArrivalStep, $position) : null;
        if ($step === null || $step->kind !== MediaKind::Image) {
            throw new NotFoundException('photo_not_found');
        }

        return $this->storage->read($step->path) ?? throw new NotFoundException('photo_not_found');
    }
}
