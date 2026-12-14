<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Abonnements webhook de Casamiza chez un tiers (Guesty). Un abonnement par (tenant, fournisseur).
 *
 * `key_hash` (SHA-256 de la clé aléatoire qui termine l'adresse `/v1/webhooks/guesty/<clé>`) sert à retrouver la ligne, donc le
 * tenant, quand un message arrive : index unique global. La clé elle-même n'est **jamais** stockée, elle n'existe que dans l'adresse
 * envoyée au tiers. `signing_secret_encrypted` (libsodium) est le secret de signature Svix, nécessaire pour vérifier chaque message.
 * `last_received_at`, `rejected_count`, `last_rejection_code` et `last_rejected_at` servent à diagnostiquer un abonnement qui ne marche pas.
 */
final class CreateWebhookEndpoints extends AbstractMigration
{
    public function change(): void
    {
        $this->table('webhook_endpoints', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('provider', 'string', ['limit' => 32])
            ->addColumn('key_hash', 'char', ['limit' => 64])
            ->addColumn('provider_webhook_id', 'string', ['limit' => 64])
            ->addColumn('signing_secret_encrypted', 'text')
            ->addColumn('events', 'json')
            ->addColumn('last_received_at', 'datetime', ['null' => true])
            ->addColumn('rejected_count', 'integer', ['default' => 0])
            ->addColumn('last_rejection_code', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('last_rejected_at', 'datetime', ['null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['key_hash'], ['unique' => true, 'name' => 'uq_webhook_endpoints_key_hash'])
            ->addIndex(['tenant_id', 'provider'], ['unique' => true, 'name' => 'uq_webhook_endpoints_tenant_provider'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'CASCADE', 'update' => 'RESTRICT'])
            ->create();
    }
}
