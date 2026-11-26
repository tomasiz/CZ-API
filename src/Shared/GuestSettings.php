<?php

declare(strict_types=1);

namespace Casamiza\Shared;

use InvalidArgumentException;

/**
 * Réglages de la guest-app (page publique du voyageur) : adresse d'un tenant, durée de validité d'un lien, durée du
 * jeton d'accès.
 */
final readonly class GuestSettings
{
    /** Libellé DNS valide pour le slug d'un tenant (voir `TenantSlug`). */
    private const SLUG_PATTERN = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

    /**
     * @param string $urlTemplate adresse d'un tenant, avec `{slug}` (ex. `https://{slug}.casamiza.app`), sans chemin ni `/` final
     * @param int $linkGraceDays jours pendant lesquels le lien reste valable après le check-out
     * @param int $accessTtlMinutes durée du jeton d'accès de la session du voyageur
     */
    public function __construct(
        public string $urlTemplate = 'https://{slug}.casamiza.app',
        public int $linkGraceDays = 14,
        public int $accessTtlMinutes = 15,
    ) {
        if (substr_count($urlTemplate, '{slug}') !== 1 || preg_match('#^https?://[^/?\#]+$#', $urlTemplate) !== 1) {
            throw new InvalidArgumentException('GUEST_URL_TEMPLATE doit être une adresse http(s) sans chemin contenant {slug} une seule fois.');
        }
        if ($linkGraceDays < 0 || $accessTtlMinutes < 1) {
            throw new InvalidArgumentException('GUEST_LINK_GRACE_DAYS doit être >= 0 et GUEST_ACCESS_TTL_MINUTES >= 1.');
        }
    }

    /** Adresse de la guest-app d'un tenant (sans `/` final). */
    public function baseUrl(string $slug): string
    {
        return str_replace('{slug}', $slug, $this->urlTemplate);
    }

    /** Lien à envoyer au voyageur. */
    public function linkFor(string $slug, string $token): string
    {
        return $this->baseUrl($slug) . '/r/' . $token;
    }

    /**
     * Slug du tenant désigné par l'origine d'une requête (`Origin`), ou null si elle n'a pas la forme d'une adresse de
     * guest-app. Ne dit rien de l'existence du tenant.
     */
    public function slugFromOrigin(string $origin): ?string
    {
        $pattern = str_replace(preg_quote('{slug}', '#'), '(' . self::SLUG_PATTERN . ')', preg_quote($this->urlTemplate, '#'));

        return preg_match('#^' . $pattern . '$#', $origin, $matches) === 1 ? $matches[1] : null;
    }
}
