<?php

declare(strict_types=1);

namespace Casamiza\Domain\Tenant;

use Casamiza\Shared\Exception\ValidationException;

/**
 * Identifiant public d'un tenant dans l'adresse de la guest-app (`<slug>.casamiza.app`) : un libellé DNS en minuscules
 * (lettres, chiffres, tirets, 2 à 63 caractères, sans tiret en bordure). Les noms que Casamiza utilise lui-même sont réservés.
 */
final class TenantSlug
{
    /** Noms de sous-domaines qui ne peuvent désigner aucun tenant. */
    public const RESERVED = ['app', 'api', 'www', 'mail', 'admin', 'static', 'assets', 'cdn', 'status', 'help', 'support', 'docs', 'blog', 'test', 'demo'];

    private const PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    public static function isValid(string $slug): bool
    {
        return strlen($slug) >= 2 && preg_match(self::PATTERN, $slug) === 1 && !in_array($slug, self::RESERVED, true);
    }

    /** @throws ValidationException `slug` : `invalid_format` ou `reserved` */
    public static function assertValid(string $slug): void
    {
        if (in_array($slug, self::RESERVED, true)) {
            throw new ValidationException(['slug' => ['reserved']]);
        }
        if (strlen($slug) < 2 || preg_match(self::PATTERN, $slug) !== 1) {
            throw new ValidationException(['slug' => ['invalid_format']]);
        }
    }

    /** Propose un slug à partir d'un nom (accents retirés, tout le reste devient un tiret) ; vide si rien d'exploitable. */
    public static function suggest(string $name): string
    {
        $ascii = strtr(mb_strtolower($name), [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u',
            'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae', 'ñ' => 'n',
        ]);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $ascii), '-');

        return rtrim(substr($slug, 0, 60), '-');
    }
}
