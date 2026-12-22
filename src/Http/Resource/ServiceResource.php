<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceOption;
use Casamiza\Domain\Service\ServicePrice;
use Casamiza\Domain\Service\ServiceStockLine;

/** Service du catalogue vu par l'administration : textes dans toutes les langues renseignées, options et lignes de prix. */
final class ServiceResource
{
    /**
     * @param list<string> $needsFixedPrice logements actifs du service dont le montant fixe reste à renseigner
     * @return array<string, mixed>
     */
    public static function toArray(Service $s, array $needsFixedPrice = []): array
    {
        return [
            'id' => $s->id,
            // Objets JSON même vides (`{}` et non `[]`) : une carte langue → texte.
            'name' => (object) $s->name->values,
            'description' => (object) $s->description->values,
            'icon' => $s->icon,
            'pricing' => $s->pricing->value,
            'slotKind' => $s->slotKind?->value,
            'maxQuantity' => $s->maxQuantity,
            'limitToBeds' => $s->limitToBeds,
            'fixedFrom' => $s->fixedFrom?->value,
            'needsFixedPrice' => $needsFixedPrice,
            'vatRate' => $s->vatRate,
            'needsValidation' => $s->needsValidation,
            'moment' => $s->moment->value,
            'noticeHours' => $s->noticeHours,
            'active' => $s->active,
            'position' => $s->position,
            'propertyIds' => $s->propertyIds,
            'options' => array_map(static fn(ServiceOption $o): array => [
                'id' => $o->id,
                'label' => (object) $o->label->values,
                'description' => (object) $o->description->values,
                'time' => $o->time,
                'requiresNoTurnover' => $o->requiresNoTurnover,
                'includes' => $o->includes,
            ], $s->options),
            'prices' => array_map(static fn(ServicePrice $p): array => $p->toArray(), $s->prices),
            'stock' => array_map(static fn(ServiceStockLine $l): array => $l->toArray(), $s->stock),
        ];
    }
}
