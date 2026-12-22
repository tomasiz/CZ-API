<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * `service_stock_items` : le matériel qu'un service ou une option consomme (S2). `option_id` nul = service au prix unitaire
 * (la consommation est alors `quantity` par unité commandée) ; une option qui regroupe d'autres options n'a pas de ligne propre.
 * Aucune ligne = illimité. Les clés étrangères composites ne s'appliquent pas à `option_id` nul (MySQL), ce qui est voulu.
 * Un matériel lié ne se supprime pas en base (RESTRICT) ; la règle métier `stock_item_in_use` est posée avant, par le service.
 */
final class CreateServiceStockItems extends AbstractMigration
{
    public function change(): void
    {
        $this->table('service_stock_items', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('service_id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('option_id', 'char', ['limit' => 36, 'null' => true])
            ->addColumn('stock_item_id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('quantity', 'integer', ['default' => 1])
            ->addIndex(['tenant_id', 'service_id'], ['name' => 'idx_service_stock_service'])
            ->addIndex(['tenant_id', 'stock_item_id'], ['name' => 'idx_service_stock_item'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'service_id'], 'services', ['tenant_id', 'id'], ['delete' => 'CASCADE', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'option_id'], 'service_options', ['tenant_id', 'id'], ['delete' => 'CASCADE', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'stock_item_id'], 'stock_items', ['tenant_id', 'id'], ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->create();
    }
}
