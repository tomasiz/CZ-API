<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Guest\GuestClaims;
use Casamiza\Domain\Guest\GuestCoverService;
use Casamiza\Shared\Exception\UnauthorizedException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Photo de couverture du logement du voyageur. Authentifiée : un `<img>` ne porte pas de jeton, la guest-app la lit en `fetch`. */
final readonly class GuestPhotoController
{
    public function __construct(private GuestCoverService $covers) {}

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $claims = $request->getAttribute(GuestClaims::class);
        if (!$claims instanceof GuestClaims) {
            throw new UnauthorizedException();
        }
        $response->getBody()->write($this->covers->cover($claims->reservationId));

        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'image/webp')
            ->withHeader('Cache-Control', 'private, max-age=86400')
            // Même adresse pour toutes les réservations : seul le jeton désigne le logement. Sans Vary, le navigateur
            // réutiliserait la photo d'une réservation pour une autre.
            ->withAddedHeader('Vary', 'Authorization');
    }
}
