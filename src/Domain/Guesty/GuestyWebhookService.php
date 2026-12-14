<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guesty;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Audit\AuditLogInterface;
use Casamiza\Domain\Webhook\WebhookEndpoint;
use Casamiza\Domain\Webhook\WebhookEndpointRepositoryInterface;
use Casamiza\Infrastructure\Security\Encryptor;
use Casamiza\Shared\Exception\ApiException;
use Casamiza\Shared\Exception\ConflictException;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Exception\ServiceUnavailableException;
use Casamiza\Shared\Exception\UnprocessableException;
use Casamiza\Shared\Settings;
use Casamiza\Shared\TenantContext;
use Casamiza\Shared\Transaction;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Abonnement de Casamiza aux webhooks Guesty : un par tenant. L'adresse porte une clé aléatoire (`/v1/webhooks/guesty/<clé>`) dont
 * seul le hash est conservé ; le secret de signature Svix est chiffré. Aucun abonnement n'est laissé chez Guesty s'il n'a pas pu
 * être enregistré ici avec son secret (on ne saurait pas vérifier ses messages).
 */
final readonly class GuestyWebhookService
{
    public const PROVIDER = 'guesty';
    public const PATH_PREFIX = '/v1/webhooks/guesty/';

    /** Événements réservation v2 (les anciens `reservation.new` / `reservation.updated` sont retirés le 01/03/2027). */
    public const EVENTS = ['reservation.created.v2', 'reservation.updated.v2'];

    public function __construct(
        private GuestyAccountInterface $guesty,
        private WebhookEndpointRepositoryInterface $endpoints,
        private Encryptor $encryptor,
        private TenantContext $context,
        private ClockInterface $clock,
        private Transaction $transaction,
        private AuditLogInterface $audit,
        private Settings $settings,
        private LoggerInterface $logger,
    ) {}

    /**
     * Crée l'abonnement chez Guesty puis l'enregistre.
     *
     * @throws UnprocessableException `public_url_unavailable` (adresse publique de l'API absente ou pas en HTTPS public), `webhook_rejected`
     * @throws ConflictException `webhook_already_active`
     * @throws ServiceUnavailableException `webhook_secret_unavailable` (rien n'est conservé chez Guesty)
     * @throws ApiException accès à Guesty refusé ou impossible
     */
    public function activate(): WebhookEndpoint
    {
        $tenantId = $this->context->id();
        if (!$this->settings->hasPublicUrl()) {
            throw new UnprocessableException('public_url_unavailable');
        }
        if ($this->endpoints->findForTenant($tenantId, self::PROVIDER) !== null) {
            throw new ConflictException('webhook_already_active');
        }

        $key = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $url = $this->settings->publicUrl . self::PATH_PREFIX . $key;
        $created = $this->guesty->createWebhook($url, self::EVENTS);

        try {
            $secret = $this->guesty->webhookSecret($url) ?? throw new ServiceUnavailableException('webhook_secret_unavailable');
            $endpoint = new WebhookEndpoint(
                id: Uuid::uuid7()->toString(),
                tenantId: $tenantId,
                provider: self::PROVIDER,
                keyHash: self::hashKey($key),
                providerWebhookId: $created->id,
                signingSecretEncrypted: $this->encryptor->encrypt($secret),
                events: self::EVENTS,
                createdAt: $this->clock->now(),
            );
            $this->transaction->run(function () use ($endpoint): void {
                $this->endpoints->add($endpoint);
                $this->audit->record(AuditAction::WebhookActivated, 'webhook', $endpoint->providerWebhookId, null, ['events' => $endpoint->events]);
            });
        } catch (Throwable $e) {
            $this->logger->error('guesty_webhook_activation_failed', ['tenant_id' => $tenantId, 'webhook_id' => $created->id, 'reason' => $e instanceof ApiException ? $e->errorCode() : $e::class]);
            $this->removeFromGuesty($created->id);

            throw $e;
        }
        $this->logger->info('guesty_webhook_activated', ['tenant_id' => $tenantId, 'webhook_id' => $created->id]);

        return $endpoint;
    }

    /**
     * Supprime l'abonnement de Casamiza chez Guesty puis ici. Seul l'abonnement créé par Casamiza peut l'être (pas ceux d'un autre outil
     * du même compte).
     *
     * @throws NotFoundException `webhook_not_found`
     * @throws ApiException
     */
    public function deactivate(string $guestyWebhookId): void
    {
        $tenantId = $this->context->id();
        $endpoint = $this->endpoints->findForTenant($tenantId, self::PROVIDER);
        if ($endpoint === null || $endpoint->providerWebhookId !== $guestyWebhookId) {
            throw new NotFoundException('webhook_not_found');
        }

        // Guesty répond 204 même si l'abonnement n'existe plus : on peut donc toujours nettoyer une ligne orpheline.
        $this->guesty->deleteWebhook($guestyWebhookId);
        $this->transaction->run(function () use ($endpoint): void {
            $this->endpoints->remove($endpoint->tenantId, $endpoint->id);
            $this->audit->record(AuditAction::WebhookDeactivated, 'webhook', $endpoint->providerWebhookId);
        });
        $this->logger->info('guesty_webhook_deactivated', ['tenant_id' => $tenantId, 'webhook_id' => $guestyWebhookId]);
    }

    public static function hashKey(string $key): string
    {
        return hash('sha256', $key);
    }

    private function removeFromGuesty(string $webhookId): void
    {
        try {
            $this->guesty->deleteWebhook($webhookId);
        } catch (ApiException $e) {
            // À signaler : un abonnement orphelin chez Guesty enverrait des messages à une adresse sans ligne ici.
            $this->logger->error('guesty_webhook_cleanup_failed', ['webhook_id' => $webhookId, 'reason' => $e->errorCode()]);
        }
    }
}
