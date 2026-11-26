<?php

declare(strict_types=1);

namespace Casamiza\Http\Middleware;

use Casamiza\Domain\Guest\GuestClaims;
use Casamiza\Infrastructure\Security\JwtService;
use Casamiza\Shared\Exception\UnauthorizedException;
use Casamiza\Shared\TenantContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Vérifie le jeton d'accès d'un voyageur (audience `casamiza-guest`) et fixe le tenant de la requête à partir de son claim
 * `tid`. Un jeton d'administration n'est pas accepté ici, et un jeton de voyageur n'ouvre aucune route d'administration.
 */
final readonly class GuestAuthMiddleware implements MiddlewareInterface
{
    public function __construct(private JwtService $jwt, private TenantContext $tenant) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!preg_match('/^Bearer (\S+)$/', $request->getHeaderLine('Authorization'), $matches)) {
            throw new UnauthorizedException('unauthenticated');
        }

        $claims = $this->jwt->parseGuest($matches[1]);
        $this->tenant->set($claims->tenantId);

        return $handler->handle($request->withAttribute(GuestClaims::class, $claims));
    }
}
