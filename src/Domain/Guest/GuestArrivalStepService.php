<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Property\MediaCollection;
use Casamiza\Domain\Property\MediaKind;
use Casamiza\Domain\Property\MediaStorageInterface;
use Casamiza\Domain\Property\PropertyMediaRepositoryInterface;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Reservation\Platform;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Shared\Exception\NotFoundException;
use Psr\Clock\ClockInterface;

/**
 * Photos du chemin d'arrivée du logement du voyageur connecté (la réservation vient du jeton, le tenant est déjà posé).
 *
 * Elles montrent la porte et la boîte à clés : elles suivent la **même fenêtre que les codes** ({@see GuestAccessWindow}).
 * Hors fenêtre, ou pour une étape qui n'existe pas, la réponse est la même (`photo_not_found`).
 */
final readonly class GuestArrivalStepService
{
    public function __construct(
        private ReservationRepositoryInterface $reservations,
        private PropertyRepositoryInterface $properties,
        private PropertyMediaRepositoryInterface $media,
        private MediaStorageInterface $storage,
        private ClockInterface $clock,
    ) {}

    /**
     * @param int $position de 1 à M
     * @return string image WebP
     * @throws NotFoundException `guest_link_invalid` (séjour disparu), `photo_not_found`
     */
    public function step(string $reservationId, int $position): string
    {
        $reservation = $this->reservations->find($reservationId);
        if ($reservation === null || $reservation->isArchived() || $reservation->platform === Platform::Owner) {
            throw new NotFoundException('guest_link_invalid');
        }
        if (GuestAccessWindow::at($this->clock->now(), $reservation->checkIn, $reservation->checkOut) !== GuestAccessWindow::Open) {
            throw new NotFoundException('photo_not_found');
        }
        $property = $this->properties->find($reservation->propertyId) ?? throw new NotFoundException('photo_not_found');

        $step = $position >= 1 ? $this->media->find($property->id, MediaCollection::ArrivalStep, $position) : null;
        if ($step === null || $step->kind !== MediaKind::Image) {
            throw new NotFoundException('photo_not_found');
        }

        return $this->storage->read($step->path) ?? throw new NotFoundException('photo_not_found');
    }
}
