<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Payment\StripeSetupService;
use Casamiza\Http\Response\JsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class StripeSettingsController
{
    public function __construct(
        private StripeSetupService $stripe,
        private JsonResponder $json,
    ) {}

    public function setup(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->json->data($response->withHeader('Cache-Control', 'no-store'), $this->stripe->setup());
    }

    public function registerDomain(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->json->data($response, $this->stripe->registerDomain());
    }
}
