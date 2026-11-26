<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Informations pratiques d'un logement, lues dans Guesty à chaque synchro (livret d'accueil de la guest-app et fiche du
 * logement dans l'administration) :
 * - `guide` : JSON non secret (couchages, horaires, parking, déchets, bagages, contact, équipements, position…) ;
 * - `access_encrypted` : mot de passe Wi-Fi et codes d'accès, **chiffrés au repos** (libsodium, comme les clés Stripe).
 */
final class AddGuideToProperties extends AbstractMigration
{
    public function change(): void
    {
        $this->table('properties')
            ->addColumn('guide', 'json', ['null' => true, 'default' => null])
            ->addColumn('access_encrypted', 'text', ['null' => true, 'default' => null])
            ->update();
    }
}
