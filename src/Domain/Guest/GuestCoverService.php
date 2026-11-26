<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Property\CoverFetcherInterface;
use Casamiza\Domain\Property\CoverStorageInterface;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Reservation\Platform;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\TenantContext;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Photo de couverture du logement du voyageur connecté. La copie réduite est faite **à la première demande** (et non pendant
 * la synchro Guesty, qui resterait lente à la première exécution) puis servie depuis nos serveurs : le voyageur ne contacte
 * jamais Guesty. Le tenant est déjà posé dans `TenantContext` par `GuestAuthMiddleware`.
 */
final readonly class GuestCoverService
{
    public function __construct(
        private ReservationRepositoryInterface $reservations,
        private PropertyRepositoryInterface $properties,
        private CoverStorageInterface $storage,
        private CoverFetcherInterface $fetcher,
        private TenantContext $tenant,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return string image WebP
     * @throws NotFoundException `guest_link_invalid` (séjour disparu), `photo_not_found` (pas de photo, ou illisible)
     */
    public function cover(string $reservationId): string
    {
        $reservation = $this->reservations->find($reservationId);
        if ($reservation === null || $reservation->isArchived() || $reservation->platform === Platform::Owner) {
            throw new NotFoundException('guest_link_invalid');
        }
        $property = $this->properties->find($reservation->propertyId);
        if ($property === null || $property->coverSourceUrl === null) {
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
}
