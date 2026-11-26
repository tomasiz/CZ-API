<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Property\PropertyCoverService;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Reservation\Platform;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Shared\Exception\NotFoundException;

/**
 * Photo de couverture du logement du voyageur connecté (la réservation vient du jeton). Le tenant est déjà posé dans
 * `TenantContext` par `GuestAuthMiddleware` ; la copie et le cache sont ceux de {@see PropertyCoverService}.
 */
final readonly class GuestCoverService
{
    public function __construct(
        private ReservationRepositoryInterface $reservations,
        private PropertyRepositoryInterface $properties,
        private PropertyCoverService $covers,
    ) {}

    /**
     * @return string image WebP
     * @throws NotFoundException `guest_link_invalid` (séjour disparu), `photo_not_found`
     */
    public function cover(string $reservationId): string
    {
        $reservation = $this->reservations->find($reservationId);
        if ($reservation === null || $reservation->isArchived() || $reservation->platform === Platform::Owner) {
            throw new NotFoundException('guest_link_invalid');
        }
        $property = $this->properties->find($reservation->propertyId) ?? throw new NotFoundException('photo_not_found');

        return $this->covers->cover($property);
    }
}
