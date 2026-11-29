<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Audit\AuditLogInterface;
use Casamiza\Domain\Property\MediaCollection;
use Casamiza\Domain\Property\MediaKind;
use Casamiza\Domain\Property\MediaStorageInterface;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyMedia;
use Casamiza\Domain\Property\PropertyMediaRepositoryInterface;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Exception\ValidationException;
use Casamiza\Shared\TenantContext;
use Casamiza\Shared\Transaction;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Base de connaissance d'un logement : pour chaque catégorie, le texte de Guesty (lu à la volée, lecture seule), le texte
 * interne (toujours modifiable, il s'ajoute à celui de Guesty) et les médias. Administrateurs et gestionnaires.
 */
final readonly class PropertyKnowledgeService
{
    public function __construct(
        private KnowledgeCategoryService $categories,
        private KnowledgeCategoryRepositoryInterface $categoryRepository,
        private PropertyKnowledgeRepositoryInterface $texts,
        private PropertyMediaRepositoryInterface $media,
        private PropertyRepositoryInterface $properties,
        private MediaStorageInterface $storage,
        private MediaProcessorInterface $processor,
        private Transaction $transaction,
        private AuditLogInterface $audit,
        private TenantContext $tenant,
    ) {}

    /**
     * @return list<KnowledgeEntry> toutes les catégories, dans l'ordre
     * @throws NotFoundException `property_not_found`
     */
    public function forProperty(string $propertyId): array
    {
        $property = $this->property($propertyId);
        $texts = $this->texts->forProperty($property->id);
        $byCategory = [];
        foreach ($this->media->knowledgeOf($property->id) as $item) {
            $byCategory[$item->categoryId ?? ''][] = $item;
        }

        $entries = [];
        foreach ($this->categories->all() as $category) {
            $entries[] = new KnowledgeEntry(
                $category,
                $category->predefined?->guesty($property),
                $texts[$category->id] ?? new LocalizedText(),
                $byCategory[$category->id] ?? [],
            );
        }

        return $entries;
    }

    /**
     * @throws NotFoundException `property_not_found`, `category_not_found`
     */
    public function setText(string $propertyId, string $categoryId, LocalizedText $text): KnowledgeEntry
    {
        $property = $this->property($propertyId);
        $category = $this->category($categoryId);

        $this->transaction->run(function () use ($property, $category, $text): void {
            $this->texts->set($property->id, $category->id, $text);
            // Jamais le texte lui-même (il peut contenir un mot de passe) : la catégorie et les langues seulement.
            $this->audit->record(AuditAction::PropertyKnowledgeTextUpdated, 'property', $property->id, $property->name, [
                'category' => $category->id,
                'languages' => array_keys($text->values),
            ]);
        });

        return $this->entry($property, $category);
    }

    /**
     * Ajoute une photo ou une vidéo à une catégorie. `$localPath` est le fichier envoyé (le contrôleur le supprime ensuite).
     *
     * @throws NotFoundException `property_not_found`, `category_not_found`
     * @throws ValidationException `file` : `unsupported_media_type`, `too_large`, `too_many_media`, `invalid_file`, `video_too_long`
     */
    public function addMedia(string $propertyId, string $categoryId, string $localPath, int $bytes, ?string $label): PropertyMedia
    {
        $property = $this->property($propertyId);
        $category = $this->category($categoryId);

        if ($this->media->countInCategory($property->id, $category->id) >= MediaLimits::MAX_PER_CATEGORY) {
            throw new ValidationException(['file' => ['too_many_media']]);
        }
        $kind = $this->processor->kind($localPath) ?? throw new ValidationException(['file' => ['unsupported_media_type']]);
        if ($bytes > ($kind === MediaKind::Video ? MediaLimits::MAX_VIDEO_BYTES : MediaLimits::MAX_IMAGE_BYTES)) {
            throw new ValidationException(['file' => ['too_large']]);
        }

        $tenantId = $this->tenant->id();
        $stored = [];
        $temporary = null;
        try {
            if ($kind === MediaKind::Image) {
                $image = $this->processor->image($localPath);
                $path = $this->storage->put($tenantId, $image->webp, 'webp');
                $stored[] = $path;
                $item = new PropertyMedia(Uuid::uuid7()->toString(), $property->id, MediaCollection::Knowledge, $kind, 0, $label, $path, 'image/webp', strlen($image->webp), hash('sha256', $image->webp), $category->id);
            } else {
                $video = $this->processor->video($localPath);
                $temporary = $video->mp4Path;
                $path = $this->storage->putFile($tenantId, $video->mp4Path, 'mp4');
                $stored[] = $path;
                $poster = $this->storage->put($tenantId, $video->posterWebp, 'webp');
                $stored[] = $poster;
                $item = new PropertyMedia(
                    Uuid::uuid7()->toString(),
                    $property->id,
                    MediaCollection::Knowledge,
                    $kind,
                    0,
                    $label,
                    $path,
                    'video/mp4',
                    (int) filesize($video->mp4Path),
                    (string) hash_file('sha256', $video->mp4Path),
                    $category->id,
                    $video->durationSeconds,
                    $poster,
                );
            }

            return $this->transaction->run(function () use ($item, $property, $category): PropertyMedia {
                $added = $item->withPosition($this->media->countInCategory($property->id, $category->id) + 1);
                $this->media->add($added);
                $this->audit->record(AuditAction::PropertyMediaAdded, 'property', $property->id, $property->name, [
                    'category' => $category->id,
                    'kind' => $added->kind->value,
                    'bytes' => $added->sizeBytes,
                ]);

                return $added;
            });
        } catch (Throwable $e) {
            foreach ($stored as $path) {
                $this->storage->delete($path);
            }

            throw $e;
        } finally {
            if ($temporary !== null) {
                @unlink($temporary);
            }
        }
    }

    /** @throws NotFoundException `property_not_found`, `media_not_found` */
    public function setLabel(string $propertyId, string $mediaId, ?string $label): PropertyMedia
    {
        $property = $this->property($propertyId);
        $item = $this->media->findKnowledge($property->id, $mediaId) ?? throw new NotFoundException('media_not_found');
        $updated = $item->withLabel($label);
        $this->media->update($updated);

        return $updated;
    }

    /**
     * @param list<string> $orderedIds exactement les médias de la catégorie, dans le nouvel ordre
     * @throws NotFoundException `property_not_found`, `category_not_found`
     * @throws ValidationException `ids` : `invalid_value`
     */
    public function reorder(string $propertyId, string $categoryId, array $orderedIds): void
    {
        $property = $this->property($propertyId);
        $category = $this->category($categoryId);
        $existing = array_map(
            static fn(PropertyMedia $m): string => $m->id,
            array_values(array_filter($this->media->knowledgeOf($property->id), static fn(PropertyMedia $m): bool => $m->categoryId === $category->id)),
        );
        $given = $orderedIds;
        sort($existing);
        sort($given);
        if ($existing !== $given) {
            throw new ValidationException(['ids' => ['invalid_value']]);
        }

        $this->transaction->run(fn() => $this->media->reorder($property->id, $category->id, $orderedIds));
    }

    /** @throws NotFoundException `property_not_found`, `media_not_found` */
    public function removeMedia(string $propertyId, string $mediaId): void
    {
        $property = $this->property($propertyId);
        $item = $this->media->findKnowledge($property->id, $mediaId) ?? throw new NotFoundException('media_not_found');

        $this->transaction->run(function () use ($property, $item): void {
            if (!$this->media->remove($property->id, $item->id)) {
                throw new NotFoundException('media_not_found');
            }
            // Les médias restants reprennent les positions 1, 2, 3… (la prochaine position se calcule d'après leur nombre).
            $remaining = array_values(array_filter(
                $this->media->knowledgeOf($property->id),
                static fn(PropertyMedia $m): bool => $m->categoryId === $item->categoryId,
            ));
            $this->media->reorder($property->id, (string) $item->categoryId, array_map(static fn(PropertyMedia $m): string => $m->id, $remaining));
            $this->audit->record(AuditAction::PropertyMediaRemoved, 'property', $property->id, $property->name, [
                'category' => $item->categoryId,
                'kind' => $item->kind->value,
            ]);
        });

        $this->storage->delete($item->path);
        if ($item->posterPath !== null) {
            $this->storage->delete($item->posterPath);
        }
    }

    /**
     * Le fichier d'un média (ou son image d'aperçu pour une vidéo).
     *
     * @throws NotFoundException `property_not_found`, `media_not_found`
     */
    public function file(string $propertyId, string $mediaId, bool $poster): StoredMedia
    {
        $property = $this->property($propertyId);
        $item = $this->media->findKnowledge($property->id, $mediaId) ?? throw new NotFoundException('media_not_found');
        $path = $poster ? $item->posterPath : $item->path;
        $mime = $poster ? 'image/webp' : $item->mime;
        $size = $path === null ? null : $this->storage->size($path);
        if ($path === null || $size === null) {
            throw new NotFoundException('media_not_found');
        }

        return new StoredMedia($path, $mime, $size);
    }

    /**
     * Ouvre le flux d'un fichier déjà contrôlé par {@see self::file()}.
     *
     * @return resource
     */
    public function open(StoredMedia $file)
    {
        return $this->storage->open($file->path) ?? throw new NotFoundException('media_not_found');
    }

    private function entry(Property $property, KnowledgeCategory $category): KnowledgeEntry
    {
        foreach ($this->forProperty($property->id) as $entry) {
            if ($entry->category->id === $category->id) {
                return $entry;
            }
        }

        throw new NotFoundException('category_not_found');
    }

    private function property(string $id): Property
    {
        return $this->properties->find($id) ?? throw new NotFoundException('property_not_found');
    }

    private function category(string $id): KnowledgeCategory
    {
        return $this->categoryRepository->find($id) ?? throw new NotFoundException('category_not_found');
    }
}
