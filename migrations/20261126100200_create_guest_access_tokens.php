<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Jetons d'accès de la guest-app : un lien par réservation. `token_hash` (SHA-256) sert à retrouver le jeton quand le voyageur
 * ouvre son lien (avant que le tenant ne soit connu : index unique global) ; `token_encrypted` (libsodium) permet de réécrire
 * le même lien chez Guesty sans en émettre un nouveau. Un seul jeton actif par réservation : colonne générée `active_slot`
 * (1 tant que le jeton n'est pas révoqué, NULL ensuite) dans un index unique, les NULL ne comptant pas.
 */
final class CreateGuestAccessTokens extends AbstractMigration
{
    public function change(): void
    {
        $this->table('guest_access_tokens', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'char', ['limit' => 36, 'null' => false])
            ->addColumn('tenant_id', 'char', ['limit' => 36])
            ->addColumn('reservation_id', 'char', ['limit' => 36])
            ->addColumn('token_hash', 'char', ['limit' => 64])
            ->addColumn('token_encrypted', 'text')
            ->addColumn('revoked_at', 'datetime', ['null' => true])
            ->addColumn('last_used_at', 'datetime', ['null' => true])
            ->addColumn('uses_count', 'integer', ['default' => 0])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['token_hash'], ['unique' => true, 'name' => 'uq_guest_access_tokens_hash'])
            ->addIndex(['tenant_id', 'reservation_id'], ['name' => 'idx_guest_access_tokens_reservation'])
            ->addForeignKey('tenant_id', 'tenants', 'id', ['delete' => 'RESTRICT', 'update' => 'RESTRICT'])
            ->addForeignKey(['tenant_id', 'reservation_id'], 'reservations', ['tenant_id', 'id'], ['delete' => 'CASCADE', 'update' => 'RESTRICT'])
            ->create();

        $this->execute('ALTER TABLE guest_access_tokens ADD COLUMN active_slot TINYINT GENERATED ALWAYS AS (IF(revoked_at IS NULL, 1, NULL)) STORED');
        $this->execute('ALTER TABLE guest_access_tokens ADD UNIQUE INDEX uq_guest_access_tokens_active (tenant_id, reservation_id, active_slot)');
    }
}
