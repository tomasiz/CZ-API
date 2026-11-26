<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Reservation\Platform;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Shared\Exception\NotFoundException;
use Psr\Clock\ClockInterface;

/**
 * Livret d'accueil du logement du voyageur connecté. Le tenant est déjà posé par `GuestAuthMiddleware`.
 *
 * **Fenêtre d'accès** : le Wi-Fi, les codes et les consignes d'arrivée ne sortent que de {@see self::LEAD_HOURS} heures avant
 * l'arrivée jusqu'au départ. Un lien ouvert des semaines avant le séjour, ou transmis après, ne révèle rien : ces codes
 * ouvrent un vrai logement. La règle est calculée ici, jamais dans l'application.
 */
final readonly class GuestGuideService
{
    public const LEAD_HOURS = 24;

    public function __construct(
        private ReservationRepositoryInterface $reservations,
        private PropertyRepositoryInterface $properties,
        private ClockInterface $clock,
    ) {}

    /** @throws NotFoundException `guest_link_invalid` */
    public function guide(string $reservationId): GuestGuide
    {
        $reservation = $this->reservations->find($reservationId);
        if ($reservation === null || $reservation->isArchived() || $reservation->platform === Platform::Owner) {
            throw new NotFoundException('guest_link_invalid');
        }
        $property = $this->properties->find($reservation->propertyId) ?? throw new NotFoundException('guest_link_invalid');

        $now = $this->clock->now();
        $from = $reservation->checkIn->modify('-' . self::LEAD_HOURS . ' hours');
        $window = match (true) {
            $now >= $reservation->checkOut => GuestAccessWindow::Ended,
            $now >= $from => GuestAccessWindow::Open,
            default => GuestAccessWindow::Locked,
        };

        return new GuestGuide(
            $property->address,
            $property->guide,
            $window,
            $window === GuestAccessWindow::Open ? $property->access : null,
            $from,
            hasWifi: $property->access->wifiPassword !== null || $property->guide->wifiName !== null,
            hasCodes: $property->access->doorCode !== null || $property->access->lockCode !== null,
            hasArrivalNotes: $property->guide->checkInNotes !== null,
        );
    }
}
