<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Audit\AuditLogInterface;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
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
     * @throws ValidationException `name`, `icon`, `price`, `moment` : `required` ; `propertyIds` : `required`, `invalid_value`
     */
    public function create(ServicePatch $input): Service
    {
        $missing = array_keys(array_filter([
            'name' => $input->name === null || !isset($input->name->values[Locales::DEFAULT]),
            'icon' => $input->icon === null,
            'price' => $input->price === null,
            'moment' => $input->moment === null,
        ]));
        if ($missing !== []) {
            throw new ValidationException(array_fill_keys(array_map(static fn(string $f): string => $f === 'name' ? 'name.' . Locales::DEFAULT : $f, $missing), ['required']));
        }
        $this->assertProperties($input);

        return $this->transaction->run(function () use ($input): Service {
            $service = new Service(
                Uuid::uuid7()->toString(),
                $input->name ?? new LocalizedText(),
                $input->description ?? new LocalizedText(),
                $input->icon ?? 'gift',
                $input->price ?? 0.0,
                $input->vatRate ?? self::DEFAULT_VAT_RATE,
                $input->needsValidation ?? false,
                $input->moment ?? ServiceMoment::During,
                $input->deadlineHours ?? 0,
                $input->active ?? true,
                $input->position ?? $this->services->nextPosition(),
                $input->setPropertyIds ? $input->propertyIds : null,
            );
            $this->services->add($service);
            $this->audit->record(AuditAction::ServiceCreated, 'service', $service->id, $service->name->in(Locales::DEFAULT), [
                'price' => $service->price,
                'properties' => $service->propertyIds === null ? null : count($service->propertyIds),
            ]);

            return $service;
        });
    }

    /**
     * @throws NotFoundException `service_not_found`
     * @throws ValidationException `propertyIds` : `required`, `invalid_value`
     */
    public function update(string $id, ServicePatch $patch): Service
    {
        $before = $this->services->find($id) ?? throw new NotFoundException('service_not_found');
        $this->assertProperties($patch);

        return $this->transaction->run(function () use ($before, $patch): Service {
            $after = $before->patched($patch);
            $this->services->update($after);

            // Les noms des champs modifiés et, pour le prix (sensible), l'ancienne et la nouvelle valeur.
            $changed = array_keys(array_filter(
                get_object_vars($after),
                static fn(mixed $value, string $field): bool => $before->{$field} != $value,
                ARRAY_FILTER_USE_BOTH,
            ));
            if ($changed !== []) {
                $context = ['fields' => $changed];
                if ($before->price !== $after->price) {
                    $context['price'] = ['from' => $before->price, 'to' => $after->price];
                }
                $this->audit->record(AuditAction::ServiceUpdated, 'service', $after->id, $after->name->in(Locales::DEFAULT), $context);
            }

            return $after;
        });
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

    /** Les logements d'une sélection existent tous chez ce tenant (un identifiant d'un autre tenant est refusé comme un inconnu). */
    private function assertProperties(ServicePatch $input): void
    {
        if (!$input->setPropertyIds || $input->propertyIds === null) {
            return;
        }
        if ($input->propertyIds === []) {
            throw new ValidationException(['propertyIds' => ['required']]);
        }
        foreach ($input->propertyIds as $propertyId) {
            if ($this->properties->find($propertyId) === null) {
                throw new ValidationException(['propertyIds' => ['invalid_value']]);
            }
        }
    }
}
