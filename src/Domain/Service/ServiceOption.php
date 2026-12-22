<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/**
 * Un choix d'un service à options, avec son prix (voir `ServicePrice`) : créneau d'un early / late, formule d'un pack.
 * `label` est vide pour un créneau (l'heure en tient lieu). `includes` : options du même service dont celle-ci est la
 * somme (« complet » du pack bébé) ; elle n'a alors pas de matériel propre.
 */
final readonly class ServiceOption
{
    /** @param list<string> $includes identifiants d'options du même service */
    public function __construct(
        public string $id,
        public LocalizedText $label,
        public LocalizedText $description,
        /** `HH:MM`, pour un service à créneaux seulement. */
        public ?string $time,
        /** Créneau valable seulement sans rotation du côté concerné (early : aucun départ le jour d'arrivée ; late : aucune arrivée le jour du départ). */
        public bool $requiresNoTurnover,
        public array $includes = [],
    ) {}

    /** @param list<string> $includes */
    public function withId(string $id, array $includes): self
    {
        return new self($id, $this->label, $this->description, $this->time, $this->requiresNoTurnover, $includes);
    }
}
