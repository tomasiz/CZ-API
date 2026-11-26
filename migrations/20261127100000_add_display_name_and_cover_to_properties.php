<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Ce que le voyageur voit d'un logement (guest-app) :
 * - `guesty_title` : titre public de l'annonce, lu dans Guesty à chaque synchro ;
 * - `display_name` : nom saisi dans Casamiza par un administrateur, **jamais écrasé** par la synchro (vide = titre Guesty,
 *   à défaut nom interne) ;
 * - `cover_source_url` : adresse de la première photo de l'annonce chez Guesty (lue à chaque synchro) ;
 * - `cover_path` : copie réduite sur nos serveurs (`storage/covers/`), faite à la première demande d'un voyageur ;
 * - `cover_copied_from` : adresse dont cette copie a été faite. Si elle diffère de `cover_source_url`, la copie est périmée :
 *   elle est refaite à la demande suivante, et l'ancien fichier supprimé.
 */
final class AddDisplayNameAndCoverToProperties extends AbstractMigration
{
    public function change(): void
    {
        $this->table('properties')
            ->addColumn('guesty_title', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('display_name', 'string', ['limit' => 120, 'null' => true, 'default' => null])
            ->addColumn('cover_source_url', 'string', ['limit' => 1000, 'null' => true, 'default' => null])
            ->addColumn('cover_path', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('cover_copied_from', 'string', ['limit' => 1000, 'null' => true, 'default' => null])
            ->update();
    }
}
