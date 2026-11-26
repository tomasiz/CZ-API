<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Integration;

use Casamiza\Domain\Property\CoverFetcherInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\StreamInterface;

/**
 * Télécharge la photo d'un logement et la réduit (GD) à {@see self::WIDTH} px de large, en WebP.
 *
 * L'adresse vient de Guesty mais reste une entrée non fiable : **https seulement, hôte `*.guesty.com` seulement**, aucune
 * redirection suivie, taille du fichier et de l'image plafonnées (une image de quelques Ko peut décompresser en gigaoctets).
 */
final readonly class GuestyCoverFetcher implements CoverFetcherInterface
{
    public const WIDTH = 960;
    private const MAX_BYTES = 15_000_000;
    private const MAX_PIXELS = 50_000_000;
    private const QUALITY = 80;

    public function __construct(private ClientInterface $http) {}

    public function fetch(string $url): ?string
    {
        if (!self::allowed($url)) {
            return null;
        }

        try {
            $response = $this->http->request('GET', $url, [
                'http_errors' => false,
                'allow_redirects' => false,
                'timeout' => 20,
                'stream' => true,
                'headers' => ['Accept' => 'image/jpeg,image/png,image/webp'],
            ]);
        } catch (GuzzleException) {
            return null;
        }
        if ($response->getStatusCode() !== 200) {
            return null;
        }
        $bytes = self::read($response->getBody());

        return $bytes === null ? null : self::reduce($bytes);
    }

    private static function allowed(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['port'])) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');

        return $host === 'guesty.com' || str_ends_with($host, '.guesty.com');
    }

    /** Lit au plus {@see self::MAX_BYTES} octets : au-delà, la photo est refusée. */
    private static function read(StreamInterface $body): ?string
    {
        $content = '';
        while (!$body->eof()) {
            $content .= $body->read(65_536);
            if (strlen($content) > self::MAX_BYTES) {
                return null;
            }
        }

        return $content === '' ? null : $content;
    }

    private static function reduce(string $bytes): ?string
    {
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }
        if (!in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return null;
        }
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }

        $width = min(self::WIDTH, $size[0]);
        $height = max(1, (int) round($size[1] * $width / $size[0]));
        $target = imagecreatetruecolor($width, $height);
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);

        ob_start();
        $ok = imagewebp($target, null, self::QUALITY);
        $webp = ob_get_clean();

        return $ok && is_string($webp) && $webp !== '' ? $webp : null;
    }
}
