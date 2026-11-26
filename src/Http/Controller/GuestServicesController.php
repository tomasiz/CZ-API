<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Guest\GuestCatalogueService;
use Casamiza\Domain\Guest\GuestClaims;
use Casamiza\Domain\Service\Locales;
use Casamiza\Http\Resource\GuestServiceResource;
use Casamiza\Http\Response\JsonResponder;
use Casamiza\Shared\Exception\UnauthorizedException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class GuestServicesController
{
    public function __construct(private GuestCatalogueService $catalogue, private JsonResponder $json) {}

    /** Les services proposés pour le séjour du voyageur : la réservation vient du jeton, la langue de `Accept-Language`. */
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $claims = $request->getAttribute(GuestClaims::class);
        if (!$claims instanceof GuestClaims) {
            throw new UnauthorizedException();
        }
        $locale = Locales::negotiate($request->getHeaderLine('Accept-Language'));
        $offers = $this->catalogue->forReservation($claims->reservationId, $locale);

        // Pas de `Content-Language` : un texte non traduit retombe sur le français, la langue de la réponse peut donc être mixte.
        return $this->json->data($response, array_map(GuestServiceResource::toArray(...), $offers))
            ->withAddedHeader('Vary', 'Accept-Language');
    }
}
