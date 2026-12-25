<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Auth\AccessClaims;
use Casamiza\Domain\Integration\IntegrationService;
use Casamiza\Domain\Order\SaleChanges;
use Casamiza\Domain\Order\SaleService;
use Casamiza\Domain\Order\SaleStatus;
use Casamiza\Domain\Order\SaleView;
use Casamiza\Domain\Service\ServiceRepositoryInterface;
use Casamiza\Domain\User\Role;
use Casamiza\Http\Request\Input;
use Casamiza\Http\Resource\SaleResource;
use Casamiza\Http\Response\JsonResponder;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Exception\UnauthorizedException;
use Casamiza\Shared\Exception\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Ventes additionnelles : lecture et suivi pour toute l'équipe, annulation et remboursement pour les administrateurs (route).
 */
final readonly class SaleController
{
    public function __construct(
        private SaleService $sales,
        private ServiceRepositoryInterface $services,
        private IntegrationService $integrations,
        private JsonResponder $json,
    ) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $resource = $this->presenter($request);

        return $this->json->data($response->withHeader('Cache-Control', 'no-store'), array_map($resource, $this->sales->all()));
    }

    /**
     * `status` (`accepted` / `done`), `assigneeId` (nul pour retirer), `note`, `returned`.
     *
     * @param array<string, string> $args
     */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = Input::fromBody($request->getParsedBody());
        $input->allowOnly('status', 'assigneeId', 'note', 'returned');
        $status = $input->has('status') ? $input->enum('status', SaleStatus::class) : null;
        if ($status !== null && $status !== SaleStatus::Accepted && $status !== SaleStatus::Done) {
            $input->fail('status', 'invalid_value');
        }
        $changes = new SaleChanges(
            $status,
            $input->has('assigneeId') ? $input->text('assigneeId', 36) : null,
            $input->has('note') ? $input->text('note', 500) : null,
            $input->has('returned') ? $input->boolean('returned') : null,
        );
        $input->assertValid();
        // Sur les champs présents : une note vide ou `returned: false` sont de vraies modifications.
        if (!array_any(['status', 'assigneeId', 'note', 'returned'], $input->has(...))) {
            throw new ValidationException(['status' => ['required']]);
        }

        $resource = $this->presenter($request);

        return $this->json->data($response, $resource($this->sales->update($args['id'], $changes)));
    }

    /**
     * `refund` (booléen obligatoire : aucun remboursement ni refus de remboursement par défaut).
     *
     * @param array<string, string> $args
     */
    public function cancel(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = Input::fromBody($request->getParsedBody());
        $input->allowOnly('refund');
        $refund = $input->boolean('refund');
        $input->assertValid();
        $resource = $this->presenter($request);

        return $this->json->data($response, $resource($this->sales->cancel($args['id'], $refund)));
    }

    /** @param array<string, string> $args */
    public function refund(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $resource = $this->presenter($request);

        return $this->json->data($response, $resource($this->sales->refundCancelled($args['id'])));
    }

    /** @return \Closure(SaleView): array<string, mixed> */
    private function presenter(ServerRequestInterface $request): \Closure
    {
        $claims = $request->getAttribute(AccessClaims::class);
        if (!$claims instanceof AccessClaims) {
            throw new UnauthorizedException('unauthenticated');
        }
        $icons = [];
        foreach ($this->services->all() as $service) {
            $icons[$service->id] = $service->icon;
        }
        $stripeBase = $claims->role === Role::Admin ? $this->stripeBase() : null;

        return static fn(SaleView $view): array => SaleResource::toArray($view, $icons, $stripeBase);
    }

    private function stripeBase(): ?string
    {
        try {
            $secretKey = $this->integrations->values('stripe')['secretKey'] ?? '';
        } catch (NotFoundException) {
            return null;
        }

        return 'https://dashboard.stripe.com/' . (str_contains($secretKey, '_test_') ? 'test/' : '') . 'payments/';
    }
}
