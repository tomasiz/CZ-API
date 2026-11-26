<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\TenantContext;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Photo de couverture d'un logement. La copie réduite est faite **à la première demande** (et non pendant la synchro Guesty,
 * qui resterait lente à la première exécution) puis servie depuis nos serveurs : ni le voyageur ni l'administrateur ne
 * contactent Guesty. Une nouvelle adresse de photo chez Guesty périme la copie ({@see Property::hasFreshCover()}) : elle est
 * refaite et l'ancien fichier supprimé. Le tenant est celui de `TenantContext`.
 */
final readonly class PropertyCoverService
{
    public function __construct(
        private PropertyRepositoryInterface $properties,
        private CoverStorageInterface $storage,
        private CoverFetcherInterface $fetcher,
        private TenantContext $tenant,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return string image WebP
     * @throws NotFoundException `photo_not_found` (pas de photo, ou illisible)
     */
    public function cover(Property $property): string
    {
        if ($property->coverSourceUrl === null) {
            throw new NotFoundException('photo_not_found');
        }

        if ($property->hasFreshCover() && $property->coverPath !== null) {
            $stored = $this->storage->read($property->coverPath);
            if ($stored !== null) {
                return $stored;
            }
            // Fichier perdu : on le refait ci-dessous.
        }

        $image = $this->fetcher->fetch($property->coverSourceUrl);
        if ($image === null) {
            $this->logger->warning('Property cover could not be fetched.', ['property' => $property->id]);
            throw new NotFoundException('photo_not_found');
        }

        try {
            $path = $this->storage->put($this->tenant->id(), $image);
            $this->properties->update($property->withCopiedCover($path));
            if ($property->coverPath !== null) {
                $this->storage->delete($property->coverPath);
            }
        } catch (Throwable $e) {
            // L'image est servie quand même : seul son enregistrement a échoué, la prochaine demande réessaiera.
            $this->logger->error('Property cover could not be stored.', ['property' => $property->id, 'error' => $e::class]);
        }

        return $image;
    }

    /** @throws NotFoundException `property_not_found`, `photo_not_found` */
    public function coverOf(string $propertyId): string
    {
        return $this->cover($this->properties->find($propertyId) ?? throw new NotFoundException('property_not_found'));
    }
}
