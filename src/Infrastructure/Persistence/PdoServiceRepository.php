<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Persistence;

use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Service\ServiceRepositoryInterface;
use DateTimeImmutable;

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
        });
    }

    public function update(Service $service): void
    {
        $this->atomically(function () use ($service): void {
            $this->updateRow($service->id, $this->values($service));
            $this->replaceProperties($service);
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
            'price' => $s->price,
            'vat_rate' => $s->vatRate,
            'needs_validation' => $s->needsValidation ? 1 : 0,
            'moment' => $s->moment->value,
            'deadline_hours' => $s->deadlineHours,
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
     * @param list<array<array-key, mixed>> $rows
     * @return list<Service>
     */
    private function hydrateAll(array $rows): array
    {
        $statement = $this->pdo()->prepare('SELECT service_id, property_id FROM service_properties WHERE tenant_id = :tenant ORDER BY property_id');
        $statement->execute(['tenant' => $this->tenant->id()]);
        $properties = [];
        foreach ($statement->fetchAll() as $link) {
            $properties[(string) $link['service_id']][] = (string) $link['property_id'];
        }

        return array_map(fn(array $row): Service => new Service(
            (string) $row['id'],
            LocalizedText::fromJson($row['name']),
            LocalizedText::fromJson($row['description']),
            (string) $row['icon'],
            (float) $row['price'],
            (float) $row['vat_rate'],
            (bool) $row['needs_validation'],
            ServiceMoment::from((string) $row['moment']),
            (int) $row['deadline_hours'],
            (bool) $row['active'],
            (int) $row['position'],
            $properties[(string) $row['id']] ?? null,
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
