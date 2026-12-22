<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Matériel prêté aux voyageurs (stocks des ventes additionnelles, tranche S1, 19/12/2026).
 *
 * `stock_items` : un matériel physique (« Lit parapluie »…), nom interne en texte simple, quantité totale et tampon de
 * nettoyage en jours. Suppression logique. Aucun compteur « en prêt » : l'occupation se déduira des ventes (S3).
 * `stock_adjustments` : historique en ajout seul des changements de quantité (casse, perte, retrouvé, correction) ; l'utilisateur
 * n'a pas de clé étrangère (la ligne survit à son départ).
 */
final class CreateStock extends AbstractMigration
{
    public function change(): void
    {
        $this->table('stock_items', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('name', 'string', ['limit' => 80])
            ->addColumn('quantity', 'integer', ['default' => 0])
            ->addColumn('buffer_days', 'integer', ['default' => 0])
            ->addColumn('deleted_at', 'datetime', ['null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['tenant_id', 'id'], ['unique' => true, 'name' => 'uq_stock_items_tenant_id'])
            ->addIndex(['tenant_id', 'deleted_at', 'name'], ['name' => 'idx_stock_items_tenant_name'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->create();

        $this->table('stock_adjustments', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('stock_item_id', 'char', ['limit' => 36])
            ->addColumn('delta', 'integer')
            ->addColumn('reason', 'enum', ['values' => ['broken', 'lost', 'found', 'correction']])
            ->addColumn('quantity_before', 'integer')
            ->addColumn('quantity_after', 'integer')
            ->addColumn('note', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('user_id', 'char', ['limit' => 36, 'null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['tenant_id', 'stock_item_id', 'created_at'], ['name' => 'idx_stock_adjustments_item'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'stock_item_id'], 'stock_items', ['tenant_id', 'id'], ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->create();
    }
}
