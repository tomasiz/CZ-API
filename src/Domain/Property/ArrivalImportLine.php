<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

/** Résultat de l'import des étapes d'arrivée pour un dossier (un logement). */
final readonly class ArrivalImportLine
{
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const UNCHANGED = 'unchanged';
    public const UNKNOWN_PROPERTY = 'unknown_property';
    public const INVALID = 'invalid';

    /** @param list<string> $problems codes `snake_case`, seulement pour `invalid` */
    public function __construct(
        public string $folder,
        public ?string $propertyName,
        public string $status,
        public int $steps,
        public array $problems = [],
    ) {}
}
