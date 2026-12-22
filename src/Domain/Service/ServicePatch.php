<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/**
 * Modification partielle d'un service : un champ nul reste inchangé. Les logements concernés, le sens des créneaux et le plafond
 * de quantité peuvent eux-mêmes être nuls : les drapeaux `set…` disent si le champ est fourni. Les options et les prix, quand
 * ils sont fournis, **remplacent** les anciens en entier (identifiants d'options : voir `ServiceService`).
 */
final readonly class ServicePatch
{
    /**
     * @param ?list<string> $propertyIds
     * @param ?list<ServiceOption> $options
     * @param ?list<ServicePrice> $prices
     */
    public function __construct(
        public ?LocalizedText $name = null,
        public ?LocalizedText $description = null,
        public ?string $icon = null,
        public ?float $vatRate = null,
        public ?bool $needsValidation = null,
        public ?ServiceMoment $moment = null,
        public ?int $noticeHours = null,
        public ?bool $active = null,
        public ?int $position = null,
        public bool $setPropertyIds = false,
        public ?array $propertyIds = null,
        public ?ServicePricing $pricing = null,
        public bool $setSlotKind = false,
        public ?SlotKind $slotKind = null,
        public bool $setMaxQuantity = false,
        public ?int $maxQuantity = null,
        public ?array $options = null,
        public ?array $prices = null,
        public ?bool $limitToBeds = null,
        public bool $setFixedFrom = false,
        public ?FixedPriceSource $fixedFrom = null,
        /** @var ?list<ServiceStockLine> remplace en entier le matériel lié quand il est fourni */
        public ?array $stock = null,
    ) {}
}
