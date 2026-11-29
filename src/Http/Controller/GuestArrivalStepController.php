<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Guest\GuestArrivalStepService;
use Casamiza\Domain\Guest\GuestClaims;
use Casamiza\Shared\Exception\UnauthorizedException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Photo d'une étape du chemin d'arrivée. Authentifiée : un `<img>` ne porte pas de jeton, la guest-app la lit en `fetch`.
 * La réservation vient du jeton, jamais d'un paramètre ; seul le numéro d'étape est dans l'adresse.
 */
final readonly class GuestArrivalStepController
{
    public function __construct(private GuestArrivalStepService $steps) {}

    /** @param array<string, string> $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $claims = $request->getAttribute(GuestClaims::class);
        if (!$claims instanceof GuestClaims) {
            throw new UnauthorizedException();
        }
        $image = $this->steps->step($claims->reservationId, (int) ($args['position'] ?? 0));

        // Réservée au voyageur (cache privé), revalidée à chaque lecture : une photo modifiée ou réordonnée par l'équipe
        // se voit tout de suite (même adresse « étape N »), et un 304 évite de retélécharger l'image inchangée.
        $etag = '"' . sha1($image) . '"';
        $response = $response
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', 'private, no-cache')
            // Même adresse pour toutes les réservations : le jeton désigne le logement (voir GuestPhotoController).
            ->withAddedHeader('Vary', 'Authorization');
        if ($request->getHeaderLine('If-None-Match') === $etag) {
            return $response->withStatus(304);
        }
        $response->getBody()->write($image);

        return $response->withStatus(200)->withHeader('Content-Type', 'image/webp');
    }
}
