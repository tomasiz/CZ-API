<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Guesty\GuestySettingsService;
use Casamiza\Domain\Guesty\GuestyWebhookService;
use Casamiza\Http\Response\JsonResponder;
use Casamiza\Shared\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Panneau de réglages Guesty (administrateurs seulement) : lecture en direct du compte, activation du webhook de Casamiza. */
final readonly class GuestySettingsController
{
    public function __construct(
        private GuestySettingsService $settings,
        private GuestyWebhookService $webhooks,
        private JsonResponder $json,
    ) {}

    public function webhooks(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->json->data($response, $this->settings->webhooks())->withHeader('Cache-Control', 'no-store');
    }

    public function activateWebhook(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $endpoint = $this->webhooks->activate();

        return $this->json->data($response, ['id' => $endpoint->providerWebhookId, 'events' => $endpoint->events], 201)
            ->withHeader('Cache-Control', 'no-store');
    }

    /** @param array<string, string> $args */
    public function deactivateWebhook(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = $args['id'] ?? '';
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1) {
            throw new NotFoundException('webhook_not_found');
        }
        $this->webhooks->deactivate($id);

        return $this->json->noContent($response);
    }

    public function customFields(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->json->data($response, $this->settings->customFields())->withHeader('Cache-Control', 'no-store');
    }
}
