<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

/**
 * Secrets d'accès d'un logement, copiés de Guesty : mot de passe Wi-Fi, code de la boîte à clés, code de serrure. **Chiffrés au
 * repos** (colonne `access_encrypted`), jamais journalisés. Réservés aux administrateurs côté administration ; côté voyageur,
 * seulement pendant le séjour (la veille de l'arrivée jusqu'au départ, voir `GuestGuideService`).
 */
final readonly class PropertyAccess
{
    public function __construct(
        public ?string $wifiPassword = null,
        public ?string $doorCode = null,
        public ?string $lockCode = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->wifiPassword === null && $this->doorCode === null && $this->lockCode === null;
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public static function fromArray(mixed $data): self
    {
        if (!is_array($data)) {
            return new self();
        }
        $text = static fn(mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        return new self($text($data['wifiPassword'] ?? null), $text($data['doorCode'] ?? null), $text($data['lockCode'] ?? null));
    }
}
