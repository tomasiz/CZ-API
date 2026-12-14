<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guesty;

use Casamiza\Domain\Webhook\WebhookEndpointRepositoryInterface;
use Casamiza\Shared\Settings;
use Casamiza\Shared\TenantContext;

/**
 * Ce que le panneau de réglages Guesty montre aux administrateurs : abonnements webhook et champs personnalisés du compte,
 * en direct (rien n'est conservé). Lecture seule.
 */
final readonly class GuestySettingsService
{
    /** Chemin des abonnements de Casamiza ; la clé qui suit fait partie de l'authentification de l'URL, elle n'est jamais montrée. */
    public const OWN_WEBHOOK_PREFIX = GuestyWebhookService::PATH_PREFIX;

    /**
     * Champs dont Casamiza a besoin, par nom normalisé (`GuestySettingsService::normalize`) : [objet, code d'usage, obligatoire].
     * Les codes sont traduits par le front.
     */
    private const USED_FIELDS = [
        'cout_mnage' => ['listing', 'cleaning_cost', true],
        'cout_menage' => ['listing', 'cleaning_cost', true],
        'cout_linge' => ['listing', 'linen_cost', true],
        'casamiza_app_url' => ['reservation', 'guest_app_url', true],
        'machine_cafe' => ['listing', 'coffee_machine', false],
        'machinecafe' => ['listing', 'coffee_machine', false],
    ];

    public function __construct(
        private GuestyAccountInterface $guesty,
        private WebhookEndpointRepositoryInterface $endpoints,
        private TenantContext $context,
        private Settings $settings,
    ) {}

    /**
     * Abonnements du compte et état de celui de Casamiza. L'adresse est réduite à l'hôte et au chemin (ni identifiants, ni
     * paramètres, qui peuvent porter un secret) ; pour un abonnement de Casamiza, la clé du chemin est masquée.
     *
     * `activation` dit ce que fait le bouton « Activer » : `available`, `already_active` ou `public_url_unavailable`. `endpoint` est
     * notre abonnement connu ici (nul s'il n'y en a pas) : `listed` faux = Guesty ne le liste plus (supprimé, désactivé).
     *
     * @return array{items: list<array{id: string, url: string, events: list<string>, own: bool}>, activation: string, endpoint: array<string, mixed>|null}
     * @throws \Casamiza\Shared\Exception\ApiException
     */
    public function webhooks(): array
    {
        $endpoint = $this->endpoints->findForTenant($this->context->id(), GuestyWebhookService::PROVIDER);
        $items = [];
        $listed = false;
        foreach ($this->guesty->webhooks() as $webhook) {
            $parts = parse_url($webhook->url);
            $path = is_array($parts) ? ($parts['path'] ?? '') : '';
            $own = ($endpoint !== null && $endpoint->providerWebhookId === $webhook->id) || str_starts_with($path, self::OWN_WEBHOOK_PREFIX);
            $listed = $listed || ($endpoint !== null && $endpoint->providerWebhookId === $webhook->id);
            if (str_starts_with($path, self::OWN_WEBHOOK_PREFIX)) {
                $path = self::OWN_WEBHOOK_PREFIX . '••••';
            }
            $host = is_array($parts) ? ($parts['host'] ?? '') : '';
            $port = is_array($parts) && isset($parts['port']) ? ':' . $parts['port'] : '';
            $scheme = is_array($parts) ? ($parts['scheme'] ?? 'https') : 'https';

            $items[] = [
                'id' => $webhook->id,
                'url' => $host === '' ? '' : $scheme . '://' . $host . $port . $path,
                'events' => $webhook->events,
                'own' => $own,
            ];
        }

        return [
            'items' => $items,
            'activation' => $endpoint !== null ? 'already_active' : ($this->settings->hasPublicUrl() ? 'available' : 'public_url_unavailable'),
            'endpoint' => $endpoint === null ? null : [
                'id' => $endpoint->providerWebhookId,
                'listed' => $listed,
                'lastReceivedAt' => $endpoint->lastReceivedAt?->format(\DateTimeInterface::ATOM),
                'rejectedCount' => $endpoint->rejectedCount,
                'lastRejectionCode' => $endpoint->lastRejectionCode,
                'lastRejectedAt' => $endpoint->lastRejectedAt?->format(\DateTimeInterface::ATOM),
            ],
        ];
    }

    /**
     * Champs personnalisés du compte, ceux dont Casamiza se sert étant repérés (`usedFor`), et la liste de ceux qui manquent
     * (`missing`, codes d'usage).
     *
     * @return array{fields: list<array{fieldId: string, key: string, object: string, type: string, usedFor: string|null}>, missing: list<string>}
     * @throws \Casamiza\Shared\Exception\ApiException
     */
    public function customFields(): array
    {
        $fields = [];
        $found = [];
        foreach ($this->guesty->customFields() as $field) {
            $usedFor = null;
            foreach ([$field->key, $field->displayName] as $name) {
                $use = self::USED_FIELDS[self::normalize($name)] ?? null;
                if ($use !== null && $use[0] === $field->object) {
                    $usedFor = $use[1];
                    $found[$use[1]] = true;
                    break;
                }
            }
            $fields[] = [
                'fieldId' => $field->fieldId,
                'key' => $field->key,
                'object' => $field->object,
                'type' => $field->type,
                'usedFor' => $usedFor,
            ];
        }

        $missing = [];
        foreach (self::USED_FIELDS as $use) {
            if ($use[2] && !isset($found[$use[1]]) && !in_array($use[1], $missing, true)) {
                $missing[] = $use[1];
            }
        }

        return ['fields' => $fields, 'missing' => $missing];
    }

    /** « cout_ménage » et « cout_mnage » (nom interne sans accent) se ramènent à la même forme : minuscules, lettres et « _ » seulement. */
    private static function normalize(string $name): string
    {
        return (string) preg_replace('/[^a-z_]/', '', strtolower($name));
    }
}
