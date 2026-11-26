<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Couleurs de la guest-app (page publique du voyageur) : couleur principale du thème clair et, facultativement, du thème
 * sombre. `#rrggbb` en minuscules ; chaîne vide = couleur par défaut de Casamiza. Rien de secret.
 */
final class AddGuestColorsToCompanySettings extends AbstractMigration
{
    public function change(): void
    {
        $this->table('company_settings')
            ->addColumn('guest_primary_color', 'string', ['limit' => 7, 'default' => ''])
            ->addColumn('guest_primary_color_dark', 'string', ['limit' => 7, 'default' => ''])
            ->update();
    }
}
