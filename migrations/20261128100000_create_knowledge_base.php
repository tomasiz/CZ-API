<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Ramsey\Uuid\Uuid;

/**
 * « Base de connaissance » des logements : des catégories d'informations (Wi-Fi, machine à café, parking, poubelles, bagages,
 * puis celles que la conciergerie crée : télévision, climatisation…), chacune avec, par logement, un texte interne et des médias.
 *
 * - `knowledge_categories` : au niveau du tenant. `code` est la clé stable d'une catégorie **prédéfinie** (créée ici pour
 *   chaque tenant existant, puis à la création d'un tenant), nul pour une catégorie personnalisée. Le texte venu de Guesty n'est
 *   jamais copié : il est lu à la volée dans `properties.guide` / `access_encrypted`.
 * - `property_knowledge` : le texte **interne** (JSON par langue) d'un logement pour une catégorie, qui s'ajoute au texte de Guesty.
 * - `property_media` : reçoit `category_id` (nul pour les étapes d'arrivée), la durée et l'aperçu d'une vidéo. L'unicité de la
 *   position se fait par catégorie (colonne générée `category_slot`).
 */
final class CreateKnowledgeBase extends AbstractMigration
{
    private const PREDEFINED = [
        ['wifi', 'wifi', 1],
        ['coffee', 'coffee', 2],
        ['parking', 'car', 3],
        ['trash', 'trash-2', 4],
        ['luggage', 'luggage', 5],
    ];

    public function up(): void
    {
        $this->table('knowledge_categories', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('code', 'string', ['limit' => 20, 'null' => true, 'default' => null])
            ->addColumn('name', 'json')
            ->addColumn('icon', 'string', ['limit' => 40])
            ->addColumn('position', 'integer', ['default' => 0])
            ->addColumn('active', 'boolean', ['default' => true])
            ->addColumn('deleted_at', 'datetime', ['null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['tenant_id', 'id'], ['unique' => true, 'name' => 'uq_knowledge_categories_tenant_id'])
            ->addIndex(['tenant_id', 'code'], ['unique' => true, 'name' => 'uq_knowledge_categories_code'])
            ->addIndex(['tenant_id', 'deleted_at', 'position'], ['name' => 'idx_knowledge_categories_position'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->create();

        $this->table('property_knowledge', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('property_id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('category_id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('text', 'json')
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['tenant_id', 'property_id', 'category_id'], ['unique' => true, 'name' => 'uq_property_knowledge_slot'])
            ->addIndex(['tenant_id', 'category_id'], ['name' => 'idx_property_knowledge_category'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'property_id'], 'properties', ['tenant_id', 'id'], ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'category_id'], 'knowledge_categories', ['tenant_id', 'id'], ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->create();

        $this->table('property_media')
            ->addColumn('category_id', 'char', ['limit' => 36, 'null' => true, 'default' => null, 'after' => 'collection'])
            ->addColumn('duration_seconds', 'integer', ['null' => true, 'default' => null])
            ->addColumn('poster_path', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addForeignKey(['tenant_id', 'category_id'], 'knowledge_categories', ['tenant_id', 'id'], ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->update();

        // La position est unique par logement, collection et catégorie (les étapes d'arrivée n'ont pas de catégorie : '').
        $this->execute("ALTER TABLE property_media ADD COLUMN category_slot CHAR(36) GENERATED ALWAYS AS (COALESCE(category_id, '')) VIRTUAL");
        // Le nouvel index d'abord : la clé étrangère composite (tenant_id, property_id) s'appuie sur l'ancien, MySQL refuse de le
        // supprimer tant qu'aucun autre index ne la couvre.
        $this->execute('ALTER TABLE property_media ADD UNIQUE INDEX uq_property_media_slot (tenant_id, property_id, collection, category_slot, position)');
        $this->execute('ALTER TABLE property_media DROP INDEX uq_property_media_position');

        // Catégories prédéfinies des tenants existants (les nouveaux tenants les reçoivent à leur création).
        $now = date('Y-m-d H:i:s');
        foreach ($this->fetchAll('SELECT id FROM tenants') as $tenant) {
            foreach (self::PREDEFINED as [$code, $icon, $position]) {
                $this->table('knowledge_categories')->insert([
                    'id' => Uuid::uuid7()->toString(),
                    'tenant_id' => $tenant['id'],
                    'code' => $code,
                    'name' => '{}',
                    'icon' => $icon,
                    'position' => $position,
                    'active' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->saveData();
            }
        }
    }

    public function down(): void
    {
        $this->execute('DELETE FROM property_media WHERE category_id IS NOT NULL');
        $this->execute('ALTER TABLE property_media ADD UNIQUE INDEX uq_property_media_position (tenant_id, property_id, collection, position)');
        $this->execute('ALTER TABLE property_media DROP INDEX uq_property_media_slot');
        $this->execute('ALTER TABLE property_media DROP COLUMN category_slot');
        $this->table('property_media')
            ->dropForeignKey(['tenant_id', 'category_id'])
            ->removeColumn('poster_path')
            ->removeColumn('duration_seconds')
            ->removeColumn('category_id')
            ->update();
        $this->table('property_knowledge')->drop()->save();
        $this->table('knowledge_categories')->drop()->save();
    }
}
