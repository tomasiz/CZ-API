<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

use Casamiza\Domain\Property\PropertyMedia;
use Casamiza\Domain\Service\LocalizedText;

/** Une catégorie telle qu'un logement la remplit : le texte de Guesty (lecture seule), le texte interne et les médias. */
final readonly class KnowledgeEntry
{
    /** @param list<PropertyMedia> $media dans l'ordre des positions */
    public function __construct(
        public KnowledgeCategory $category,
        public ?GuestyKnowledge $guesty,
        public LocalizedText $internal,
        public array $media,
    ) {}
}
