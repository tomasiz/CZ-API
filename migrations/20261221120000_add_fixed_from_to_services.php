<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * `services.fixed_from` : d'où vient le montant fixe d'un service au prix unitaire quand sa ligne par défaut n'en a pas (« à
 * renseigner ») : `cleaning-fee` = le ménage du logement (`properties.cleaning_fee`, lu à chaque requête, jamais copié). Nul = il se
 * saisit logement par logement.
 */
final class AddFixedFromToServices extends AbstractMigration
{
    public function change(): void
    {
        $this->table('services')
            ->addColumn('fixed_from', 'enum', ['values' => ['cleaning-fee'], 'null' => true, 'default' => null, 'after' => 'limit_to_beds'])
            ->update();
    }
}
