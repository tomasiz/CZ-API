<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Service\Locales;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Service\ServicePatch;
use Casamiza\Domain\Service\ServiceService;
use Casamiza\Http\Request\Input;
use Casamiza\Http\Resource\ServiceResource;
use Casamiza\Http\Response\JsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Catalogue des ventes additionnelles : lecture pour tous les membres, modification pour les administrateurs (routes). */
final readonly class ServiceController
{
    public function __construct(private ServiceService $services, private JsonResponder $json) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->json->data($response, array_map(ServiceResource::toArray(...), $this->services->all()));
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $service = $this->services->create($this->patch(Input::fromBody($request->getParsedBody()), true));

        return $this->json->data($response, ServiceResource::toArray($service), 201);
    }

    /** @param array<string, string> $args */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $service = $this->services->update($args['id'], $this->patch(Input::fromBody($request->getParsedBody()), false));

        return $this->json->data($response, ServiceResource::toArray($service));
    }

    /** @param array<string, string> $args */
    public function remove(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->services->delete($args['id']);

        return $this->json->noContent($response);
    }

    /** Champs validés ; ceux qui sont absents restent nuls (inchangés). À la création, `name.fr`, `icon`, `price` et `moment` sont obligatoires (le service le vérifie). */
    private function patch(Input $input, bool $creating): ServicePatch
    {
        $input->allowOnly('name', 'description', 'icon', 'price', 'vatRate', 'needsValidation', 'moment', 'deadlineHours', 'active', 'position', 'propertyIds');

        $name = $input->localizedTexts('name', 60, Locales::SUPPORTED);
        if ($name !== null && !isset($name[Locales::DEFAULT]) && !$input->hasError('name.' . Locales::DEFAULT)) {
            $input->fail('name.' . Locales::DEFAULT, 'required');
        }
        $description = $input->localizedTexts('description', 500, Locales::SUPPORTED);

        $icon = $input->optionalString('icon', 40);
        if ($icon !== null && preg_match('/^[a-z][a-z0-9-]{0,39}$/', $icon) !== 1) {
            $input->fail('icon');
            $icon = null;
        }

        $price = $input->money('price', false, 100000);
        if ($price !== null && $price < 0) {
            $input->fail('price', 'out_of_range');
        }

        $setProperties = $input->has('propertyIds');

        $patch = new ServicePatch(
            name: $name === null ? null : new LocalizedText($name),
            description: $description === null ? null : new LocalizedText($description),
            icon: $icon,
            price: $price,
            vatRate: $input->optionalNumber('vatRate', 0, 100),
            needsValidation: $input->optionalBoolean('needsValidation'),
            moment: $input->optionalEnum('moment', ServiceMoment::class),
            deadlineHours: $input->has('deadlineHours') ? $input->integer('deadlineHours', 0, 720, 0) : null,
            active: $input->optionalBoolean('active'),
            position: $input->has('position') ? $input->integer('position', 0, 10000, 0) : null,
            setPropertyIds: $setProperties,
            propertyIds: $setProperties ? $input->nullableStringList('propertyIds', 500, 36) : null,
        );
        $input->assertValid();

        return $patch;
    }
}
