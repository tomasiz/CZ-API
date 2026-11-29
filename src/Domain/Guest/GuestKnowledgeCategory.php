<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Knowledge\GuestyKnowledge;
use Casamiza\Domain\Property\PropertyMedia;
use DateTimeImmutable;

/**
 * Une catégorie de la base de connaissance telle que le voyageur la voit. Verrouillée (Wi-Fi avant l'ouverture de l'accès) :
 * ni texte, ni média, seulement l'heure d'ouverture.
 */
final readonly class GuestKnowledgeCategory
{
    /**
     * @param ?string $name nom dans la langue demandée ; nul pour une catégorie prédéfinie (l'application la traduit d'après `code`)
     * @param list<PropertyMedia> $media
     */
    public function __construct(
        public string $id,
        public ?string $code,
        public ?string $name,
        public string $icon,
        public ?GuestyKnowledge $guesty,
        public string $internal,
        public array $media,
        public ?DateTimeImmutable $lockedUntil = null,
    ) {}

    public function isLocked(): bool
    {
        return $this->lockedUntil !== null;
    }
}
