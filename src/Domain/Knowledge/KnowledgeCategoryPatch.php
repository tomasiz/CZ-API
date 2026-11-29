<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

use Casamiza\Domain\Service\LocalizedText;

/** Champs envoyés pour créer ou modifier une catégorie ; ceux qui sont nuls restent inchangés. */
final readonly class KnowledgeCategoryPatch
{
    public function __construct(
        public ?LocalizedText $name = null,
        public ?string $icon = null,
        public ?int $position = null,
        public ?bool $active = null,
    ) {}
}
