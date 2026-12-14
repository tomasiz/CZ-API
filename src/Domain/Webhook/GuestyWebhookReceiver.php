<?php

declare(strict_types=1);

namespace Casamiza\Domain\Webhook;

use Casamiza\Domain\Guest\GuestAccessService;
use Casamiza\Domain\Guesty\GuestyLinkPublisherInterface;
use Casamiza\Domain\Guesty\GuestyWebhookService;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Domain\Reservation\ReservationSyncService;
use Casamiza\Domain\Tenant\TenantRepositoryInterface;
use Casamiza\Domain\Tenant\TenantStatus;
use Casamiza\Infrastructure\Security\Encryptor;
use Casamiza\Shared\Exception\ApiException;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\TenantContext;
use Casamiza\Shared\Transaction;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Message `reservation.created.v2` / `reservation.updated.v2` de Guesty.
 *
 * 1. La clé de l'adresse désigne l'abonnement (donc le tenant) ; la signature Svix prouve que Guesty est l'auteur. Clé inconnue ou
 *    signature fausse : même réponse 404 (rien ne dit laquelle des deux a échoué), l'abonnement connu compte le rejet.
 * 2. Le contenu du message n'est **pas** utilisé (léger, parfois en double ou dans le désordre) : seul l'identifiant de la
 *    réservation sert, elle est relue chez Guesty, donc l'ordre et les doublons n'ont aucune importance.
 * 3. Réservation confirmée : enregistrée comme la synchro de nuit le fait, puis son lien guest app est émis et écrit dans
 *    `casamiza_app_url`. Annulée (déjà connue) : archivée et lien révoqué. Pas encore confirmée et inconnue : ignorée.
 * 4. Notre propre écriture du champ déclenche un `updated.v2` dont seul `customFields` a changé : ignoré (pas de boucle).
 *
 * Une erreur de traitement est relancée (500) : Guesty réessaie ; tout est rejouable. Journaux : des codes et des identifiants,
 * jamais la clé, le secret, le lien ni une donnée voyageur.
 */
