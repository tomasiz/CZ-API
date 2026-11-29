<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

/**
 * Ce que Guesty dit d'une catégorie pour un logement, lu à la volée (jamais copié, jamais modifiable ici). `text` pour une
 * rubrique de texte ; `wifiName` et `wifiPassword` pour le Wi-Fi seulement.
 */
final readonly class GuestyKnowledge
{
    public function __construct(
        public ?string $text = null,
        public ?string $wifiName = null,
        public ?string $wifiPassword = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->text === null && $this->wifiName === null && $this->wifiPassword === null;
    }
}
