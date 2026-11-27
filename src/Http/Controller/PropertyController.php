<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Extra\ExtraService;
use Casamiza\Domain\Property\PropertyArrivalStepService;
use Casamiza\Domain\Property\PropertyCoverService;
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
        private PropertyCoverService $covers,
        private PropertyArrivalStepService $arrivalSteps,
        private ExtraService $extras,
        private JsonResponder $json,
    ) {}

    /**
     * Fiche d'un logement (tous les rôles, Wi-Fi et codes d'accès compris).
     *
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $row = $this->properties->detail($args['id']);

        // Contient des codes d'accès : jamais mis en cache.
        return $this->json->data($response, PropertyResource::detail($row['property'], $row['ownerName'], $row['ownerActive'], $this->extras->vatRates()) + [
            'arrivalStepsCount' => $this->arrivalSteps->count($args['id']),
        ])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Photo d'une étape du chemin d'arrivée (tous les rôles), lue en `fetch` avec le jeton de session.
     *
     * @param array<string, string> $args
     */
    public function arrivalStep(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $response->getBody()->write($this->arrivalSteps->step($args['id'], (int) $args['position']));

        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'image/webp')
            ->withHeader('Cache-Control', 'private, max-age=3600');
    }

    /**
     * Photo de couverture du logement (tous les rôles), copiée et réduite à la première demande.
     *
     * @param array<string, string> $args
     */
    public function cover(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $response->getBody()->write($this->covers->coverOf($args['id']));

        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'image/webp')
            ->withHeader('Cache-Control', 'private, max-age=3600');
    }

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
