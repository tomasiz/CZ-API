<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Stock\StockAdjustmentReason;
use Casamiza\Domain\Stock\StockItem;
use Casamiza\Domain\Stock\StockItemPatch;
use Casamiza\Domain\Stock\StockService;
use Casamiza\Http\Request\Input;
use Casamiza\Http\Resource\StockAdjustmentResource;
use Casamiza\Http\Resource\StockItemResource;
use Casamiza\Http\Response\JsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Matériel prêté aux voyageurs : lecture et ajustements pour les administrateurs et les gestionnaires ; création,
 * modification et suppression pour les administrateurs (routes).
 */
final readonly class StockItemController
{
    private const MAX_QUANTITY = 100000;

    public function __construct(private StockService $stock, private JsonResponder $json) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->json->data($response, array_map($this->resource(...), $this->stock->all()));
    }

    /** @return array<string, mixed> */
    private function resource(StockItem $item): array
    {
        return StockItemResource::toArray($item, $this->stock->inUse($item));
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $item = $this->stock->create($this->patch(Input::fromBody($request->getParsedBody())));

        return $this->json->data($response, $this->resource($item), 201);
    }

    /** @param array<string, string> $args */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $item = $this->stock->update($args['id'], $this->patch(Input::fromBody($request->getParsedBody())));

        return $this->json->data($response, $this->resource($item));
    }

    /** @param array<string, string> $args */
    public function remove(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->stock->delete($args['id']);

        return $this->json->noContent($response);
    }

    /** @param array<string, string> $args */
    public function adjustments(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->json->data($response, array_map(StockAdjustmentResource::toArray(...), $this->stock->adjustments($args['id'])));
    }

    /** @param array<string, string> $args */
    public function adjust(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = Input::fromBody($request->getParsedBody());
        $input->allowOnly('delta', 'reason', 'note');
        $delta = $input->has('delta') ? $input->integer('delta', -self::MAX_QUANTITY, self::MAX_QUANTITY, 0) : 0;
        if (!$input->has('delta')) {
            $input->fail('delta', 'required');
        } elseif ($delta === 0 && !$input->hasError('delta')) {
            $input->fail('delta', 'out_of_range');
        }
        $reason = $input->enum('reason', StockAdjustmentReason::class);
        $note = $input->optionalString('note', 255);
        $input->assertValid();

        $item = $this->stock->adjust($args['id'], $delta, $reason ?? StockAdjustmentReason::Correction, $note);

        return $this->json->data($response, $this->resource($item));
    }

    /** Champs validés ; ceux qui sont absents restent nuls (inchangés). À la création, `name` est obligatoire (le service le vérifie). */
    private function patch(Input $input): StockItemPatch
    {
        $input->allowOnly('name', 'quantity', 'bufferDays');

        $name = $input->optionalString('name', 80);
        if ($input->has('name') && $name === null && !$input->hasError('name')) {
            $input->fail('name', 'required');
        }
        $patch = new StockItemPatch(
            name: $name,
            quantity: $input->has('quantity') ? $input->integer('quantity', 0, self::MAX_QUANTITY, 0) : null,
            bufferDays: $input->has('bufferDays') ? $input->integer('bufferDays', 0, 60, 0) : null,
        );
        $input->assertValid();

        return $patch;
    }
}
