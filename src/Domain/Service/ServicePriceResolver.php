<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/**
 * Prix effectif : si le logement a ses propres lignes pour (service, option), elles seules comptent, sinon les lignes par défaut.
 * Parmi elles, le palier au plus grand `minNights` qui ne dépasse pas les nuits du séjour ; si le logement n'a aucun palier
 * qui convienne, on retombe sur les lignes par défaut.
 */
final class ServicePriceResolver
{
    /**
     * @param ?float $propertyCleaningFee ménage du logement (TTC, lu dans Guesty) : sert de montant fixe quand la ligne retenue n'en a
     *                                    pas et que le service le prend dans le logement (`fixedFrom`), s'il est supérieur à 0
     */
    public function resolve(Service $service, ?string $optionId, string $propertyId, int $nights, ?float $propertyCleaningFee = null): ?ResolvedPrice
    {
        $forTarget = array_values(array_filter(
            $service->prices,
            static fn(ServicePrice $p): bool => $p->optionId === $optionId,
        ));
        $own = array_values(array_filter($forTarget, static fn(ServicePrice $p): bool => $p->propertyId === $propertyId));
        $default = array_values(array_filter($forTarget, static fn(ServicePrice $p): bool => $p->propertyId === null));

        $line = $this->tier($own, $nights) ?? $this->tier($default, $nights);

        if ($line === null) {
            return null;
        }
        $fixed = $line->fixedPrice;
        if ($fixed === null && $service->fixedFrom === FixedPriceSource::CleaningFee && $propertyCleaningFee !== null && $propertyCleaningFee > 0) {
            $fixed = $propertyCleaningFee;
        }

        return new ResolvedPrice($fixed, $line->unitPrice, $line->minNights);
    }

    /** @param list<ServicePrice> $lines */
    private function tier(array $lines, int $nights): ?ServicePrice
    {
        $best = null;
        foreach ($lines as $line) {
            if ($line->minNights <= $nights && ($best === null || $line->minNights > $best->minNights)) {
                $best = $line;
            }
        }

        return $best;
    }
}
