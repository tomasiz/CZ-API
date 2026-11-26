<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Guest\GuestAccessService;
use Casamiza\Http\Request\Input;
use Casamiza\Http\Response\JsonResponder;
use Casamiza\Shared\Exception\ForbiddenException;
use Casamiza\Shared\RequestContext;
use Casamiza\Shared\Settings;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class GuestSessionController
{
    public function __construct(
        private GuestAccessService $access,
        private Settings $settings,
        private RequestContext $context,
        private JsonResponder $json,
    ) {}

    /** Échange le jeton d'un lien contre un jeton d'accès court (15 min). Aucun cookie : la guest-app garde le jeton en mémoire. */
    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        // Le lien ne s'ouvre que depuis l'adresse de sa conciergerie : sans `Origin` de ce motif, rien n'est tenté.
        $origin = $request->getHeaderLine('Origin');
        $slug = $origin === '' ? null : $this->settings->guest->slugFromOrigin($origin);
        if ($slug === null) {
            throw new ForbiddenException('forbidden_origin');
        }

        $input = Input::fromBody($request->getParsedBody());
        $input->allowOnly('token');
        $token = $input->string('token', 100);
        $input->assertValid();

        $issued = $this->access->exchange($token, $slug, $this->context->ip() ?? '0.0.0.0');

        return $this->json->data($response, ['accessToken' => $issued->token, 'expiresIn' => $issued->expiresIn]);
    }
}
