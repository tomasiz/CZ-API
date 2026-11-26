<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Guest\GuestBrandingService;
use Casamiza\Http\Resource\GuestBrandingResource;
use Casamiza\Http\Response\JsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Habillage public d'un tenant (nom, couleurs, logo), lu par la guest-app avant tout échange de jeton. */
final readonly class GuestBrandingController
{
    public function __construct(private GuestBrandingService $branding, private JsonResponder $json) {}

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $result = GuestBrandingResource::toArray($this->branding->forSlug($this->slug($request)));

        // Public et identique pour tous les visiteurs d'un tenant : un court cache évite une requête par page.
        return $this->json->data($response, $result)->withHeader('Cache-Control', 'public, max-age=300');
    }

    public function logo(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $response->getBody()->write($this->branding->logo($this->slug($request)));

        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'image/png')
            ->withHeader('Cache-Control', 'public, max-age=300');
    }

    private function slug(ServerRequestInterface $request): string
    {
        $slug = $request->getQueryParams()['slug'] ?? '';

        return is_string($slug) ? strtolower(trim($slug)) : '';
    }
}
