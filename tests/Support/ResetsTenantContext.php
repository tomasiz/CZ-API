<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Psr\Http\Message\ResponseInterface;
use Slim\App;

/**
 * En production chaque requête repart d'un contexte de tenant vide (`RequestIdMiddleware`). Dans les tests, le contexte est
 * partagé avec le test, qui le pose lui-même pour préparer ses données : on le vide donc après chaque requête.
 *
 * À utiliser dans une sous-classe de `AuthTestCase` (qui fournit `$context`).
 */
trait ResetsTenantContext
{
    /**
     * @param App<\Psr\Container\ContainerInterface|null> $app
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $json
     * @param array<string, string> $cookies
     */
    protected function request(App $app, string $method, string $uri, array $headers = [], ?array $json = null, array $cookies = []): ResponseInterface
    {
        try {
            return parent::request($app, $method, $uri, $headers, $json, $cookies);
        } finally {
            $this->context->reset();
        }
    }
}
