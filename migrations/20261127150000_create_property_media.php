<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Médias d'un logement (photos, plus tard vidéos), rangés par collection. Première collection : `arrival-step`, les photos
 * du chemin d'arrivée (« Étape 1 sur 5 »), importées du Google Drive des logements. La table est faite pour recevoir ensuite
 * les médias des catégories d'informations (télévision, climatisation, état des lieux…) sans être refaite.
 *
 * Les fichiers sont dans `storage/media/<tenant>/` (hors webroot, nom aléatoire) ; `path` est une référence opaque.
 * `position` (à partir de 1) est unique par logement et collection : c'est l'ordre d'affichage.
 */
final class CreatePropertyMedia extends AbstractMigration
{
    public function change(): void
    {
        $this->table('property_media', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('property_id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('collection', 'string', ['limit' => 40])
            ->addColumn('kind', 'enum', ['values' => ['image', 'video'], 'default' => 'image'])
            ->addColumn('position', 'integer')
            ->addColumn('label', 'string', ['limit' => 120, 'null' => true, 'default' => null])
            ->addColumn('path', 'string', ['limit' => 255])
            ->addColumn('mime', 'string', ['limit' => 60])
            ->addColumn('size_bytes', 'integer')
            ->addColumn('sha256', 'char', ['limit' => 64])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['tenant_id', 'id'], ['unique' => true, 'name' => 'uq_property_media_tenant_id'])
            ->addIndex(['tenant_id', 'property_id', 'collection', 'position'], ['unique' => true, 'name' => 'uq_property_media_position'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'property_id'], 'properties', ['tenant_id', 'id'], ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->create();
    }
}
