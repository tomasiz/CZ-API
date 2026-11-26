<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Catalogue des ventes additionnelles proposées aux voyageurs (guest-app).
 *
 * `name` et `description` sont des JSON par langue (`{"fr": "…"}`, repli sur `fr` à la lecture) ; le prix est TTC (payé par
 * le voyageur à la conciergerie) et `vat_rate` la TVA qu'il contient (20 % par défaut : une entreprise facture un particulier).
 * Suppression logique (`deleted_at`) : les ventes futures référenceront un service. `service_properties` restreint le service à
 * des logements ; aucune ligne = tous les logements.
 */
final class CreateServices extends AbstractMigration
{
    public function change(): void
    {
        $this->table('services', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('name', 'json')
            ->addColumn('description', 'json')
            ->addColumn('icon', 'string', ['limit' => 40])
            ->addColumn('price', 'decimal', ['precision' => 12, 'scale' => 2, 'default' => 0])
            ->addColumn('vat_rate', 'decimal', ['precision' => 5, 'scale' => 2, 'default' => 20])
            ->addColumn('needs_validation', 'boolean', ['default' => false])
            ->addColumn('moment', 'enum', ['values' => ['before-arrival', 'arrival', 'during', 'departure']])
            ->addColumn('deadline_hours', 'integer', ['default' => 0])
            ->addColumn('active', 'boolean', ['default' => true])
            ->addColumn('position', 'integer', ['default' => 0])
            ->addColumn('deleted_at', 'datetime', ['null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['tenant_id', 'id'], ['unique' => true, 'name' => 'uq_services_tenant_id'])
            ->addIndex(['tenant_id', 'deleted_at', 'position'], ['name' => 'idx_services_tenant_position'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->create();

        $this->table('service_properties', ['id' => false, 'primary_key' => ['service_id', 'property_id']])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('service_id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('property_id', 'char', ['limit' => 36, 'null' => false])
            ->addIndex(['tenant_id', 'property_id'], ['name' => 'idx_service_properties_tenant_property'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'service_id'], 'services', ['tenant_id', 'id'], ['delete' => 'CASCADE', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'property_id'], 'properties', ['tenant_id', 'id'], ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->create();
    }
}
