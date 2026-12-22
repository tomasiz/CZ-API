<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Catalogue v2 (tranche 4 de UPSALES.md) : options, prix par logement et par palier de nuits, services à créneaux.
 *
 * - `services` gagne `pricing` (`per-unit` / `options`), `slot_kind` (early / late), `max_quantity` ; `deadline_hours` devient
 *   `notice_hours` (même valeur) ; la colonne `price` disparaît : chaque prix devient la ligne **par défaut** de `service_prices`.
 * - `service_options` : un choix d'un service (créneau, formule), textes par langue ; `service_option_includes` : options du même
 *   service qu'une option « complet » regroupe.
 * - `service_prices` : total = `fixed_price` + `unit_price` × quantité ; `option_id` nul = service sans option ; `property_id` nul
 *   = prix par défaut ; `min_nights` = palier. `fixed_price` nul = partie fixe à renseigner (le service n'est pas proposé).
 *   Les clés étrangères composites ne s'appliquent pas à une colonne nulle (MySQL), ce qui est voulu.
 */
final class CreateCatalogueV2 extends AbstractMigration
{
    public function up(): void
    {
        $this->table('service_options', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('service_id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('label', 'json')
            ->addColumn('description', 'json')
            ->addColumn('time', 'char', ['limit' => 5, 'null' => true])
            ->addColumn('requires_no_turnover', 'boolean', ['default' => false])
            ->addColumn('position', 'integer', ['default' => 0])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['tenant_id', 'id'], ['unique' => true, 'name' => 'uq_service_options_tenant_id'])
            ->addIndex(['tenant_id', 'service_id', 'position'], ['name' => 'idx_service_options_service'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'service_id'], 'services', ['tenant_id', 'id'], ['delete' => 'CASCADE', 'update' => 'RESTRICT'])
            ->create();

        $this->table('service_option_includes', ['id' => false, 'primary_key' => ['option_id', 'included_option_id']])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('option_id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('included_option_id', 'char', ['limit' => 36, 'null' => false])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'option_id'], 'service_options', ['tenant_id', 'id'], ['delete' => 'CASCADE', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'included_option_id'], 'service_options', ['tenant_id', 'id'], ['delete' => 'CASCADE', 'update' => 'RESTRICT'])
            ->create();

        $this->table('service_prices', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('service_id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('option_id', 'char', ['limit' => 36, 'null' => true])
            ->addColumn('property_id', 'char', ['limit' => 36, 'null' => true])
            ->addColumn('min_nights', 'integer', ['default' => 1])
            ->addColumn('fixed_price', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true, 'default' => 0])
            ->addColumn('unit_price', 'decimal', ['precision' => 12, 'scale' => 2, 'default' => 0])
            ->addIndex(['tenant_id', 'service_id'], ['name' => 'idx_service_prices_service'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'service_id'], 'services', ['tenant_id', 'id'], ['delete' => 'CASCADE', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'option_id'], 'service_options', ['tenant_id', 'id'], ['delete' => 'CASCADE', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'property_id'], 'properties', ['tenant_id', 'id'], ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->create();

        // Le prix de chaque service existant devient sa ligne par défaut (à partir de la première nuit, sans partie fixe).
        $this->execute('INSERT INTO service_prices (id, tenant_id, service_id, option_id, property_id, min_nights, fixed_price, unit_price)
            SELECT UUID(), tenant_id, id, NULL, NULL, 1, 0, price FROM services');

        $this->table('services')
            ->renameColumn('deadline_hours', 'notice_hours')
            ->addColumn('pricing', 'enum', ['values' => ['per-unit', 'options'], 'default' => 'per-unit', 'after' => 'icon'])
            ->addColumn('slot_kind', 'enum', ['values' => ['early-checkin', 'late-checkout'], 'null' => true, 'default' => null, 'after' => 'pricing'])
            ->addColumn('max_quantity', 'integer', ['null' => true, 'default' => null, 'after' => 'slot_kind'])
            ->removeColumn('price')
            ->update();
    }

    public function down(): void
    {
        $this->table('services')
            ->addColumn('price', 'decimal', ['precision' => 12, 'scale' => 2, 'default' => 0, 'after' => 'icon'])
            ->update();
        $this->execute('UPDATE services s JOIN service_prices p ON p.tenant_id = s.tenant_id AND p.service_id = s.id
            AND p.option_id IS NULL AND p.property_id IS NULL AND p.min_nights = 1 SET s.price = p.unit_price');

        $this->table('services')
            ->removeColumn('pricing')
            ->removeColumn('slot_kind')
            ->removeColumn('max_quantity')
            ->renameColumn('notice_hours', 'deadline_hours')
            ->update();

        $this->table('service_prices')->drop()->save();
        $this->table('service_option_includes')->drop()->save();
        $this->table('service_options')->drop()->save();
    }
}
