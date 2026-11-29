<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Audit\AuditLogInterface;
use Casamiza\Domain\Knowledge\MediaLimits;
use Casamiza\Domain\Knowledge\MediaProcessorInterface;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Exception\ValidationException;
use Casamiza\Shared\TenantContext;
use Casamiza\Shared\Transaction;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Photos du chemin d'arrivée d'un logement, gérées par l'équipe (administrateurs et gestionnaires, aucune fenêtre horaire :
 * le voyageur, lui, n'y a accès que de 24 h avant l'arrivée au départ).
 *
 * Les étapes sont une liste ordonnée sans catégorie : chaque écriture relit la liste dans la transaction, la modifie en
 * mémoire (ajout à une position, remplacement, suppression, nouvel ordre), la renumérote 1, 2, 3… et la réécrit
 * ({@see PropertyMediaRepositoryInterface::replace}, comme `arrival:import`). Les photos sont des WebP de 960 px de large.
 */
final readonly class PropertyArrivalStepService
{
    public const WIDTH = 960;

    public function __construct(
        private PropertyRepositoryInterface $properties,
        private PropertyMediaRepositoryInterface $media,
        private MediaStorageInterface $storage,
        private MediaProcessorInterface $processor,
        private Transaction $transaction,
        private AuditLogInterface $audit,
        private TenantContext $tenant,
    ) {}

    /** @throws NotFoundException `property_not_found` */
    public function count(string $propertyId): int
    {
        $this->property($propertyId);

        return $this->media->countFor($propertyId, MediaCollection::ArrivalStep);
    }

    /**
     * @return list<PropertyMedia> dans l'ordre des positions
     * @throws NotFoundException `property_not_found`
     */
    public function steps(string $propertyId): array
    {
        $this->property($propertyId);

        return $this->media->listFor($propertyId, MediaCollection::ArrivalStep);
    }

    /**
     * @return string image WebP
     * @throws NotFoundException `property_not_found`, `photo_not_found`
     */
    public function step(string $propertyId, int $position): string
    {
        $this->property($propertyId);
        $step = $position >= 1 ? $this->media->find($propertyId, MediaCollection::ArrivalStep, $position) : null;

        return $this->read($step);
    }

    /**
     * @return string image WebP
     * @throws NotFoundException `property_not_found`, `photo_not_found`
     */
    public function stepById(string $propertyId, string $stepId): string
    {
        $this->property($propertyId);

        return $this->read($this->find($propertyId, $stepId));
    }

    /**
     * Ajoute une photo : à la fin, ou à `$position` (de 1 à N + 1) en décalant les suivantes.
     *
     * @param string $localPath fichier envoyé (le contrôleur le supprime ensuite)
     * @throws NotFoundException `property_not_found`
     * @throws ValidationException `file` : `unsupported_media_type`, `too_large`, `too_many_media`, `invalid_file` ; `position` : `out_of_range`
     */
    public function add(string $propertyId, string $localPath, int $bytes, ?int $position): PropertyMedia
    {
        $property = $this->property($propertyId);
        $count = $this->media->countFor($property->id, MediaCollection::ArrivalStep);
        if ($count >= ArrivalStepsImportService::MAX_STEPS) {
            throw new ValidationException(['file' => ['too_many_media']]);
        }
        if ($position !== null && ($position < 1 || $position > $count + 1)) {
            throw new ValidationException(['position' => ['out_of_range']]);
        }

        $item = $this->store($property->id, $localPath, $bytes, Uuid::uuid7()->toString());
        try {
            $this->transaction->run(function () use ($property, $item, $position): void {
                $steps = $this->media->listFor($property->id, MediaCollection::ArrivalStep);
                $at = min($position ?? count($steps) + 1, count($steps) + 1) - 1;
                array_splice($steps, $at, 0, [$item]);
                $this->media->replace($property->id, MediaCollection::ArrivalStep, self::numbered($steps));
                $this->audit->record(AuditAction::ArrivalStepAdded, 'property', $property->id, $property->name, ['position' => $at + 1, 'steps' => count($steps)]);
            });
        } catch (Throwable $e) {
            $this->storage->delete($item->path);
            throw $e;
        }

        return $item->withPosition(($position ?? $count + 1));
    }

    /**
     * Remplace la photo d'une étape (même identifiant, même position).
     *
     * @throws NotFoundException `property_not_found`, `photo_not_found`
     * @throws ValidationException `file`
     */
    public function replacePhoto(string $propertyId, string $stepId, string $localPath, int $bytes): PropertyMedia
    {
        $property = $this->property($propertyId);
        $current = $this->find($property->id, $stepId) ?? throw new NotFoundException('photo_not_found');

        $item = $this->store($property->id, $localPath, $bytes, $current->id);
        try {
            $this->transaction->run(function () use ($property, $item): void {
                $steps = $this->media->listFor($property->id, MediaCollection::ArrivalStep);
                $position = null;
                foreach ($steps as $index => $step) {
                    if ($step->id === $item->id) {
                        $steps[$index] = $item;
                        $position = $index + 1;
                    }
                }
                if ($position === null) {
                    throw new NotFoundException('photo_not_found');
                }
                $this->media->replace($property->id, MediaCollection::ArrivalStep, self::numbered($steps));
                $this->audit->record(AuditAction::ArrivalStepReplaced, 'property', $property->id, $property->name, ['position' => $position]);
            });
        } catch (Throwable $e) {
            $this->storage->delete($item->path);
            throw $e;
        }
        $this->storage->delete($current->path);

        return $item->withPosition($current->position);
    }

    /**
     * Supprime une étape ; les suivantes remontent d'un cran.
     *
     * @throws NotFoundException `property_not_found`, `photo_not_found`
     */
    public function remove(string $propertyId, string $stepId): void
    {
        $property = $this->property($propertyId);
        $removed = $this->find($property->id, $stepId) ?? throw new NotFoundException('photo_not_found');

        $this->transaction->run(function () use ($property, $removed): void {
            $steps = array_values(array_filter(
                $this->media->listFor($property->id, MediaCollection::ArrivalStep),
                static fn(PropertyMedia $step): bool => $step->id !== $removed->id,
            ));
            $this->media->replace($property->id, MediaCollection::ArrivalStep, self::numbered($steps));
            $this->audit->record(AuditAction::ArrivalStepRemoved, 'property', $property->id, $property->name, ['position' => $removed->position, 'steps' => count($steps)]);
        });
        $this->storage->delete($removed->path);
    }

    /**
     * Fixe l'ordre : `$orderedIds` contient exactement les étapes du logement.
     *
     * @param list<string> $orderedIds
     * @throws NotFoundException `property_not_found`
     * @throws ValidationException `ids` : `invalid_value`
     */
    public function reorder(string $propertyId, array $orderedIds): void
    {
        $property = $this->property($propertyId);

        $this->transaction->run(function () use ($property, $orderedIds): void {
            $steps = $this->media->listFor($property->id, MediaCollection::ArrivalStep);
            $existing = array_map(static fn(PropertyMedia $step): string => $step->id, $steps);
            $given = $orderedIds;
            sort($existing);
            sort($given);
            if ($existing !== $given) {
                throw new ValidationException(['ids' => ['invalid_value']]);
            }
            $byId = [];
            foreach ($steps as $step) {
                $byId[$step->id] = $step;
            }
            $ordered = array_map(static fn(string $id): PropertyMedia => $byId[$id], $orderedIds);
            if ($ordered === $steps) {
                return;
            }
            $this->media->replace($property->id, MediaCollection::ArrivalStep, self::numbered($ordered));
            $this->audit->record(AuditAction::ArrivalStepsReordered, 'property', $property->id, $property->name, ['steps' => count($ordered)]);
        });
    }

    /**
     * Convertit et range la photo (WebP de {@see self::WIDTH} px). Les vidéos sont refusées.
     *
     * @throws ValidationException `file`
     */
    private function store(string $propertyId, string $localPath, int $bytes, string $id): PropertyMedia
    {
        if ($this->processor->kind($localPath) !== MediaKind::Image) {
            throw new ValidationException(['file' => ['unsupported_media_type']]);
        }
        if ($bytes > MediaLimits::MAX_IMAGE_BYTES) {
            throw new ValidationException(['file' => ['too_large']]);
        }

        $image = $this->processor->image($localPath, self::WIDTH);
        $path = $this->storage->put($this->tenant->id(), $image->webp, 'webp');

        return new PropertyMedia($id, $propertyId, MediaCollection::ArrivalStep, MediaKind::Image, 0, null, $path, 'image/webp', strlen($image->webp), hash('sha256', $image->webp));
    }

    /**
     * @param list<PropertyMedia> $steps
     * @return list<PropertyMedia> positions 1, 2, 3…
     */
    private static function numbered(array $steps): array
    {
        $numbered = [];
        foreach ($steps as $index => $step) {
            $numbered[] = $step->withPosition($index + 1);
        }

        return $numbered;
    }

    private function find(string $propertyId, string $stepId): ?PropertyMedia
    {
        foreach ($this->media->listFor($propertyId, MediaCollection::ArrivalStep) as $step) {
            if ($step->id === $stepId) {
                return $step;
            }
        }

        return null;
    }

    /** @throws NotFoundException `photo_not_found` */
    private function read(?PropertyMedia $step): string
    {
        if ($step === null || $step->kind !== MediaKind::Image) {
            throw new NotFoundException('photo_not_found');
        }

        return $this->storage->read($step->path) ?? throw new NotFoundException('photo_not_found');
    }

    private function property(string $id): Property
    {
        return $this->properties->find($id) ?? throw new NotFoundException('property_not_found');
    }
}
