<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Guest\GuestClaims;
use Casamiza\Domain\Guest\GuestGuideService;
use Casamiza\Http\Resource\GuestGuideResource;
use Casamiza\Http\Response\JsonResponder;
use Casamiza\Shared\Exception\UnauthorizedException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Livret d'accueil du logement du voyageur. La réservation vient du jeton, jamais d'un paramètre. */
final readonly class GuestGuideController
{
    public function __construct(private GuestGuideService $guides, private JsonResponder $json) {}

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $claims = $request->getAttribute(GuestClaims::class);
        if (!$claims instanceof GuestClaims) {
            throw new UnauthorizedException();
        }

        // Contient des codes d'accès quand la fenêtre est ouverte : jamais mis en cache (ni par le navigateur, ni par un relais).
        return $this->json->data($response, GuestGuideResource::toArray($this->guides->guide($claims->reservationId)))
            ->withHeader('Cache-Control', 'no-store');
    }
}
