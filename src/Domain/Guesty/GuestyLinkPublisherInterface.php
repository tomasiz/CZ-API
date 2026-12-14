<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guesty;

/** Écrit le lien guest app d'une réservation dans son champ personnalisé `casamiza_app_url` chez Guesty (le message automatique l'envoie). */
interface GuestyLinkPublisherInterface
{
    /**
     * Lit le champ avant d'écrire : un lien déjà présent n'est pas réécrit (pas de `reservation.updated.v2` inutile).
     * L'adresse est un secret : ne jamais la journaliser.
     *
     * @throws \Casamiza\Shared\Exception\ApiException accès à Guesty refusé ou impossible
     */
    public function publishGuestAppUrl(string $guestyReservationId, string $url): LinkPublication;
}
