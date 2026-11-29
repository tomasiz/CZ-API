<?php

declare(strict_types=1);

namespace Casamiza\Http\Response;

use Casamiza\Domain\Knowledge\StoredMedia;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Stream;

/**
 * Sert les octets d'un média, avec `Range` pour les vidéos (un lecteur ne télécharge pas tout le fichier, et Safari exige les
 * réponses 206). Partagé par l'administration et la guest-app : le contrôle d'accès se fait avant, dans le service.
 */
final class MediaResponder
{
    /** Taille d'un morceau de vidéo servi pour une requête `Range` sans borne de fin. */
    private const RANGE_CHUNK = 8 * 1024 * 1024;

    /**
     * @param resource $stream flux déjà ouvert du fichier (fermé ici si la plage est refusée)
     */
    public static function respond(
        ServerRequestInterface $request,
        ResponseInterface $response,
        StoredMedia $file,
        $stream,
        string $cacheControl,
    ): ResponseInterface {
        $response = $response
            ->withHeader('Content-Type', $file->mime)
            ->withHeader('Accept-Ranges', 'bytes')
            ->withHeader('Cache-Control', $cacheControl);

        $range = self::range($request->getHeaderLine('Range'), $file);
        if ($range === false) {
            fclose($stream);

            return $response->withStatus(416)->withHeader('Content-Range', 'bytes */' . $file->size);
        }
        if ($range === null) {
            return $response->withStatus(200)->withHeader('Content-Length', (string) $file->size)->withBody(new Stream($stream));
        }

        [$start, $end] = $range;
        $length = $end - $start + 1;
        $slice = fopen('php://temp', 'r+b');
        if ($slice === false) {
            fclose($stream);

            return $response->withStatus(416);
        }
        stream_copy_to_stream($stream, $slice, $length, $start);
        fclose($stream);
        rewind($slice);

        return $response
            ->withStatus(206)
            ->withHeader('Content-Range', sprintf('bytes %d-%d/%d', $start, $end, $file->size))
            ->withHeader('Content-Length', (string) $length)
            ->withBody(new Stream($slice));
    }

    /**
     * @return array{int, int}|false|null `null` sans en-tête `Range`, `false` si la plage est hors du fichier, sinon (début, fin)
     */
    private static function range(string $header, StoredMedia $file): array|false|null
    {
        if ($header === '') {
            return null;
        }
        if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return false;
        }
        if ($m[1] === '') {
            // « les N derniers octets »
            $start = max(0, $file->size - (int) $m[2]);
            $end = $file->size - 1;
        } else {
            $start = (int) $m[1];
            $end = $m[2] === '' ? min($file->size - 1, $start + self::RANGE_CHUNK - 1) : min((int) $m[2], $file->size - 1);
        }

        return $start > $end || $start >= $file->size ? false : [$start, $end];
    }
}
