<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Guest\GuestAccessService;
use Casamiza\Http\Response\JsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Lien guest-app d'une réservation, pour l'ouvrir depuis le back-office (administrateurs seulement). */
final readonly class GuestLinkController
{
    public function __construct(
        private GuestAccessService $access,
        private JsonResponder $json,
    ) {}

    /**
     * Le lien actif de la réservation, émis au besoin (relu à l'identique sinon). POST car la première demande crée le jeton.
     * Le lien est un secret : jamais journalisé, jamais mis en cache.
     *
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $link = $this->access->linkFor($args['id']);

        return $this->json->data($response, ['url' => $link->url])
            ->withHeader('Cache-Control', 'no-store');
    }
}
