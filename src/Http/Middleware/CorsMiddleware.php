<?php

declare(strict_types=1);

namespace Casamiza\Http\Middleware;

use Casamiza\Shared\Settings;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * CORS. Deux régimes, jamais de `*` :
 * - API d'administration : une seule origine autorisée (le front), cookies inclus ;
 * - `/v1/guest/*` : l'adresse d'un tenant existant (`<slug>.casamiza.app`), **sans cookies** (jeton Bearer).
 * Une origine ne sert jamais l'autre régime : le front d'administration ne peut pas appeler la guest-app, et inversement.
 */
final readonly class CorsMiddleware implements MiddlewareInterface
{
    private const METHODS = 'GET, POST, PUT, PATCH, DELETE, OPTIONS';
    private const HEADERS = 'Authorization, Content-Type';
    private const GUEST_HEADERS = 'Authorization, Content-Type, Accept-Language';

    public function __construct(
        private Settings $settings,
        private ResponseFactoryInterface $responses,
        private GuestOrigins $guestOrigins,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $origin = $request->getHeaderLine('Origin');
        $guest = $this->isGuestRoute($request->getUri()->getPath());
        $allowed = $origin !== '' && ($guest ? $this->guestOrigins->allows($origin) : $origin === $this->settings->corsOrigin);

        $isPreflight = $request->getMethod() === 'OPTIONS'
            && $origin !== ''
            && $request->hasHeader('Access-Control-Request-Method');

        $response = $isPreflight
            ? $this->responses->createResponse(204)
                ->withHeader('Access-Control-Max-Age', '600')
            : $handler->handle($request);

        $response = $response->withAddedHeader('Vary', 'Origin');

        if (!$allowed) {
            return $response;
        }

        $response = $response
            ->withHeader('Access-Control-Allow-Origin', $origin)
            ->withHeader('Access-Control-Expose-Headers', 'X-Request-Id');
        if (!$guest) {
            $response = $response->withHeader('Access-Control-Allow-Credentials', 'true');
        }

        if ($isPreflight) {
            $response = $response
                ->withHeader('Access-Control-Allow-Methods', self::METHODS)
                ->withHeader('Access-Control-Allow-Headers', $guest ? self::GUEST_HEADERS : self::HEADERS);
        }

        return $response;
    }

    private function isGuestRoute(string $path): bool
    {
        return $path === '/v1/guest' || str_starts_with($path, '/v1/guest/');
    }
}
