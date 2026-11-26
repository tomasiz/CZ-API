<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/**
 * Service du catalogue des ventes additionnelles. Le prix est **TTC** (payé par le voyageur à la conciergerie, hors facture
 * propriétaire) et `vatRate` la TVA qu'il contient. `propertyIds` nul = tous les logements.
 */
final readonly class Service
{
    /** @param ?list<string> $propertyIds */
    public function __construct(
        public string $id,
        public LocalizedText $name,
        public LocalizedText $description,
        /** Clé d'icône (`gift`, `baby`…) : l'application qui l'affiche choisit son dessin, une clé inconnue y reçoit une icône par défaut. */
        public string $icon,
        public float $price,
        public float $vatRate,
        /** Oui : paiement autorisé puis capturé à l'acceptation ; non : payé tout de suite, accepté d'office. */
        public bool $needsValidation,
        public ServiceMoment $moment,
        /** Délai limite de commande, en heures avant le moment du service (0 = jusqu'au moment lui-même). */
        public int $deadlineHours,
        public bool $active,
        public int $position,
        public ?array $propertyIds,
    ) {}

    /** Le service s'applique-t-il à ce logement ? */
    public function appliesTo(string $propertyId): bool
    {
        return $this->propertyIds === null || in_array($propertyId, $this->propertyIds, true);
    }

    public function patched(ServicePatch $patch): self
    {
        return new self(
            $this->id,
            $patch->name ?? $this->name,
            $patch->description ?? $this->description,
            $patch->icon ?? $this->icon,
            $patch->price ?? $this->price,
            $patch->vatRate ?? $this->vatRate,
            $patch->needsValidation ?? $this->needsValidation,
            $patch->moment ?? $this->moment,
            $patch->deadlineHours ?? $this->deadlineHours,
            $patch->active ?? $this->active,
            $patch->position ?? $this->position,
            $patch->setPropertyIds ? $patch->propertyIds : $this->propertyIds,
        );
    }
}