final readonly class GuestyWebhookReceiver
{
    /** Noms, dans `meta.changedFields`, des champs personnalisés d'une réservation (`legacyCustomFields` : constaté en prod). */
    private const CUSTOM_FIELD_NAMES = ['customFields', 'legacyCustomFields'];

    public function __construct(
        private WebhookEndpointRepositoryInterface $endpoints,
        private SvixSignatureVerifier $verifier,
        private Encryptor $encryptor,
        private ClockInterface $clock,
        private TenantContext $context,
        private TenantRepositoryInterface $tenants,
        private ReservationSyncService $sync,
        private ReservationRepositoryInterface $reservations,
        private GuestAccessService $guestAccess,
        private GuestyLinkPublisherInterface $publisher,
        private Transaction $transaction,
        private LoggerInterface $logger,
    ) {}

    /**
     * @throws NotFoundException `webhook_not_found` (clé inconnue ou signature refusée)
     * @throws ApiException|Throwable le traitement a échoué : Guesty réessaiera
     */
    public function receive(string $key, string $svixId, string $svixTimestamp, string $svixSignature, string $rawBody): WebhookResult
    {
        $endpoint = preg_match('/^[A-Za-z0-9_-]{43}$/', $key) === 1 ? $this->endpoints->findByKeyHash(GuestyWebhookService::hashKey($key)) : null;
        if ($endpoint === null) {
            $this->logger->warning('guesty_webhook_unknown_key');

            throw new NotFoundException('webhook_not_found');
        }
        $log = ['tenant_id' => $endpoint->tenantId, 'endpoint_id' => $endpoint->id, 'svix_id' => self::token($svixId, 80)];

        $rejection = $this->verifier->verify($this->encryptor->decrypt($endpoint->signingSecretEncrypted), $svixId, $svixTimestamp, $rawBody, $svixSignature, $this->clock->now());
        if ($rejection !== null) {
            $this->endpoints->markRejected($endpoint->id, $rejection->value, $this->clock->now());
            $this->logger->warning('guesty_webhook_rejected', $log + ['reason' => $rejection->value]);

            throw new NotFoundException('webhook_not_found');
        }
        $this->endpoints->markReceived($endpoint->id, $this->clock->now());

        $payload = json_decode($rawBody, true);
        $data = is_array($payload) && is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $meta = is_array($payload) && is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
        $reservationId = $data['reservationId'] ?? null;
        $log += [
            'event' => is_array($payload) ? self::token($payload['event'] ?? null, 64) : null,
            'sub_type' => self::token($meta['subType'] ?? null, 64),
            // Noms des champs modifiés (jamais de valeur) : sert à régler la reconnaissance de l'écho de notre écriture.
            'changed_fields' => self::changedFieldNames($meta['changedFields'] ?? null),
            'changed_fields_format' => match (true) {
                !array_key_exists('changedFields', $meta) => null,
                !is_array($meta['changedFields']) => gettype($meta['changedFields']),
                array_is_list($meta['changedFields']) => 'list',
                default => 'map',
            },
        ];
        // Un identifiant Guesty est un ObjectId (24 caractères hexadécimaux) ; autre chose n'est pas un message de réservation.
        if (!is_string($reservationId) || preg_match('/^[0-9a-f]{24}$/i', $reservationId) !== 1) {
            $this->endpoints->markRejected($endpoint->id, WebhookRejection::InvalidPayload->value, $this->clock->now());
            $this->logger->warning('guesty_webhook_rejected', $log + ['reason' => WebhookRejection::InvalidPayload->value]);

            // Signé par Guesty mais inexploitable : le rejouer n'y changerait rien, on répond 2xx.
            return new WebhookResult('ignored_invalid_payload');
        }
        $log['reservation_id'] = $reservationId;

        // Le tenant vient de la clé de l'adresse : posé dès que le message est authentique, il figure dans tous les journaux qui suivent.
        $this->context->set($endpoint->tenantId);
        try {
            $result = $this->process($endpoint, $reservationId, $meta);
            $this->logger->info('guesty_webhook_processed', $log + $result->toArray());

            return $result;
        } catch (Throwable $e) {
            $this->endpoints->markRejected($endpoint->id, WebhookRejection::ProcessingFailed->value, $this->clock->now());
            $this->logger->error('guesty_webhook_failed', $log + ['reason' => $e instanceof ApiException ? $e->errorCode() : $e::class]);

            throw $e;
        } finally {
            $this->context->reset();
        }
    }

    /**
     * Vrai pour l'écho de notre propre écriture de `casamiza_app_url` : seul `customFields` a changé, il n'y a rien à relire.
     * Guesty ne remplit pas toujours `meta.changedFields` (constaté en prod le 14/12/2026 : le message de notre écriture portait
     * `subType = CUSTOM_FIELDS_ALTERED` sans qu'on le reconnaisse par `changedFields`) : à défaut de liste, le `subType` décide.
     * Dès qu'un autre champ figure dans la liste, le message est traité.
     *
     * @param array<array-key, mixed> $meta
     */
    private static function isCustomFieldsEcho(array $meta): bool
    {
        $names = self::changedFieldNames($meta['changedFields'] ?? null);
        if ($names === []) {
            return ($meta['subType'] ?? null) === 'CUSTOM_FIELDS_ALTERED';
        }

        // Constaté en prod le 14/12/2026 : l'écho de notre écriture arrive en `["legacyCustomFields"]` (liste de noms), et non
        // `customFields`. Tout autre nom, y compris un nom illisible, fait traiter le message.
        foreach ($names as $name) {
            if (!in_array($name, self::CUSTOM_FIELD_NAMES, true) && !str_starts_with($name, 'customFields.') && !str_starts_with($name, 'legacyCustomFields.')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Noms des champs modifiés, quelle que soit la forme choisie par Guesty : liste de noms, liste d'objets (`field`, `name` ou
     * `path`) ou objet dont les clés sont les noms. Ce qui n'est pas lisible devient `(type)` ; 20 noms au plus.
     *
     * @return list<string>
     */
    private static function changedFieldNames(mixed $changed): array
    {
        if (!is_array($changed)) {
            return [];
        }
        $names = [];
        foreach ($changed as $key => $item) {
            if (!array_is_list($changed)) {
                $name = (string) $key;
            } elseif (is_string($item)) {
                $name = $item;
            } elseif (is_array($item)) {
                $name = null;
                foreach (['field', 'name', 'path'] as $candidate) {
                    if (is_string($item[$candidate] ?? null)) {
                        $name = $item[$candidate];
                        break;
                    }
                }
                $name ??= '(array)';
            } else {
                $name = '(' . gettype($item) . ')';
            }
            $names[] = self::token($name, 64) ?? '(illisible)';
        }

        return array_slice($names, 0, 20);
    }

    /** @param array<array-key, mixed> $meta */
    private function process(WebhookEndpoint $endpoint, string $guestyId, array $meta): WebhookResult
    {
        if (self::isCustomFieldsEcho($meta)) {
            return new WebhookResult('ignored_custom_fields_only');
        }

        $tenant = $this->tenants->find($endpoint->tenantId);
        if ($tenant === null || $tenant->status !== TenantStatus::Active) {
            return new WebhookResult('ignored_tenant_inactive');
        }

        // Lecture avant toute écriture, comme la synchro.
        $fetched = $this->sync->fetch([$guestyId])[0] ?? null;
        if ($fetched === null) {
            return new WebhookResult('reservation_not_found');
        }
        $existing = $this->reservations->findByGuestyId($guestyId);
        if (!$fetched->confirmed && $existing === null) {
            return new WebhookResult('ignored_not_confirmed');
        }

        $reservation = $this->transaction->run(fn(): ?\Casamiza\Domain\Reservation\Reservation => $this->sync->store([$fetched])[$guestyId] ?? null);
        if ($reservation === null) {
            // Logement pas encore importé : la synchro de nuit s'en chargera.
            return new WebhookResult('property_unknown');
        }

        if ($reservation->isArchived()) {
            return new WebhookResult('reservation_archived', $this->guestAccess->revokeFor($reservation->id) ? 'revoked' : 'none');
        }
        $outcome = $existing === null ? 'reservation_created' : ($reservation->sameAs($existing) ? 'reservation_unchanged' : 'reservation_updated');

        try {
            $link = $this->guestAccess->linkFor($reservation->id);
        } catch (NotFoundException|\Casamiza\Shared\Exception\UnprocessableException) {
            // Séjour propriétaire : pas de lien.
            return new WebhookResult($outcome, 'not_available');
        }

        return new WebhookResult($outcome, $this->publisher->publishGuestAppUrl($guestyId, $link->url)->value);
    }

    /** Valeur courte et sûre à journaliser (identifiants et noms d'événements seulement) ; nulle sinon. */
    private static function token(mixed $value, int $max): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9._:-]{1,' . $max . '}$/', $value) === 1 ? $value : null;
    }
}
