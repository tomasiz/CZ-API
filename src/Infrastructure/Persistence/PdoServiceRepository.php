<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Persistence;

use Casamiza\Domain\Service\FixedPriceSource;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Service\ServiceOption;
use Casamiza\Domain\Service\ServicePrice;
use Casamiza\Domain\Service\ServicePricing;
use Casamiza\Domain\Service\ServiceRepositoryInterface;
use Casamiza\Domain\Service\ServiceStockLine;
use Casamiza\Domain\Service\SlotKind;
use DateTimeImmutable;
use Ramsey\Uuid\Uuid;

final class PdoServiceRepository extends BaseRepository implements ServiceRepositoryInterface
{
    protected function table(): string
    {
        return 'services';
    }

    public function all(): array
    {
        return $this->hydrateAll($this->select('*', 'deleted_at IS NULL', [], 'ORDER BY position, created_at, id'));
    }

    public function find(string $id): ?Service
    {
        $row = $this->selectOne('id = :id AND deleted_at IS NULL', ['id' => $id]);

        return $row === null ? null : $this->hydrateAll([$row])[0];
    }

    public function activeFor(string $propertyId): array
    {
        $rows = $this->select('*', 'deleted_at IS NULL AND active = 1', [], 'ORDER BY position, created_at, id');

        return array_values(array_filter(
            $this->hydrateAll($rows),
            static fn(Service $service): bool => $service->appliesTo($propertyId),
        ));
    }

