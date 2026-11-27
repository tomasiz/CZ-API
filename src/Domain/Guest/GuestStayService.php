<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Reservation\Platform;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Shared\Exception\NotFoundException;
use Psr\Clock\ClockInterface;

/** Séjour du voyageur connecté. Le tenant (du jeton d'accès) est déjà posé dans `TenantContext` par `GuestAuthMiddleware`. */
final readonly class GuestStayService
{
    public function __construct(
        private ReservationRepositoryInterface $reservations,
        private PropertyRepositoryInterface $properties,
        private ClockInterface $clock,
    ) {}

    /** @throws NotFoundException `guest_link_invalid` (réservation disparue de Guesty depuis l'ouverture du lien) */
    public function stay(string $reservationId): GuestStay
    {
        $reservation = $this->reservations->find($reservationId);
        if ($reservation === null || $reservation->isArchived() || $reservation->platform === Platform::Owner) {
            throw new NotFoundException('guest_link_invalid');
        }
        $property = $this->properties->find($reservation->propertyId);

        return new GuestStay(
            $this->firstName($reservation->guest),
            $property?->guestName() ?? '',
            $reservation->checkIn,
            $reservation->checkOut,
            $reservation->nights,
            $reservation->guests,
            $property?->coverSourceUrl !== null,
            GuestStayPhase::at($this->clock->now(), $reservation->checkIn, $reservation->checkOut),
        );
    }

    /** Premier mot du nom saisi chez Guesty ; remis en capitales de nom propre s'il est écrit tout en majuscules ou tout en minuscules. */
    private function firstName(string $guest): string
    {
        $word = explode(' ', trim($guest))[0];
        if ($word === mb_strtoupper($word) || $word === mb_strtolower($word)) {
            return mb_convert_case($word, MB_CASE_TITLE);
        }

        return $word;
    }
}
