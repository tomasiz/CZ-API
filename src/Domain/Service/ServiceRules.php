<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/**
 * Cohérence d'un service **tel qu'il sera enregistré** (après application d'un patch) : tarification, options, créneaux, prix.
 * Les erreurs sont des codes par champ, avec le chemin de l'élément fautif (`options.1.time`, `prices.0.optionId`).
 */
final class ServiceRules
{
    public const MAX_OPTIONS = 20;
    public const MAX_PRICES = 500;
    public const MAX_STOCK_LINES = 100;
    public const MAX_NIGHTS = 365;

    /** @return array<string, list<string>> */
    public static function violations(Service $service): array
    {
        $errors = [];
        $fail = static function (string $field, string $code) use (&$errors): void {
            $errors[$field][] = $code;
        };

        $perUnit = $service->pricing === ServicePricing::PerUnit;
        if ($perUnit) {
            if ($service->options !== []) {
                $fail('options', 'not_allowed');
            }
            if ($service->slotKind !== null) {
                $fail('slotKind', 'not_allowed');
            }
        } else {
            if ($service->options === []) {
                $fail('options', 'required');
            }
            if ($service->maxQuantity !== null) {
                $fail('maxQuantity', 'not_allowed');
            }
            if ($service->limitToBeds) {
                $fail('limitToBeds', 'not_allowed');
            }
        }

        // Le montant fixe vient du logement seulement pour un service au prix unitaire dont la ligne par défaut n'en a pas.
        if ($service->fixedFrom !== null && (!$perUnit || $service->basePrice()?->fixedPrice !== null)) {
            $fail('fixedFrom', 'not_allowed');
        }

        foreach (self::optionViolations($service) as $field => $codes) {
            foreach ($codes as $code) {
                $fail($field, $code);
            }
        }
        foreach (self::priceViolations($service) as $field => $codes) {
            foreach ($codes as $code) {
                $fail($field, $code);
            }
        }
        foreach (self::stockViolations($service) as $field => $codes) {
            foreach ($codes as $code) {
                $fail($field, $code);
            }
        }

        return $errors;
    }

    /**
     * Matériel lié : une ligne par (option, matériel), quantité de 1 à `ServiceStockLine::MAX_QUANTITY`. Un service au prix unitaire
     * lie du matériel à lui-même (option nulle), un service à options à ses options ; une option qui en regroupe d'autres n'a pas de
     * matériel propre.
     *
     * @return array<string, list<string>>
     */
    private static function stockViolations(Service $service): array
    {
        $errors = [];
        $perUnit = $service->pricing === ServicePricing::PerUnit;
        $seen = [];
        foreach ($service->stock as $i => $line) {
            $path = 'stock.' . $i;
            if ($line->quantity < 1 || $line->quantity > ServiceStockLine::MAX_QUANTITY) {
                $errors[$path . '.quantity'][] = 'invalid_value';
            }
            if ($perUnit && $line->optionId !== null) {
                $errors[$path . '.optionId'][] = 'not_allowed';
            }
            if (!$perUnit) {
                $option = $line->optionId === null ? null : $service->option($line->optionId);
                if ($line->optionId === null) {
                    $errors[$path . '.optionId'][] = 'required';
                } elseif ($option === null) {
                    $errors[$path . '.optionId'][] = 'invalid_value';
                } elseif ($option->includes !== []) {
                    $errors[$path . '.optionId'][] = 'not_allowed';
                }
            }
            $key = ($line->optionId ?? '') . '|' . $line->stockItemId;
            if (isset($seen[$key])) {
                $errors[$path][] = 'duplicate';
            }
            $seen[$key] = true;
        }

        return $errors;
    }

    /** @return array<string, list<string>> */
    private static function optionViolations(Service $service): array
    {
        $errors = [];
        $ids = [];
        foreach ($service->options as $option) {
            $ids[$option->id] = $option;
        }

        foreach ($service->options as $i => $option) {
            $path = 'options.' . $i;
            if ($service->slotKind !== null) {
                if ($option->time === null) {
                    $errors[$path . '.time'][] = 'required';
                } elseif (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $option->time) !== 1) {
                    $errors[$path . '.time'][] = 'invalid_format';
                }
                if ($option->includes !== []) {
                    $errors[$path . '.includes'][] = 'not_allowed';
                }
            } else {
                if ($option->time !== null) {
                    $errors[$path . '.time'][] = 'not_allowed';
                }
                if ($option->requiresNoTurnover) {
                    $errors[$path . '.requiresNoTurnover'][] = 'not_allowed';
                }
                if (!isset($option->label->values[Locales::DEFAULT])) {
                    $errors[$path . '.label.' . Locales::DEFAULT][] = 'required';
                }
            }

            foreach ($option->includes as $includedId) {
                $included = $ids[$includedId] ?? null;
                // Une option inclut des options du même service, jamais elle-même ni une option qui en inclut déjà d'autres.
                if ($included === null || $includedId === $option->id || $included->includes !== []) {
                    $errors[$path . '.includes'][] = 'invalid_value';

                    break;
                }
            }
        }

        return $errors;
    }

    /** @return array<string, list<string>> */
    private static function priceViolations(Service $service): array
    {
        $errors = [];
        $perUnit = $service->pricing === ServicePricing::PerUnit;
        $seen = [];

        foreach ($service->prices as $i => $price) {
            $path = 'prices.' . $i;
            if ($perUnit && $price->optionId !== null) {
                $errors[$path . '.optionId'][] = 'not_allowed';
            }
            if (!$perUnit) {
                if ($price->optionId === null) {
                    $errors[$path . '.optionId'][] = 'required';
                } elseif ($service->option($price->optionId) === null) {
                    $errors[$path . '.optionId'][] = 'invalid_value';
                }
            }
            $key = ($price->optionId ?? '') . '|' . ($price->propertyId ?? '') . '|' . $price->minNights;
            if (isset($seen[$key])) {
                $errors[$path][] = 'duplicate';
            }
            $seen[$key] = true;
        }

        // Chaque cible (le service, ou chaque option) a un prix par défaut dès la première nuit.
        $targets = $perUnit ? [null] : array_map(static fn(ServiceOption $o): string => $o->id, $service->options);
        foreach ($targets as $target) {
            $hasDefault = false;
            foreach ($service->prices as $price) {
                if ($price->optionId === $target && $price->propertyId === null && $price->minNights === 1) {
                    $hasDefault = true;
                }
            }
            if (!$hasDefault) {
                $errors['prices'][] = 'required';

                break;
            }
        }

        return $errors;
    }
}
