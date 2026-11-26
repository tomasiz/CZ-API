<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Identifiant public d'un tenant dans l'adresse de la guest-app (`<slug>.casamiza.app`). Unique, en minuscules.
 *
 * Les tenants existants reçoivent un slug dérivé de leur nom (« Casamea · Conciergerie » donne `casamea-conciergerie`) ;
 * `composer console -- tenant:slug --tenant=<id> --slug=casamea` le corrige ensuite. Le code de dérivation est volontairement
 * écrit ici, indépendamment de `TenantSlug` : une migration déjà jouée ne doit jamais dépendre d'une classe qui évolue.
 */
final class AddSlugToTenants extends AbstractMigration
{
    private const RESERVED = ['app', 'api', 'www', 'mail', 'admin', 'static', 'assets', 'cdn', 'status', 'help', 'support', 'docs', 'blog', 'test', 'demo'];

    public function up(): void
    {
        $this->table('tenants')
            ->addColumn('slug', 'string', ['limit' => 63, 'null' => true, 'after' => 'name'])
            ->update();

        $used = [];
        foreach ($this->fetchAll('SELECT id, name FROM tenants ORDER BY created_at, id') as $row) {
            $slug = $this->derive((string) $row['name'], (string) $row['id']);
            $candidate = $slug;
            for ($i = 2; isset($used[$candidate]); ++$i) {
                $candidate = substr($slug, 0, 60) . '-' . $i;
            }
            $used[$candidate] = true;
            $this->execute(sprintf(
                "UPDATE tenants SET slug = '%s' WHERE id = '%s'",
                $candidate,
                str_replace("'", "''", (string) $row['id']),
            ));
        }

        $this->execute('ALTER TABLE tenants MODIFY slug VARCHAR(63) NOT NULL');
        $this->table('tenants')->addIndex(['slug'], ['unique' => true, 'name' => 'uq_tenants_slug'])->update();
    }

    public function down(): void
    {
        $this->table('tenants')->removeIndexByName('uq_tenants_slug')->removeColumn('slug')->update();
    }

    private function derive(string $name, string $id): string
    {
        $ascii = strtr(mb_strtolower($name), [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u',
            'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae', 'ñ' => 'n',
        ]);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $ascii), '-');
        $slug = rtrim(substr($slug, 0, 60), '-');

        return $slug === '' || strlen($slug) < 2 || in_array($slug, self::RESERVED, true)
            ? 'tenant-' . strtolower(substr(preg_replace('/[^a-z0-9]/i', '', $id) ?? '', 0, 8))
            : $slug;
    }
}
