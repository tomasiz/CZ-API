<?php

declare(strict_types=1);

namespace Casamiza\Domain\Payment;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Audit\AuditLogInterface;
use Casamiza\Domain\Integration\IntegrationService;
use Casamiza\Domain\Tenant\TenantRepositoryInterface;
use Casamiza\Shared\Exception\ApiException;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Exception\UnprocessableException;
use Casamiza\Shared\Settings;
use Casamiza\Shared\TenantContext;

/**
 * Ce qui reste à faire une fois les clés Stripe enregistrées : l'adresse du webhook à déclarer chez Stripe et le domaine de
 * la guest-app à enregistrer pour Apple Pay, Google Pay et Link.
 */
final readonly class StripeSetupService
{
    private const PROVIDER = 'stripe';

    /** Chemin du webhook ; le segment qui suit désigne le tenant, la signature Stripe authentifie le message. */
    public const WEBHOOK_PATH = '/v1/webhooks/stripe/';

    /** Événements à cocher dans l'endpoint Stripe. */
    public const WEBHOOK_EVENTS = [
        'checkout.session.completed',
        'checkout.session.expired',
        'refund.created',
        'refund.updated',
        'refund.failed',
    ];

    public function __construct(
        private IntegrationService $integrations,
        private PaymentDomainGatewayInterface $domains,
        private TenantRepositoryInterface $tenants,
        private TenantContext $context,
        private Settings $settings,
        private AuditLogInterface $audit,
    ) {}

    /**
     * Aucun secret dans la réponse. L'état du domaine est lu en direct chez Stripe ; un échec est rapporté dans
     * `domain.error` sans faire échouer le reste.
     *
     * @return array{mode: string|null, webhook: array{url: string, events: list<string>, reachable: bool, secretConfigured: bool}, domain: array{name: string, registrable: bool, status: array{enabled: bool, applePay: string, googlePay: string, link: string}|null, error: string|null}}
     * @throws NotFoundException `integration_not_configured`
     */
    public function setup(): array
    {
        $secretKey = $this->integrations->values(self::PROVIDER)['secretKey'] ?? '';
        $name = $this->domainName();
        $registrable = self::isRegistrable($name);

        $status = null;
        $error = null;
        if ($registrable) {
            try {
                $domain = $this->domains->find($secretKey, $name);
                $status = $domain === null ? null : self::status($domain);
            } catch (ApiException $e) {
                $error = $e->errorCode();
            }
        }

        return [
            'mode' => StripeKeys::mode($secretKey),
            'webhook' => [
                'url' => $this->settings->publicUrl === '' ? '' : $this->settings->publicUrl . self::WEBHOOK_PATH . $this->context->id(),
                'events' => self::WEBHOOK_EVENTS,
                'reachable' => $this->settings->hasPublicUrl(),
                'secretConfigured' => $this->integrations->hasSecret(self::PROVIDER, 'webhookSecret'),
            ],
            'domain' => ['name' => $name, 'registrable' => $registrable, 'status' => $status, 'error' => $error],
        ];
    }

    /**
     * Enregistre le domaine de la guest-app chez Stripe, ou redemande sa vérification s'il y est déjà.
     *
     * @return array{enabled: bool, applePay: string, googlePay: string, link: string}
     * @throws NotFoundException `integration_not_configured`
     * @throws UnprocessableException `domain_not_registrable`, `domain_rejected`
     */
    public function registerDomain(): array
    {
        $secretKey = $this->integrations->values(self::PROVIDER)['secretKey'] ?? '';
        $name = $this->domainName();
        if (!self::isRegistrable($name)) {
            throw new UnprocessableException('domain_not_registrable');
        }

        $existing = $this->domains->find($secretKey, $name);
        $domain = $existing === null
            ? $this->domains->create($secretKey, $name)
            : $this->domains->revalidate($secretKey, $existing);

        $this->audit->record(AuditAction::PaymentDomainRegistered, 'integration', self::PROVIDER, $name, ['domain' => $name]);

        return self::status($domain);
    }

    private function domainName(): string
    {
        $tenant = $this->tenants->find($this->context->id()) ?? throw new NotFoundException('tenant_not_found');
        $host = parse_url($this->settings->guest->baseUrl($tenant->slug), PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    /** Stripe refuse une adresse locale. */
    private static function isRegistrable(string $host): bool
    {
        return str_contains($host, '.')
            && !str_ends_with($host, '.localhost')
            && !str_ends_with($host, '.local')
            && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    /** @return array{enabled: bool, applePay: string, googlePay: string, link: string} */
    private static function status(PaymentDomain $domain): array
    {
        return [
            'enabled' => $domain->enabled,
            'applePay' => $domain->applePay,
            'googlePay' => $domain->googlePay,
            'link' => $domain->link,
        ];
    }
}
