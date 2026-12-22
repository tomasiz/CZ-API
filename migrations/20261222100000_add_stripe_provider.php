<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** Stripe (paiements des voyageurs, compte de la conciergerie) rejoint les services tiers configurables. */
final class AddStripeProvider extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("ALTER TABLE integrations MODIFY provider ENUM('guesty','mailersend','pennylane','stripe') NOT NULL");
    }

    public function down(): void
    {
        $this->execute("DELETE FROM integrations WHERE provider = 'stripe'");
        $this->execute("ALTER TABLE integrations MODIFY provider ENUM('guesty','mailersend','pennylane') NOT NULL");
    }
}
