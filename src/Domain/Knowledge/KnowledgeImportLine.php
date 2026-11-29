<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

/** Résultat de l'import pour un (logement, catégorie). */
final readonly class KnowledgeImportLine
{
    public const CREATED = 'created';
    /** La catégorie du logement contient déjà des médias : rien n'est touché (rejouable, jamais d'écrasement). */
    public const UNCHANGED = 'unchanged';
    public const UNKNOWN_PROPERTY = 'unknown_property';
    public const UNKNOWN_CATEGORY = 'unknown_category';
    public const INVALID = 'invalid';

    /** @param list<string> $problems codes `snake_case`, seulement pour `invalid` */
    public function __construct(
        public string $guestyId,
        public ?string $propertyName,
        public string $category,
        public string $status,
        public int $files,
        public array $problems = [],
    ) {}
}
