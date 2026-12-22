<?php

declare(strict_types=1);

namespace Casamiza\Http\Controller;

use Casamiza\Domain\Service\FixedPriceSource;
use Casamiza\Domain\Service\Locales;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Domain\Service\Service;
use Casamiza\Domain\Service\ServiceMoment;
use Casamiza\Domain\Service\ServiceOption;
use Casamiza\Domain\Service\ServicePatch;
use Casamiza\Domain\Service\ServicePrice;
use Casamiza\Domain\Service\ServicePricing;
use Casamiza\Domain\Service\ServiceRules;
use Casamiza\Domain\Service\ServiceService;
use Casamiza\Domain\Service\ServiceStockLine;
use Casamiza\Domain\Service\SlotKind;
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
        $services = $this->services->all();
        $missing = $this->services->missingFixedPrices($services);

        return $this->json->data($response, array_map(
            static fn(Service $service): array => ServiceResource::toArray($service, $missing[$service->id] ?? []),
            $services,
        ));
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $service = $this->services->create($this->patch(Input::fromBody($request->getParsedBody())));

        return $this->json->data($response, $this->resource($service), 201);
    }

    /** @param array<string, string> $args */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $service = $this->services->update($args['id'], $this->patch(Input::fromBody($request->getParsedBody())));

        return $this->json->data($response, $this->resource($service));
    }

    /** @return array<string, mixed> */
    private function resource(Service $service): array
    {
        return ServiceResource::toArray($service, $this->services->missingFixedPrices([$service])[$service->id] ?? []);
    }

    /** @param array<string, string> $args */
    public function remove(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->services->delete($args['id']);

        return $this->json->noContent($response);
    }

    /** Champs validés ; ceux qui sont absents restent nuls (inchangés). À la création, `name.fr`, `icon` et `moment` sont obligatoires (le service le vérifie), ainsi que le prix par défaut (`ServiceRules`). */
    private function patch(Input $input): ServicePatch
    {
        $input->allowOnly('name', 'description', 'icon', 'vatRate', 'needsValidation', 'moment', 'noticeHours', 'active', 'position', 'propertyIds', 'pricing', 'slotKind', 'maxQuantity', 'limitToBeds', 'fixedFrom', 'options', 'prices', 'stock');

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

        $setProperties = $input->has('propertyIds');
        $setSlotKind = $input->has('slotKind');
        $setMaxQuantity = $input->has('maxQuantity');
        $setFixedFrom = $input->has('fixedFrom');

        $patch = new ServicePatch(
            name: $name === null ? null : new LocalizedText($name),
            description: $description === null ? null : new LocalizedText($description),
            icon: $icon,
            vatRate: $input->optionalNumber('vatRate', 0, 100),
            needsValidation: $input->optionalBoolean('needsValidation'),
            moment: $input->optionalEnum('moment', ServiceMoment::class),
            noticeHours: $input->has('noticeHours') ? $input->integer('noticeHours', 0, 720, 0) : null,
            active: $input->optionalBoolean('active'),
            position: $input->has('position') ? $input->integer('position', 0, 10000, 0) : null,
            setPropertyIds: $setProperties,
            propertyIds: $setProperties ? $input->nullableStringList('propertyIds', 500, 36) : null,
            pricing: $input->optionalEnum('pricing', ServicePricing::class),
            setSlotKind: $setSlotKind,
            slotKind: $setSlotKind ? $input->optionalEnum('slotKind', SlotKind::class) : null,
            setMaxQuantity: $setMaxQuantity,
            maxQuantity: $setMaxQuantity && ($input->hasValue('maxQuantity')) ? $input->integer('maxQuantity', 1, 1000, 1) : null,
            options: $this->options($input),
            prices: $this->prices($input),
            limitToBeds: $input->optionalBoolean('limitToBeds'),
            setFixedFrom: $setFixedFrom,
            fixedFrom: $setFixedFrom ? $input->optionalEnum('fixedFrom', FixedPriceSource::class) : null,
            stock: $this->stock($input),
        );
        $input->assertValid();

        return $patch;
    }

    /** @return ?list<ServiceOption> */
    private function options(Input $input): ?array
    {
        $items = $input->objects('options', ServiceRules::MAX_OPTIONS);
        if ($items === null) {
            return null;
        }

        $options = [];
        foreach ($items as $index => $item) {
            $item->allowOnly('id', 'label', 'description', 'time', 'requiresNoTurnover', 'includes');
            $id = $item->optionalString('id', 36);
            if ($id === null) {
                $item->fail('id', 'required');
            } elseif (preg_match('/^[A-Za-z0-9_-]{1,36}$/', $id) !== 1) {
                $item->fail('id');
            }
            $label = $item->localizedTexts('label', 60, Locales::SUPPORTED);
            $description = $item->localizedTexts('description', 500, Locales::SUPPORTED);
            $options[] = new ServiceOption(
                $id ?? '',
                new LocalizedText($label ?? []),
                new LocalizedText($description ?? []),
                $item->optionalString('time', 5),
                $item->optionalBoolean('requiresNoTurnover') ?? false,
                $item->nullableStringList('includes', ServiceRules::MAX_OPTIONS, 36) ?? [],
            );
            $input->absorb('options.' . $index, $item);
        }

        return $options;
    }

    /** @return ?list<ServiceStockLine> */
    private function stock(Input $input): ?array
    {
        $items = $input->objects('stock', ServiceRules::MAX_STOCK_LINES);
        if ($items === null) {
            return null;
        }

        $lines = [];
        foreach ($items as $index => $item) {
            $item->allowOnly('optionId', 'stockItemId', 'quantity');
            $stockItemId = $item->optionalString('stockItemId', 36);
            if ($stockItemId === null) {
                $item->fail('stockItemId', 'required');
            }
            $lines[] = new ServiceStockLine(
                $item->optionalString('optionId', 36),
                $stockItemId ?? '',
                $item->integer('quantity', 1, ServiceStockLine::MAX_QUANTITY, 1),
            );
            $input->absorb('stock.' . $index, $item);
        }

        return $lines;
    }

    /** @return ?list<ServicePrice> */
    private function prices(Input $input): ?array
    {
        $items = $input->objects('prices', ServiceRules::MAX_PRICES);
        if ($items === null) {
            return null;
        }

        $prices = [];
        foreach ($items as $index => $item) {
            $item->allowOnly('optionId', 'propertyId', 'minNights', 'fixedPrice', 'unitPrice');
            // Partie fixe : 0 si le champ est absent, `null` = « à renseigner » (le service n'est pas proposé sans elle).
            $fixed = $item->hasValue('fixedPrice') ? $item->money('fixedPrice', false) : ($item->has('fixedPrice') ? null : 0.0);
            $unit = $item->money('unitPrice', true);
            foreach (['fixedPrice' => $fixed, 'unitPrice' => $unit] as $field => $value) {
                if ($value !== null && $value < 0) {
                    $item->fail($field, 'out_of_range');
                }
            }
            $prices[] = new ServicePrice(
                $item->optionalString('optionId', 36),
                $item->optionalString('propertyId', 36),
                $item->integer('minNights', 1, ServiceRules::MAX_NIGHTS, 1),
                $fixed,
                $unit ?? 0.0,
            );
            $input->absorb('prices.' . $index, $item);
        }

        return $prices;
    }
}
