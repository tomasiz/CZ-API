<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Service\ServiceMode;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Service\ServicePricing;
use Casamiza\Domain\Service\SlotKind;
use DateTimeImmutable;

/**
 * Un service du catalogue tel que le voit un voyageur : textes dans sa langue, prix TTC calculés pour son séjour, mode de commande
 * et disponibilité. Aucun identifiant de logement, aucune TVA, aucune donnée de gestion, jamais un stock restant.
 */
final readonly class GuestServiceOffer
{
    /** @param list<GuestOptionOffer> $options */
    public function __construct(
        public string $id,
        public string $name,
        public string $description,
        public string $icon,
        public ServiceMoment $moment,
        public ServicePricing $pricing,
        public ?SlotKind $slotKind,
        /** `instant` : payé et accepté tout de suite ; `request` : demande à valider (créneaux, validation requise, préavis dépassé). */
        public ServiceMode $mode,
        /** Dernier moment où la commande reste immédiate ; nul pour un service toujours en demande. Passé ce moment : `request`. */
        public ?DateTimeImmutable $instantUntil,
        /** Au moins une option proposable (ou prix connu, pour un service au prix unitaire). */
        public bool $available,
        /** Service au prix unitaire : total = `fixedPrice` + `unitPrice` × quantité ; nuls pour un service à options. */
        public ?float $fixedPrice,
        public ?float $unitPrice,
        /** Service au prix unitaire : quantité maximale commandable pour ce séjour ; nul = sans plafond. */
        public ?int $maxQuantity,
        public array $options,
    ) {}
}
