<?php

declare(strict_types=1);

namespace Casamiza\Domain\Stock;

use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceStockLine;

/**
 * Besoin en matériel d'une commande, **sans accès aux données** : déplie les options regroupées (« complet » consomme ce que
 * consomment ses options), multiplie par la quantité et additionne par matériel. Plusieurs lignes d'un même panier se cumulent
 * avec `add` avant d'être comparées au stock (le pack dodo et le « complet » prennent tous deux un lit parapluie).
 */
final class StockDemand
{
    /** @param array<string, int> $units unités par identifiant de matériel */
    private function __construct(private array $units = []) {}

    public static function none(): self
    {
        return new self();
    }

    /** Besoin d'une option (quantité 1), ou d'un service au prix unitaire (`$optionId` nul) pour `$quantity` unités. */
    public static function for(Service $service, ?string $optionId, int $quantity = 1): self
    {
        $units = [];
        foreach (self::linesOf($service, $optionId) as $line) {
            $units[$line->stockItemId] = ($units[$line->stockItemId] ?? 0) + $line->quantity * $quantity;
        }

        return new self($units);
    }

    public function add(self $other): self
    {
        $units = $this->units;
        foreach ($other->units as $item => $quantity) {
            $units[$item] = ($units[$item] ?? 0) + $quantity;
        }

        return new self($units);
    }

    /** @return array<string, int> */
    public function units(): array
    {
        return $this->units;
    }

    public function isEmpty(): bool
    {
        return $this->units === [];
    }

    /** @return list<ServiceStockLine> lignes de l'option, ou de celles qu'elle regroupe */
    private static function linesOf(Service $service, ?string $optionId): array
    {
        $ids = [$optionId];
        if ($optionId !== null) {
            $option = $service->option($optionId);
            if ($option !== null && $option->includes !== []) {
                $ids = $option->includes;
            }
        }

        return array_values(array_filter(
            $service->stock,
            static fn(ServiceStockLine $line): bool => in_array($line->optionId, $ids, true),
        ));
    }
}
