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
        $response->getBody()->write($this->steps->step($claims->reservationId, (int) ($args['position'] ?? 0)));

        // Réservée au voyageur (cache privé) et courte : la fenêtre d'accès se referme au départ.
        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'image/webp')
            ->withHeader('Cache-Control', 'private, max-age=3600')
            // Même adresse pour toutes les réservations : le jeton désigne le logement (voir GuestPhotoController).
            ->withAddedHeader('Vary', 'Authorization');
    }
}
