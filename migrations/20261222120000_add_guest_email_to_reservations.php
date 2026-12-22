<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** E-mail du voyageur lu dans Guesty : préremplit l'écran de paiement de la guest-app. Vide quand Guesty n'en a pas. */
final class AddGuestEmailToReservations extends AbstractMigration
{
    public function change(): void
    {
        $this->table('reservations')
            ->addColumn('guest_email', 'string', ['limit' => 254, 'default' => '', 'after' => 'guest'])
            ->update();
    }
}
