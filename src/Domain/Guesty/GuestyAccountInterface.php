<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guesty;

/** Ce que le compte Guesty du tenant courant déclare : abonnements webhook et champs personnalisés (lecture seule). */
interface GuestyAccountInterface
{
    /**
     * @return list<GuestyWebhook>
     * @throws \Casamiza\Shared\Exception\ApiException Guesty injoignable, identifiants refusés, limite atteinte…
     */
    public function webhooks(): array;

    /**
     * @return list<GuestyCustomField>
     * @throws \Casamiza\Shared\Exception\ApiException
     */
    public function customFields(): array;

    /**
     * Crée un abonnement webhook (`POST /v1/webhooks`).
     *
     * @param list<string> $events
     * @throws \Casamiza\Shared\Exception\ApiException `webhook_rejected` (adresse ou événement refusé), `integration_*`
     */
    public function createWebhook(string $url, array $events): GuestyWebhook;

    /**
     * Supprime un abonnement (`DELETE /v1/webhooks/{id}`, 204 même s'il n'existe plus).
     *
     * @throws \Casamiza\Shared\Exception\ApiException
     */
    public function deleteWebhook(string $id): void;

    /**
     * Secret de signature Svix d'une adresse d'abonnement (`GET /v1/webhooks-v2/secret?url=`), ou null si la réponse n'en contient
     * aucun que l'on reconnaisse (le champ n'est pas documenté par Guesty).
     *
     * @throws \Casamiza\Shared\Exception\ApiException
     */
    public function webhookSecret(string $url): ?string;
}
