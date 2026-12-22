<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Commandes et ventes additionnelles (tranche 5, lot 5b).
 *
 * `orders` : une commande = un paiement. `expires_at` n'est posé que sur une commande passée par le voyageur depuis son panier :
 * le matériel est retenu jusque-là. `sales` : une ligne par service, tout **figé** à la vente (le catalogue peut changer ensuite).
 * `sale_stock_lines` : matériel consommé par la vente, figé lui aussi. Aucun compteur de stock : l'occupation se déduit de ces
 * lignes et des dates de la réservation, lues en direct. `option_id` n'a pas de clé étrangère (une option peut disparaître).
 */
final class CreateOrders extends AbstractMigration
{
    public function change(): void
    {
        $this->table('orders', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('reservation_id', 'char', ['limit' => 36])
            ->addColumn('origin', 'enum', ['values' => ['guest-app', 'manual']])
            ->addColumn('payment_method', 'enum', ['values' => ['online', 'direct']])
            ->addColumn('payment_status', 'enum', ['values' => ['awaiting', 'paid', 'expired', 'cancelled']])
            ->addColumn('amount', 'decimal', ['precision' => 12, 'scale' => 2])
            ->addColumn('checkout_session_id', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('payment_intent_id', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('expires_at', 'datetime', ['null' => true])
            ->addColumn('paid_at', 'datetime', ['null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['tenant_id', 'id'], ['unique' => true, 'name' => 'uq_orders_tenant_id'])
            ->addIndex(['tenant_id', 'reservation_id', 'payment_status'], ['name' => 'idx_orders_reservation'])
            ->addIndex(['tenant_id', 'checkout_session_id'], ['name' => 'idx_orders_session'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'reservation_id'], 'reservations', ['tenant_id', 'id'], ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->create();

        $this->table('sales', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('order_id', 'char', ['limit' => 36])
            ->addColumn('reservation_id', 'char', ['limit' => 36])
            ->addColumn('property_id', 'char', ['limit' => 36])
            ->addColumn('service_id', 'char', ['limit' => 36])
            ->addColumn('option_id', 'char', ['limit' => 36, 'null' => true])
            ->addColumn('status', 'enum', ['values' => ['pending', 'accepted', 'done', 'cancelled']])
            ->addColumn('service_name', 'json')
            ->addColumn('option_label', 'json')
            ->addColumn('option_time', 'string', ['limit' => 5, 'null' => true])
            ->addColumn('quantity', 'integer')
            ->addColumn('fixed_price', 'decimal', ['precision' => 12, 'scale' => 2])
            ->addColumn('unit_price', 'decimal', ['precision' => 12, 'scale' => 2])
            ->addColumn('min_nights', 'integer', ['default' => 1])
            ->addColumn('total', 'decimal', ['precision' => 12, 'scale' => 2])
            ->addColumn('vat_rate', 'decimal', ['precision' => 5, 'scale' => 2])
            ->addColumn('moment', 'enum', ['values' => ['before-arrival', 'arrival', 'during', 'departure']])
            ->addColumn('execution_at', 'datetime')
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['tenant_id', 'id'], ['unique' => true, 'name' => 'uq_sales_tenant_id'])
            ->addIndex(['tenant_id', 'order_id'], ['name' => 'idx_sales_order'])
            ->addIndex(['tenant_id', 'status', 'execution_at'], ['name' => 'idx_sales_execution'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'order_id'], 'orders', ['tenant_id', 'id'], ['delete' => 'CASCADE', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'reservation_id'], 'reservations', ['tenant_id', 'id'], ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'service_id'], 'services', ['tenant_id', 'id'], ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->create();

        $this->table('sale_stock_lines', ['id' => false, 'primary_key' => ['tenant_id', 'sale_id', 'stock_item_id']])
            ->addColumn('tenant_id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('sale_id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('stock_item_id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('quantity', 'integer')
            ->addIndex(['tenant_id', 'stock_item_id'], ['name' => 'idx_sale_stock_item'])
            ->addForeignKey(['tenant_id', 'sale_id'], 'sales', ['tenant_id', 'id'], ['delete' => 'CASCADE', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'stock_item_id'], 'stock_items', ['tenant_id', 'id'], ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->create();
    }
}
