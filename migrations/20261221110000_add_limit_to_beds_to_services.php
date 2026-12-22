<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * `services.limit_to_beds` : la quantité commandable d'un service au prix unitaire est plafonnée par le nombre de lits du logement
 * (rafraîchissement : un par lit). Se combine avec `max_quantity` (le plus petit des deux gagne).
 */
final class AddLimitToBedsToServices extends AbstractMigration
{
    public function change(): void
    {
        $this->table('services')
            ->addColumn('limit_to_beds', 'boolean', ['default' => false, 'after' => 'max_quantity'])
            ->update();
    }
}
