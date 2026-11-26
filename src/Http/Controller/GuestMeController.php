<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Guest\GuestClaims;
use Casamiza\Domain\Guest\GuestStayService;
use Casamiza\Http\Resource\GuestStayResource;
use Casamiza\Http\Response\JsonResponder;
use Casamiza\Shared\Exception\UnauthorizedException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class GuestMeController
{
    public function __construct(private GuestStayService $stays, private JsonResponder $json) {}

    /** Le séjour du voyageur connecté : la réservation vient du jeton, jamais d'un paramètre. */
    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $claims = $request->getAttribute(GuestClaims::class);
        if (!$claims instanceof GuestClaims) {
            throw new UnauthorizedException();
        }

        return $this->json->data($response, GuestStayResource::toArray($this->stays->stay($claims->reservationId)));
    }
}
