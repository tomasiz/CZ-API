<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Persistence;

use Casamiza\Domain\Integration\Provider;
use Casamiza\Domain\Tenant\Tenant;
use Casamiza\Domain\Tenant\TenantRepositoryInterface;
use Casamiza\Domain\Tenant\TenantStatus;
use PDOException;

final readonly class PdoTenantRepository implements TenantRepositoryInterface
{
    public function __construct(private Database $database) {}

    public function find(string $id): ?Tenant
    {
        return $this->one('id = :value', $id);
    }

    public function findBySlug(string $slug): ?Tenant
    {
        return $this->one('slug = :value', $slug);
    }

    public function add(Tenant $tenant): void
    {
        $this->database->pdo()
            ->prepare('INSERT INTO tenants (id, name, slug, status) VALUES (:id, :name, :slug, :status)')
            ->execute(['id' => $tenant->id, 'name' => $tenant->name, 'slug' => $tenant->slug, 'status' => $tenant->status->value]);
    }

    public function changeSlug(string $id, string $slug): bool
    {
        try {
            $statement = $this->database->pdo()->prepare('UPDATE tenants SET slug = :slug WHERE id = :id');
            $statement->execute(['slug' => $slug, 'id' => $id]);
        } catch (PDOException $e) {
            // Violation de l'index unique : le slug est déjà pris.
            if (($e->errorInfo[0] ?? '') === '23000') {
                return false;
            }
            throw $e;
        }

        // MySQL ne compte pas une ligne « modifiée » par la même valeur : on relit pour distinguer « inchangé » d'« inconnu ».
        return $statement->rowCount() > 0 || $this->find($id)?->slug === $slug;
    }

    public function idsWithIntegration(Provider $provider): array
    {
        $statement = $this->database->pdo()->prepare(
            "SELECT t.id FROM tenants t
             JOIN integrations i ON i.tenant_id = t.id AND i.provider = :provider
             WHERE t.status = 'active' ORDER BY t.id",
        );
        $statement->execute(['provider' => $provider->value]);

        return array_values(array_map(strval(...), $statement->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /** `$where` est écrit ici (jamais une entrée utilisateur) ; la valeur est liée. */
    private function one(string $where, string $value): ?Tenant
    {
        $statement = $this->database->pdo()->prepare("SELECT id, name, slug, status FROM tenants WHERE {$where}");
        $statement->execute(['value' => $value]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }

        return new Tenant((string) $row['id'], (string) $row['name'], (string) $row['slug'], TenantStatus::from((string) $row['status']));
    }
}
