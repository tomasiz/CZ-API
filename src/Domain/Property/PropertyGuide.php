<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

/**
 * Informations **non secrètes** d'un logement, copiées de Guesty à chaque synchro (jamais saisies dans Casamiza) : ce que
 * le livret d'accueil montre au voyageur et ce que la fiche d'administration affiche. Textes libres de Guesty, souvent
 * vides : chaque champ est facultatif. Le Wi-Fi (mot de passe) et les codes sont dans {@see PropertyAccess}.
 */
final readonly class PropertyGuide
{
    /**
     * @param list<string> $amenities équipements (libellés anglais de Guesty)
     * @param list<string> $tags étiquettes de la conciergerie
     */
    public function __construct(
        public ?string $propertyType = null,
        public ?int $bedrooms = null,
        public ?int $bathrooms = null,
        public ?int $beds = null,
        public ?int $accommodates = null,
        /** Surface en m² (Guesty la stocke en pieds carrés). */
        public ?float $areaSquareMeters = null,
        public ?string $timezone = null,
        public ?float $latitude = null,
        public ?float $longitude = null,
        /** `HH:MM`. */
        public ?string $checkInTime = null,
        public ?string $checkOutTime = null,
        /** Mode d'arrivée de Guesty (`LOCK_BOX`, `KEYPAD`, `SELF_CHECKIN`…). */
        public ?string $checkInMethod = null,
        public ?string $checkInNotes = null,
        public ?string $checkOutInstructions = null,
        public ?string $parkingInstructions = null,
        public ?string $trashInstructions = null,
        public ?string $luggageStorage = null,
        public ?string $hostName = null,
        public ?string $contactPhone = null,
        /** Nom du réseau Wi-Fi (le mot de passe est un secret : {@see PropertyAccess}). */
        public ?string $wifiName = null,
        public ?string $licenseNumber = null,
        public array $amenities = [],
        public array $tags = [],
        /** Modèle de capsules de la machine à café (champ personnalisé Guesty `machine_cafe`, ex. « Nespresso »). */
        public ?string $coffeeMachine = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** Relit le JSON d'une colonne ; une valeur inattendue est ignorée (le livret ne doit jamais empêcher de lire un logement). */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data)) {
            return new self();
        }

        return new self(
            propertyType: self::text($data['propertyType'] ?? null),
            bedrooms: self::int($data['bedrooms'] ?? null),
            bathrooms: self::int($data['bathrooms'] ?? null),
            beds: self::int($data['beds'] ?? null),
            accommodates: self::int($data['accommodates'] ?? null),
            areaSquareMeters: is_int($data['areaSquareMeters'] ?? null) || is_float($data['areaSquareMeters'] ?? null) ? (float) $data['areaSquareMeters'] : null,
            timezone: self::text($data['timezone'] ?? null),
            latitude: is_int($data['latitude'] ?? null) || is_float($data['latitude'] ?? null) ? (float) $data['latitude'] : null,
            longitude: is_int($data['longitude'] ?? null) || is_float($data['longitude'] ?? null) ? (float) $data['longitude'] : null,
            checkInTime: self::text($data['checkInTime'] ?? null),
            checkOutTime: self::text($data['checkOutTime'] ?? null),
            checkInMethod: self::text($data['checkInMethod'] ?? null),
            checkInNotes: self::text($data['checkInNotes'] ?? null),
            checkOutInstructions: self::text($data['checkOutInstructions'] ?? null),
            parkingInstructions: self::text($data['parkingInstructions'] ?? null),
            trashInstructions: self::text($data['trashInstructions'] ?? null),
            luggageStorage: self::text($data['luggageStorage'] ?? null),
            hostName: self::text($data['hostName'] ?? null),
            contactPhone: self::text($data['contactPhone'] ?? null),
            wifiName: self::text($data['wifiName'] ?? null),
            licenseNumber: self::text($data['licenseNumber'] ?? null),
            amenities: self::texts($data['amenities'] ?? null),
            tags: self::texts($data['tags'] ?? null),
            coffeeMachine: self::text($data['coffeeMachine'] ?? null),
        );
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function int(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    /** @return list<string> */
    private static function texts(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(self::text(...), $value), static fn(?string $text): bool => $text !== null));
    }
}