    public function activeUsingStockItem(string $stockItemId): bool
    {
        $statement = $this->pdo()->prepare('SELECT 1 FROM service_stock_items l JOIN services s ON s.tenant_id = l.tenant_id AND s.id = l.service_id
            WHERE l.tenant_id = :tenant AND l.stock_item_id = :item AND s.deleted_at IS NULL AND s.active = 1 LIMIT 1');
        $statement->execute(['tenant' => $this->tenant->id(), 'item' => $stockItemId]);

        return $statement->fetchColumn() !== false;
    }

    public function nextPosition(): int
    {
        $row = $this->selectOne('deleted_at IS NULL', [], 'COALESCE(MAX(position), 0) AS highest');

        return (int) ($row['highest'] ?? 0) + 1;
    }

    public function add(Service $service): void
    {
        $this->atomically(function () use ($service): void {
            $this->insertRow(['id' => $service->id] + $this->values($service));
            $this->replaceProperties($service);
            $this->replaceCatalogue($service);
        });
    }

    public function update(Service $service): void
    {
        $this->atomically(function () use ($service): void {
            $this->updateRow($service->id, $this->values($service));
            $this->replaceProperties($service);
            $this->replaceCatalogue($service);
        });
    }

    public function delete(string $id, DateTimeImmutable $at): bool
    {
        $statement = $this->pdo()->prepare('UPDATE services SET deleted_at = :at WHERE tenant_id = :tenant AND id = :id AND deleted_at IS NULL');
        $statement->execute(['at' => DbDate::toDb($at), 'tenant' => $this->tenant->id(), 'id' => $id]);

        return $statement->rowCount() === 1;
    }

    /** @return array<string, mixed> */
    private function values(Service $s): array
    {
        return [
            'name' => $s->name->toJson(),
            'description' => $s->description->toJson(),
            'icon' => $s->icon,
            'pricing' => $s->pricing->value,
            'slot_kind' => $s->slotKind?->value,
            'max_quantity' => $s->maxQuantity,
            'limit_to_beds' => $s->limitToBeds ? 1 : 0,
            'fixed_from' => $s->fixedFrom?->value,
            'vat_rate' => $s->vatRate,
            'needs_validation' => $s->needsValidation ? 1 : 0,
            'moment' => $s->moment->value,
            'notice_hours' => $s->noticeHours,
            'active' => $s->active ? 1 : 0,
            'position' => $s->position,
        ];
    }

    /** Remplace les logements du service (aucune ligne = tous les logements). */
    private function replaceProperties(Service $service): void
    {
        $tenant = $this->tenant->id();
        $this->pdo()
            ->prepare('DELETE FROM service_properties WHERE tenant_id = :tenant AND service_id = :service')
            ->execute(['tenant' => $tenant, 'service' => $service->id]);

        $insert = $this->pdo()->prepare('INSERT INTO service_properties (tenant_id, service_id, property_id) VALUES (:tenant, :service, :property)');
        foreach ($service->propertyIds ?? [] as $propertyId) {
            $insert->execute(['tenant' => $tenant, 'service' => $service->id, 'property' => $propertyId]);
        }
    }

    /**
     * Réécrit options, inclusions et prix du service. Une option qui garde son identifiant est mise à jour (son identité sert au
     * matériel lié et aux ventes) ; celles qui disparaissent sont supprimées ; les prix sont remplacés en entier.
     */
    private function replaceCatalogue(Service $service): void
    {
        $pdo = $this->pdo();
        $tenant = $this->tenant->id();
        $scope = ['tenant' => $tenant, 'service' => $service->id];

        $pdo->prepare('DELETE FROM service_prices WHERE tenant_id = :tenant AND service_id = :service')->execute($scope);
        $pdo->prepare('DELETE FROM service_stock_items WHERE tenant_id = :tenant AND service_id = :service')->execute($scope);
        $pdo->prepare('DELETE i FROM service_option_includes i JOIN service_options o ON o.tenant_id = i.tenant_id AND o.id = i.option_id
            WHERE o.tenant_id = :tenant AND o.service_id = :service')->execute($scope);

        $statement = $pdo->prepare('SELECT id FROM service_options WHERE tenant_id = :tenant AND service_id = :service');
        $statement->execute($scope);
        $existing = array_map(static fn(array $row): string => (string) $row['id'], $statement->fetchAll());

        $keep = array_map(static fn(ServiceOption $o): string => $o->id, $service->options);
        $delete = $pdo->prepare('DELETE FROM service_options WHERE tenant_id = :tenant AND id = :id');
        foreach (array_diff($existing, $keep) as $id) {
            $delete->execute(['tenant' => $tenant, 'id' => $id]);
        }

        $upsert = $pdo->prepare('INSERT INTO service_options (id, tenant_id, service_id, label, description, time, requires_no_turnover, position)
            VALUES (:id, :tenant, :service, :label, :description, :time, :turnover, :position)
            ON DUPLICATE KEY UPDATE label = VALUES(label), description = VALUES(description), time = VALUES(time),
                requires_no_turnover = VALUES(requires_no_turnover), position = VALUES(position)');
        foreach ($service->options as $position => $option) {
            $upsert->execute($scope + [
                'id' => $option->id,
                'label' => $option->label->toJson(),
                'description' => $option->description->toJson(),
                'time' => $option->time,
                'turnover' => $option->requiresNoTurnover ? 1 : 0,
                'position' => $position + 1,
            ]);
        }

        $include = $pdo->prepare('INSERT INTO service_option_includes (tenant_id, option_id, included_option_id) VALUES (:tenant, :option, :included)');
        foreach ($service->options as $option) {
            foreach ($option->includes as $includedId) {
                $include->execute(['tenant' => $tenant, 'option' => $option->id, 'included' => $includedId]);
            }
        }

        $stock = $pdo->prepare('INSERT INTO service_stock_items (id, tenant_id, service_id, option_id, stock_item_id, quantity)
            VALUES (:id, :tenant, :service, :option, :item, :quantity)');
        foreach ($service->stock as $line) {
            $stock->execute($scope + [
                'id' => Uuid::uuid7()->toString(),
                'option' => $line->optionId,
                'item' => $line->stockItemId,
                'quantity' => $line->quantity,
            ]);
        }

        $price = $pdo->prepare('INSERT INTO service_prices (id, tenant_id, service_id, option_id, property_id, min_nights, fixed_price, unit_price)
            VALUES (:id, :tenant, :service, :option, :property, :nights, :fixed, :unit)');
        foreach ($service->prices as $line) {
            $price->execute($scope + [
                'id' => Uuid::uuid7()->toString(),
                'option' => $line->optionId,
                'property' => $line->propertyId,
                'nights' => $line->minNights,
                'fixed' => $line->fixedPrice,
                'unit' => $line->unitPrice,
            ]);
        }
    }

    /**
     * @param list<array<array-key, mixed>> $rows
     * @return list<Service>
     */
    private function hydrateAll(array $rows): array
    {
        $pdo = $this->pdo();
        $tenant = ['tenant' => $this->tenant->id()];

        $statement = $pdo->prepare('SELECT service_id, property_id FROM service_properties WHERE tenant_id = :tenant ORDER BY property_id');
        $statement->execute($tenant);
        $properties = [];
        foreach ($statement->fetchAll() as $link) {
            $properties[(string) $link['service_id']][] = (string) $link['property_id'];
        }

        $statement = $pdo->prepare('SELECT option_id, included_option_id FROM service_option_includes WHERE tenant_id = :tenant ORDER BY included_option_id');
        $statement->execute($tenant);
        $includes = [];
        foreach ($statement->fetchAll() as $link) {
            $includes[(string) $link['option_id']][] = (string) $link['included_option_id'];
        }

        $statement = $pdo->prepare('SELECT * FROM service_options WHERE tenant_id = :tenant ORDER BY position, id');
        $statement->execute($tenant);
        $options = [];
        foreach ($statement->fetchAll() as $row) {
            $options[(string) $row['service_id']][] = new ServiceOption(
                (string) $row['id'],
                LocalizedText::fromJson($row['label']),
                LocalizedText::fromJson($row['description']),
                $row['time'] === null ? null : (string) $row['time'],
                (bool) $row['requires_no_turnover'],
                $includes[(string) $row['id']] ?? [],
            );
        }

        $statement = $pdo->prepare('SELECT * FROM service_prices WHERE tenant_id = :tenant ORDER BY property_id IS NOT NULL, property_id, option_id, min_nights, id');
        $statement->execute($tenant);
        $prices = [];
        foreach ($statement->fetchAll() as $row) {
            $prices[(string) $row['service_id']][] = new ServicePrice(
                $row['option_id'] === null ? null : (string) $row['option_id'],
                $row['property_id'] === null ? null : (string) $row['property_id'],
                (int) $row['min_nights'],
                $row['fixed_price'] === null ? null : (float) $row['fixed_price'],
                (float) $row['unit_price'],
            );
        }

        $statement = $pdo->prepare('SELECT * FROM service_stock_items WHERE tenant_id = :tenant ORDER BY option_id IS NOT NULL, option_id, stock_item_id');
        $statement->execute($tenant);
        $stock = [];
        foreach ($statement->fetchAll() as $row) {
            $stock[(string) $row['service_id']][] = new ServiceStockLine(
                $row['option_id'] === null ? null : (string) $row['option_id'],
                (string) $row['stock_item_id'],
                (int) $row['quantity'],
            );
        }

        return array_map(fn(array $row): Service => new Service(
            (string) $row['id'],
            LocalizedText::fromJson($row['name']),
            LocalizedText::fromJson($row['description']),
            (string) $row['icon'],
            (float) $row['vat_rate'],
            (bool) $row['needs_validation'],
            ServiceMoment::from((string) $row['moment']),
            (int) $row['notice_hours'],
            (bool) $row['active'],
            (int) $row['position'],
            $properties[(string) $row['id']] ?? null,
            ServicePricing::from((string) $row['pricing']),
            $row['slot_kind'] === null ? null : SlotKind::from((string) $row['slot_kind']),
            $row['max_quantity'] === null ? null : (int) $row['max_quantity'],
            $options[(string) $row['id']] ?? [],
            $prices[(string) $row['id']] ?? [],
            (bool) $row['limit_to_beds'],
            $row['fixed_from'] === null ? null : FixedPriceSource::from((string) $row['fixed_from']),
            $stock[(string) $row['id']] ?? [],
        ), $rows);
    }

    private function atomically(callable $work): void
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            $work();

            return;
        }
        $pdo->beginTransaction();
        try {
            $work();
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }
    }
}
