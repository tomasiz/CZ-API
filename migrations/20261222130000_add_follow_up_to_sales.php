<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** Suivi d'une vente par la conciergerie (responsable, note, matériel récupéré) et annulation avec remboursement. */
final class AddFollowUpToSales extends AbstractMigration
{
    public function change(): void
    {
        $this->table('sales')
            // Sans clé étrangère : la vente survit au départ d'un membre.
            ->addColumn('assignee_user_id', 'char', ['limit' => 36, 'null' => true, 'default' => null])
            ->addColumn('note', 'string', ['limit' => 500, 'default' => ''])
            ->addColumn('returned_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('cancelled_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('refund_id', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('refund_status', 'string', ['limit' => 20, 'null' => true, 'default' => null])
            ->addColumn('refunded_amount', 'decimal', ['precision' => 12, 'scale' => 2, 'default' => '0.00'])
            ->addIndex(['tenant_id', 'refund_id'], ['name' => 'idx_sales_tenant_refund'])
            ->update();
    }
}
