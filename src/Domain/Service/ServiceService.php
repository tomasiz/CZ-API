<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Audit\AuditLogInterface;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Stock\StockItemRepositoryInterface;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Exception\ValidationException;
use Casamiza\Shared\Transaction;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;

/** Catalogue des ventes additionnelles du tenant courant : lecture pour tous, modification réservée aux administrateurs (routes). */
final readonly class ServiceService
{
    /** TVA contenue dans le prix quand rien n'est précisé : une entreprise facture un particulier. */
    public const DEFAULT_VAT_RATE = 20.0;

    public function __construct(
        private ServiceRepositoryInterface $services,
        private PropertyRepositoryInterface $properties,
        private StockItemRepositoryInterface $stockItems,
        private Transaction $transaction,
        private AuditLogInterface $audit,
        private ClockInterface $clock,
    ) {}

    /** @return list<Service> */
    public function all(): array
    {
        return $this->services->all();
    }

    /**
     * @throws ValidationException `name.fr`, `icon`, `moment` : `required` ; `propertyIds`, `options`, `prices`… : voir `ServiceRules`
     */
    public function create(ServicePatch $input): Service
    {
        $missing = array_keys(array_filter([
            'name' => $input->name === null || !isset($input->name->values[Locales::DEFAULT]),
            'icon' => $input->icon === null,
            'moment' => $input->moment === null,
        ]));
        if ($missing !== []) {
            throw new ValidationException(array_fill_keys(array_map(static fn(string $f): string => $f === 'name' ? 'name.' . Locales::DEFAULT : $f, $missing), ['required']));
        }
        $this->assertProperties($input);
        [$options, $prices, $stock] = $this->withRealIds($input, null);

        return $this->transaction->run(function () use ($input, $options, $prices, $stock): Service {
            $service = new Service(
                Uuid::uuid7()->toString(),
                $input->name ?? new LocalizedText(),
                $input->description ?? new LocalizedText(),
                $input->icon ?? 'gift',
                $input->vatRate ?? self::DEFAULT_VAT_RATE,
                $input->needsValidation ?? false,
                $input->moment ?? ServiceMoment::During,
                $input->noticeHours ?? 0,
                $input->active ?? true,
                $input->position ?? $this->services->nextPosition(),
                $input->setPropertyIds ? $input->propertyIds : null,
                $input->pricing ?? ServicePricing::PerUnit,
                $input->slotKind,
                $input->maxQuantity,
                $options ?? [],
                $prices ?? [],
                $input->limitToBeds ?? false,
                $input->setFixedFrom ? $input->fixedFrom : null,
                $stock ?? [],
            );
            $this->assertCoherent($service);
            $this->services->add($service);
            $this->audit->record(AuditAction::ServiceCreated, 'service', $service->id, $service->name->in(Locales::DEFAULT), [
                'pricing' => $service->pricing->value,
                'options' => count($service->options),
                'prices' => self::priceRows($service),
                'properties' => $service->propertyIds === null ? null : count($service->propertyIds),
            ]);

            return $service;
        });
    }

    /**
     * @throws NotFoundException `service_not_found`
     * @throws ValidationException `propertyIds`, `options`, `prices`… : voir `ServiceRules`
     */
    public function update(string $id, ServicePatch $patch): Service
    {
        $before = $this->services->find($id) ?? throw new NotFoundException('service_not_found');
        $this->assertProperties($patch);
        [$options, $prices, $stock] = $this->withRealIds($patch, $before);

        return $this->transaction->run(function () use ($before, $patch, $options, $prices, $stock): Service {
            $after = $before->patched($patch);
            $after = new Service(
                $after->id,
                $after->name,
                $after->description,
                $after->icon,
                $after->vatRate,
                $after->needsValidation,
                $after->moment,
                $after->noticeHours,
                $after->active,
                $after->position,
                $after->propertyIds,
                $after->pricing,
                $after->slotKind,
                $after->maxQuantity,
                $options ?? $after->options,
                $prices ?? $after->prices,
                $after->limitToBeds,
                $after->fixedFrom,
                $stock ?? self::stockOfKeptOptions($after->stock, $options ?? $after->options),
            );
            $this->assertCoherent($after);
            $this->services->update($after);

            // Les noms des champs modifiés et, pour les prix (sensibles), les anciennes et nouvelles lignes.
            $changed = array_keys(array_filter(
                get_object_vars($after),
                static fn(mixed $value, string $field): bool => $before->{$field} != $value,
                ARRAY_FILTER_USE_BOTH,
            ));
            if ($changed !== []) {
                $context = ['fields' => $changed];
                if (in_array('prices', $changed, true)) {
                    $context['prices'] = ['from' => self::priceRows($before), 'to' => self::priceRows($after)];
                }
                if (in_array('stock', $changed, true)) {
                    $context['stock'] = [
                        'from' => array_map(static fn(ServiceStockLine $l): array => $l->toArray(), $before->stock),
                        'to' => array_map(static fn(ServiceStockLine $l): array => $l->toArray(), $after->stock),
                    ];
                }
                $this->audit->record(AuditAction::ServiceUpdated, 'service', $after->id, $after->name->in(Locales::DEFAULT), $context);
            }

            return $after;
        });
    }

    /**
     * Pour chaque service au prix unitaire dont le montant fixe reste « à renseigner », les logements **actifs** du service qui n'ont
     * ni ligne de prix saisie avec un montant fixe, ni (service `fixedFrom = cleaning-fee`) un ménage supérieur à 0 : le service n'est
     * pas proposé à leurs voyageurs. Les autres services n'apparaissent pas dans le résultat.
     *
     * @param list<Service> $services
     * @return array<string, list<string>> identifiants de logements par identifiant de service
     */
    public function missingFixedPrices(array $services): array
    {
        $pending = array_filter(
            $services,
            static fn(Service $s): bool => $s->pricing === ServicePricing::PerUnit && $s->basePrice()?->fixedPrice === null && $s->basePrice() !== null,
        );
        if ($pending === []) {
            return [];
        }
        $properties = array_filter($this->properties->all(), static fn(Property $p): bool => !$p->isArchived());

        $missing = [];
        foreach ($pending as $service) {
            $entered = [];
            foreach ($service->prices as $price) {
                if ($price->optionId === null && $price->propertyId !== null && $price->fixedPrice !== null) {
                    $entered[$price->propertyId] = true;
                }
            }
            foreach ($properties as $property) {
                if (!$service->appliesTo($property->id) || isset($entered[$property->id])) {
                    continue;
                }
                if ($service->fixedFrom === FixedPriceSource::CleaningFee && $property->cleaningFee > 0) {
                    continue;
                }
                $missing[$service->id][] = $property->id;
            }
        }

        return $missing;
    }

    /** @throws NotFoundException `service_not_found` */
    public function delete(string $id): void
    {
        $service = $this->services->find($id) ?? throw new NotFoundException('service_not_found');

        $this->transaction->run(function () use ($service): void {
            if (!$this->services->delete($service->id, $this->clock->now())) {
                throw new NotFoundException('service_not_found');
            }
            $this->audit->record(AuditAction::ServiceDeleted, 'service', $service->id, $service->name->in(Locales::DEFAULT));
        });
    }

    /** @throws ValidationException */
    private function assertCoherent(Service $service): void
    {
        $errors = ServiceRules::violations($service);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
    }

    /**
     * Donne aux options leurs identifiants définitifs. Dans la requête, l'identifiant d'une option est soit celui d'une option
     * **existante de ce service** (elle garde son identité : matériel lié, historique), soit une clé temporaire choisie par
     * le client (les `includes` et les prix s'y réfèrent) : l'API en fabrique alors un vrai identifiant. Un identifiant qui
     * appartient à un autre service est donc traité comme une clé temporaire, jamais repris.
     *
     * @return array{0: ?list<ServiceOption>, 1: ?list<ServicePrice>, 2: ?list<ServiceStockLine>}
     * @throws ValidationException `options.N.id` : `duplicate`
     */
    private function withRealIds(ServicePatch $patch, ?Service $before): array
    {
        $map = [];
        $options = null;
        if ($patch->options !== null) {
            foreach ($patch->options as $i => $option) {
                if (isset($map[$option->id])) {
                    throw new ValidationException(['options.' . $i . '.id' => ['duplicate']]);
                }
                $map[$option->id] = $before?->option($option->id) !== null ? $option->id : Uuid::uuid7()->toString();
            }
            $options = array_map(
                static fn(ServiceOption $o): ServiceOption => $o->withId(
                    $map[$o->id],
                    array_map(static fn(string $ref): string => $map[$ref] ?? $ref, $o->includes),
                ),
                $patch->options,
            );
        } elseif ($before !== null) {
            foreach ($before->options as $option) {
                $map[$option->id] = $option->id;
            }
        }

        $prices = $patch->prices === null ? null : array_map(
            static fn(ServicePrice $p): ServicePrice => $p->optionId === null ? $p : $p->remapped($map[$p->optionId] ?? $p->optionId),
            $patch->prices,
        );

        $stock = $patch->stock === null ? null : array_map(
            static fn(ServiceStockLine $l): ServiceStockLine => $l->optionId === null ? $l : $l->remapped($map[$l->optionId] ?? $l->optionId),
            $patch->stock,
        );

        return [$options, $prices, $stock];
    }

    /**
     * Quand les options sont remplacées sans renvoyer le matériel, celui des options disparues disparaît avec elles (clé
     * étrangère en cascade en base) : on ne garde que les lignes qui visent encore le service ou une option existante.
     *
     * @param list<ServiceStockLine> $stock
     * @param list<ServiceOption> $options
     * @return list<ServiceStockLine>
     */
    private static function stockOfKeptOptions(array $stock, array $options): array
    {
        $ids = array_map(static fn(ServiceOption $o): string => $o->id, $options);

        return array_values(array_filter(
            $stock,
            static fn(ServiceStockLine $l): bool => $l->optionId === null || in_array($l->optionId, $ids, true),
        ));
    }

    /**
     * Lignes de prix à plat pour le journal d'audit.
     *
     * @return list<array{optionId: ?string, propertyId: ?string, minNights: int, fixedPrice: ?float, unitPrice: float}>
     */
    private static function priceRows(Service $service): array
    {
        return array_map(static fn(ServicePrice $p): array => $p->toArray(), $service->prices);
    }

    /** Les logements d'une sélection, et ceux des prix par logement, existent tous chez ce tenant (un identifiant d'un autre tenant est refusé comme un inconnu). */
    private function assertProperties(ServicePatch $input): void
    {
        if ($input->setPropertyIds && $input->propertyIds !== null) {
            if ($input->propertyIds === []) {
                throw new ValidationException(['propertyIds' => ['required']]);
            }
            foreach ($input->propertyIds as $propertyId) {
                if ($this->properties->find($propertyId) === null) {
                    throw new ValidationException(['propertyIds' => ['invalid_value']]);
                }
            }
        }
        foreach ($input->prices ?? [] as $i => $price) {
            if ($price->propertyId !== null && $this->properties->find($price->propertyId) === null) {
                throw new ValidationException(['prices.' . $i . '.propertyId' => ['invalid_value']]);
            }
        }
        foreach ($input->stock ?? [] as $i => $line) {
            if ($this->stockItems->find($line->stockItemId) === null) {
                throw new ValidationException(['stock.' . $i . '.stockItemId' => ['invalid_value']]);
            }
        }
    }
}
