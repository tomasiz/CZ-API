<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/**
 * Modification partielle d'un service : un champ nul reste inchangé. Les logements concernés peuvent eux-mêmes être
 * « tous » (nul) : `setPropertyIds` dit si le champ est fourni.
 */
final readonly class ServicePatch
{
    /** @param ?list<string> $propertyIds */
    public function __construct(
        public ?LocalizedText $name = null,
        public ?LocalizedText $description = null,
        public ?string $icon = null,
        public ?float $price = null,
        public ?float $vatRate = null,
        public ?bool $needsValidation = null,
        public ?ServiceMoment $moment = null,
        public ?int $deadlineHours = null,
        public ?bool $active = null,
        public ?int $position = null,
        public bool $setPropertyIds = false,
        public ?array $propertyIds = null,
    ) {}
}
