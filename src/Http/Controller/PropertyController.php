<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Extra\ExtraService;
use Casamiza\Domain\Property\PropertyService;
use Casamiza\Http\Request\Input;
use Casamiza\Http\Resource\PropertyResource;
use Casamiza\Http\Response\JsonResponder;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class PropertyController
{
    public function __construct(
        private PropertyService $properties,
        private ExtraService $extras,
        private JsonResponder $json,
    ) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $vatRates = $this->extras->vatRates();

        return $this->json->data($response, array_map(
            static fn(array $row): array => PropertyResource::toArray($row['property'], $row['ownerName'], $row['ownerActive'], $vatRates),
            $this->properties->list(),
        ));
    }

    /**
     * Modification partielle d'un logement, au moins un champ : `ownerId` (affectation : UUID d'un propriétaire, ou null pour
     * n'en désigner aucun) et/ou `displayName` (nom montré au voyageur ; vide ou null = titre de l'annonce Guesty).
     *
     * @param array<string, string> $args
     */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = Input::fromBody($request->getParsedBody());
        $input->allowOnly('ownerId', 'displayName');
        if (!$input->has('ownerId') && !$input->has('displayName')) {
            $input->fail('ownerId', 'required');
        }
        $ownerId = $input->optionalString('ownerId', 36);
        $displayName = $input->optionalString('displayName', 120);
        $input->assertValid();

        $moved = 0;
        $row = null;
        if ($input->has('ownerId')) {
            $result = $this->properties->assignOwner($args['id'], $ownerId);
            $row = $result['row'];
            $moved = $result['movedReservations'];
        }
        if ($input->has('displayName')) {
            $row = $this->properties->setDisplayName($args['id'], $displayName);
        }
        if ($row === null) {
            throw new LogicException('Aucun champ à modifier.');
        }

        return $this->json->data($response, PropertyResource::toArray($row['property'], $row['ownerName'], $row['ownerActive'], $this->extras->vatRates()) + [
            'movedReservations' => $moved,
        ]);
    }
}
