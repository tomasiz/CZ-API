<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/**
 * Service du catalogue des ventes additionnelles. Les prix sont **TTC** (payés par le voyageur à la conciergerie, hors facture
 * propriétaire) et `vatRate` la TVA qu'ils contiennent. `propertyIds` nul = tous les logements.
 *
 * Tarification : `pricing` = `per-unit` (une ligne de prix par défaut, éventuellement surchargée par logement et par palier de
 * nuits, quantité libre jusqu'à `maxQuantity`) ou `options` (une option choisie, quantité 1, chacune avec ses lignes de prix).
 */
final readonly class Service
{
    /**
     * @param ?list<string> $propertyIds
     * @param list<ServiceOption> $options dans l'ordre d'affichage
     * @param list<ServicePrice> $prices
     * @param list<ServiceStockLine> $stock matériel consommé par le service ou ses options (aucune ligne = illimité)
     */
    public function __construct(
        public string $id,
        public LocalizedText $name,
        public LocalizedText $description,
        /** Clé d'icône (`gift`, `baby`…) : l'application qui l'affiche choisit son dessin, une clé inconnue y reçoit une icône par défaut. */
        public string $icon,
        public float $vatRate,
        /** Oui : paiement autorisé puis capturé à l'acceptation ; non : payé tout de suite, accepté d'office. */
        public bool $needsValidation,
        public ServiceMoment $moment,
        /** Préavis, en heures avant le moment du service : passé ce délai, la commande devient une demande (0 = jusqu'au moment lui-même). */
        public int $noticeHours,
        public bool $active,
        public int $position,
        public ?array $propertyIds,
        public ServicePricing $pricing = ServicePricing::PerUnit,
        /** Service à créneaux (early check-in / late check-out) : toujours une demande. */
        public ?SlotKind $slotKind = null,
        /** Quantité maximale commandable d'un service au prix unitaire ; nul = pas de plafond saisi. */
        public ?int $maxQuantity = null,
        public array $options = [],
        public array $prices = [],
        /** Quantité plafonnée par le nombre de lits du logement (rafraîchissement : un par lit) ; se combine avec `maxQuantity`. */
        public bool $limitToBeds = false,
        /** Montant fixe pris automatiquement dans le logement quand la ligne de prix n'en a pas ; nul = saisi logement par logement. */
        public ?FixedPriceSource $fixedFrom = null,
        public array $stock = [],
    ) {}

    /** Ligne de prix par défaut d'un service au prix unitaire (sans option, sans logement, dès la première nuit). */
    public function basePrice(): ?ServicePrice
    {
        foreach ($this->prices as $price) {
            if ($price->optionId === null && $price->propertyId === null && $price->minNights === 1) {
                return $price;
            }
        }

        return null;
    }

    /** Le service s'applique-t-il à ce logement ? */
    public function appliesTo(string $propertyId): bool
    {
        return $this->propertyIds === null || in_array($propertyId, $this->propertyIds, true);
    }

    public function option(string $id): ?ServiceOption
    {
        foreach ($this->options as $option) {
            if ($option->id === $id) {
                return $option;
            }
        }

        return null;
    }

    public function patched(ServicePatch $patch): self
    {
        return new self(
            $this->id,
            $patch->name ?? $this->name,
            $patch->description ?? $this->description,
            $patch->icon ?? $this->icon,
            $patch->vatRate ?? $this->vatRate,
            $patch->needsValidation ?? $this->needsValidation,
            $patch->moment ?? $this->moment,
            $patch->noticeHours ?? $this->noticeHours,
            $patch->active ?? $this->active,
            $patch->position ?? $this->position,
            $patch->setPropertyIds ? $patch->propertyIds : $this->propertyIds,
            $patch->pricing ?? $this->pricing,
            $patch->setSlotKind ? $patch->slotKind : $this->slotKind,
            $patch->setMaxQuantity ? $patch->maxQuantity : $this->maxQuantity,
            $patch->options ?? $this->options,
            $patch->prices ?? $this->prices,
            $patch->limitToBeds ?? $this->limitToBeds,
            $patch->setFixedFrom ? $patch->fixedFrom : $this->fixedFrom,
            $patch->stock ?? $this->stock,
        );
    }
}
