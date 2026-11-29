<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Knowledge\KnowledgeCategory;
use Casamiza\Domain\Knowledge\KnowledgeCategoryService;
use Casamiza\Domain\Knowledge\PredefinedCategory;
use Casamiza\Domain\Knowledge\PropertyKnowledgeRepositoryInterface;
use Casamiza\Domain\Knowledge\StoredMedia;
use Casamiza\Domain\Property\MediaKind;
use Casamiza\Domain\Property\MediaStorageInterface;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyMedia;
use Casamiza\Domain\Property\PropertyMediaRepositoryInterface;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Reservation\Platform;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Infrastructure\Security\JwtService;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\TenantContext;
use Psr\Clock\ClockInterface;

/**
 * Base de connaissance du logement du voyageur connecté (la réservation vient du jeton, le tenant est déjà posé).
 *
 * - Les catégories **inactives** et les catégories **vides** ne sortent pas, dans l'ordre choisi par la conciergerie.
 * - **Le Wi-Fi suit la fenêtre d'accès** ({@see GuestAccessWindow}) : avant l'ouverture la catégorie est annoncée *verrouillée*
 *   (sans texte, sans média : le texte interne peut contenir le mot de passe), après le départ elle disparaît.
 * - Un média n'est servi que s'il appartient au logement de la réservation et à une catégorie visible.
 */
final readonly class GuestKnowledgeService
{
    public function __construct(
        private ReservationRepositoryInterface $reservations,
        private PropertyRepositoryInterface $properties,
        private KnowledgeCategoryService $categories,
        private PropertyKnowledgeRepositoryInterface $texts,
        private PropertyMediaRepositoryInterface $media,
        private MediaStorageInterface $storage,
        private JwtService $jwt,
        private TenantContext $tenant,
        private ClockInterface $clock,
    ) {}

    /**
     * @return list<GuestKnowledgeCategory>
     * @throws NotFoundException `guest_link_invalid`
     */
    public function forReservation(string $reservationId, string $locale): array
    {
        [$reservation, $property] = $this->stay($reservationId);
        $window = GuestAccessWindow::at($this->clock->now(), $reservation->checkIn, $reservation->checkOut);
        $texts = $this->texts->forProperty($property->id);
        $byCategory = [];
        foreach ($this->media->knowledgeOf($property->id) as $item) {
            $byCategory[$item->categoryId ?? ''][] = $item;
        }

        $result = [];
        foreach ($this->categories->all() as $category) {
            if (!$category->active) {
                continue;
            }
            $guesty = $category->predefined?->guesty($property);
            $internal = isset($texts[$category->id]) ? $texts[$category->id]->in($locale) : '';
            $media = $byCategory[$category->id] ?? [];
            if ($guesty === null && $internal === '' && $media === []) {
                continue;
            }

            if ($category->predefined === PredefinedCategory::Wifi && $window !== GuestAccessWindow::Open) {
                // Avant l'arrivée : annoncé sans rien dire ; une fois le séjour fini, plus rien.
                if ($window === GuestAccessWindow::Locked) {
                    $result[] = new GuestKnowledgeCategory($category->id, 'wifi', null, $category->icon, null, '', [], $reservation->checkIn->modify('-' . GuestGuideService::LEAD_HOURS . ' hours'));
                }

                continue;
            }

            $result[] = new GuestKnowledgeCategory(
                $category->id,
                $category->predefined?->value,
                $category->predefined === null ? $category->name->in($locale) : null,
                $category->icon,
                $guesty,
                $internal,
                $media,
            );
        }

        return $result;
    }

    /**
     * Le fichier d'un média (ou l'aperçu d'une vidéo).
     *
     * @throws NotFoundException `guest_link_invalid`, `media_not_found` (inconnu, d'un autre logement, catégorie masquée ou verrouillée : même réponse)
     */
    public function file(string $reservationId, string $mediaId, bool $poster): StoredMedia
    {
        $item = $this->visibleMedia($reservationId, $mediaId);
        $path = $poster ? $item->posterPath : $item->path;
        $size = $path === null ? null : $this->storage->size($path);
        if ($path === null || $size === null) {
            throw new NotFoundException('media_not_found');
        }

        return new StoredMedia($path, $poster ? 'image/webp' : $item->mime, $size);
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

    /**
     * Lien de lecture d'une vidéo (jeton signé de courte durée : un `<video>` n'envoie pas d'en-tête `Authorization`).
     *
     * @return array{token: string, expiresIn: int}
     * @throws NotFoundException `guest_link_invalid`, `media_not_found`
     */
    public function videoLink(string $reservationId, string $mediaId): array
    {
        $item = $this->visibleMedia($reservationId, $mediaId);
        if ($item->kind !== MediaKind::Video) {
            throw new NotFoundException('media_not_found');
        }
        $issued = $this->jwt->issueGuestMedia($this->tenant->id(), $reservationId, $item->id);

        return ['token' => $issued->token, 'expiresIn' => $issued->expiresIn];
    }

    /** @throws NotFoundException */
    private function visibleMedia(string $reservationId, string $mediaId): PropertyMedia
    {
        [$reservation, $property] = $this->stay($reservationId);
        $item = $this->media->findKnowledge($property->id, $mediaId) ?? throw new NotFoundException('media_not_found');

        foreach ($this->categories->all() as $category) {
            if ($category->id === $item->categoryId) {
                if (!$this->isVisible($category, $reservation)) {
                    throw new NotFoundException('media_not_found');
                }

                return $item;
            }
        }

        throw new NotFoundException('media_not_found');
    }

    private function isVisible(KnowledgeCategory $category, Reservation $reservation): bool
    {
        if (!$category->active) {
            return false;
        }

        return $category->predefined !== PredefinedCategory::Wifi
            || GuestAccessWindow::at($this->clock->now(), $reservation->checkIn, $reservation->checkOut) === GuestAccessWindow::Open;
    }

    /**
     * @return array{Reservation, Property}
     * @throws NotFoundException `guest_link_invalid`
     */
    private function stay(string $reservationId): array
    {
        $reservation = $this->reservations->find($reservationId);
        if ($reservation === null || $reservation->isArchived() || $reservation->platform === Platform::Owner) {
            throw new NotFoundException('guest_link_invalid');
        }
        $property = $this->properties->find($reservation->propertyId) ?? throw new NotFoundException('guest_link_invalid');

        return [$reservation, $property];
    }
}
