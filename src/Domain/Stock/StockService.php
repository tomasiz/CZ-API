<?php

declare(strict_types=1);

namespace Casamiza\Domain\Stock;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Audit\AuditLogInterface;
use Casamiza\Domain\Service\ServiceRepositoryInterface;
use Casamiza\Shared\Exception\ConflictException;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Exception\UnprocessableException;
use Casamiza\Shared\Exception\ValidationException;
use Casamiza\Shared\RequestContext;
use Casamiza\Shared\Transaction;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;

/**
 * Matériel du tenant courant. Lecture et ajustements (casse, perte, retrouvé) pour les administrateurs et les gestionnaires ;
 * création, modification et suppression pour les administrateurs seulement (routes).
 *
 * Règle centrale : **jamais sous ce qui est déjà engagé**. Une baisse de quantité (ou une hausse du tampon) qui ferait
 * dépasser le total par les séjours à venir est refusée avec le détail des séjours en cause.
 */
final readonly class StockService
{
    public function __construct(
        private StockItemRepositoryInterface $items,
        private StockAdjustmentRepositoryInterface $adjustments,
        private StockCommitmentsInterface $commitments,
        private ServiceRepositoryInterface $services,
        private Transaction $transaction,
        private AuditLogInterface $audit,
        private RequestContext $request,
        private ClockInterface $clock,
    ) {}

    /** @return list<StockItem> */
    public function all(): array
    {
        return $this->items->all();
    }

    /** @throws NotFoundException `stock_item_not_found` */
    public function find(string $id): StockItem
    {
        return $this->items->find($id) ?? throw new NotFoundException('stock_item_not_found');
    }

    /** @throws ValidationException `name` : `required` */
    public function create(StockItemPatch $input): StockItem
    {
        if ($input->name === null) {
            throw new ValidationException(['name' => ['required']]);
        }

        return $this->transaction->run(function () use ($input): StockItem {
            $item = new StockItem(Uuid::uuid7()->toString(), $input->name, $input->quantity ?? 0, $input->bufferDays ?? 0);
            $this->items->add($item);
            $this->audit->record(AuditAction::StockItemCreated, 'stock_item', $item->id, $item->name, ['quantity' => $item->quantity]);

            return $item;
        });
    }

    /**
     * Changer la quantité passe par l'historique (motif `correction`) comme un ajustement.
     *
     * @throws NotFoundException `stock_item_not_found`
     * @throws UnprocessableException `stock_below_commitments`
     */
    public function update(string $id, StockItemPatch $patch): StockItem
    {
        return $this->transaction->run(function () use ($id, $patch): StockItem {
            $before = $this->items->findForUpdate($id) ?? throw new NotFoundException('stock_item_not_found');
            $after = $before->patched($patch);
            if ($after->quantity < $before->quantity || $after->bufferDays > $before->bufferDays) {
                $this->assertCanHold($after);
            }
            $this->items->update($after);

            $changed = array_keys(array_filter(
                get_object_vars($after),
                static fn(mixed $value, string $field): bool => $before->{$field} !== $value,
                ARRAY_FILTER_USE_BOTH,
            ));
            if ($after->quantity !== $before->quantity) {
                $this->record($before, $after->quantity, StockAdjustmentReason::Correction, null);
            }
            if ($changed !== []) {
                $context = ['fields' => $changed];
                if ($after->quantity !== $before->quantity) {
                    $context['quantity'] = ['from' => $before->quantity, 'to' => $after->quantity];
                }
                $this->audit->record(AuditAction::StockItemUpdated, 'stock_item', $after->id, $after->name, $context);
            }

            return $after;
        });
    }

    /**
     * @throws NotFoundException `stock_item_not_found`
     * @throws ValidationException `delta` : `below_zero`
     * @throws UnprocessableException `stock_below_commitments`
     */
    public function adjust(string $id, int $delta, StockAdjustmentReason $reason, ?string $note): StockItem
    {
        return $this->transaction->run(function () use ($id, $delta, $reason, $note): StockItem {
            $before = $this->items->findForUpdate($id) ?? throw new NotFoundException('stock_item_not_found');
            $quantity = $before->quantity + $delta;
            if ($quantity < 0) {
                throw new ValidationException(['delta' => ['below_zero']]);
            }
            $after = $before->withQuantity($quantity);
            if ($delta < 0) {
                $this->assertCanHold($after);
            }
            $this->items->update($after);
            $this->record($before, $quantity, $reason, $note);
            $this->audit->record(AuditAction::StockAdjusted, 'stock_item', $after->id, $after->name, [
                'delta' => $delta,
                'reason' => $reason->value,
                'from' => $before->quantity,
                'to' => $quantity,
            ]);

            return $after;
        });
    }

    /**
     * @return list<StockAdjustment>
     * @throws NotFoundException `stock_item_not_found`
     */
    public function adjustments(string $id): array
    {
        $this->find($id);

        return $this->adjustments->forItem($id);
    }

    /**
     * Suppression logique. Les liens avec les services (S2) refuseront aussi la suppression quand ils existeront.
     *
     * @throws NotFoundException `stock_item_not_found`
     * @throws ConflictException `stock_item_in_use` (des séjours à venir l'utilisent)
     */
    public function delete(string $id): void
    {
        $this->transaction->run(function () use ($id): void {
            $item = $this->items->findForUpdate($id) ?? throw new NotFoundException('stock_item_not_found');
            if ($this->services->activeUsingStockItem($item->id) || $this->committed($item, $this->today()) !== []) {
                throw new ConflictException('stock_item_in_use');
            }
            if (!$this->items->delete($item->id, $this->clock->now())) {
                throw new NotFoundException('stock_item_not_found');
            }
            $this->audit->record(AuditAction::StockItemDeleted, 'stock_item', $item->id, $item->name);
        });
    }

    /** Écrit une ligne d'historique pour le passage de `$before` à `$quantityAfter`. */
    private function record(StockItem $before, int $quantityAfter, StockAdjustmentReason $reason, ?string $note): void
    {
        $this->adjustments->add(new StockAdjustment(
            Uuid::uuid7()->toString(),
            $before->id,
            $quantityAfter - $before->quantity,
            $reason,
            $before->quantity,
            $quantityAfter,
            $note,
            $this->request->actorId(),
            $this->clock->now(),
        ));
    }

    /**
     * Le matériel tel qu'il serait (quantité et tampon) couvre-t-il tout ce que les séjours à venir lui demandent ?
     *
     * @throws UnprocessableException `stock_below_commitments`, avec `details.conflicts` (séjours en cause)
     */
    private function assertCanHold(StockItem $item): void
    {
        $periods = $this->committed($item, $this->today());
        $overloaded = StockOccupancy::overloaded($periods, $item->quantity);
        if ($overloaded === []) {
            return;
        }

        throw new UnprocessableException('stock_below_commitments', [
            'quantity' => $item->quantity,
            'bufferDays' => $item->bufferDays,
            'required' => StockOccupancy::peak($periods),
            'conflicts' => array_map(static fn(StockPeriod $p): array => [
                'reservationId' => $p->reservationId,
                'checkIn' => StockPeriod::dateOf($p->startDay),
                'checkOut' => StockPeriod::dateOf($p->endDay),
                'quantity' => $p->quantity,
            ], $overloaded),
        ]);
    }

    /**
     * Unités actuellement en usage (séjours en cours, tampon de nettoyage compris), au jour d'aujourd'hui à Paris. Tant que les
     * ventes n'existent pas (S3), rien n'est engagé : 0.
     */
    public function inUse(StockItem $item): int
    {
        $today = $this->today();

        return StockOccupancy::peak($this->committed($item, $today), $today, $today + 1);
    }

    /**
     * Séjours engagés qui occupent encore le matériel au jour `$fromDay` ou après, **tampon de nettoyage posé**. Le port ne connaît
     * pas le tampon : un séjour terminé avant `$fromDay` l'occupe encore si son tampon le couvre, d'où la date reculée du tampon.
     *
     * @return list<StockPeriod>
     */
    private function committed(StockItem $item, int $fromDay): array
    {
        return array_map(
            static fn(StockPeriod $p): StockPeriod => $p->withBuffer($item->bufferDays),
            $this->commitments->periodsFrom($item->id, $fromDay - $item->bufferDays),
        );
    }

    /** Aujourd'hui (jour calendaire à Paris, comme les mois de facturation) en numéro de jour. */
    private function today(): int
    {
        return StockPeriod::dayOf($this->clock->now()->setTimezone(new DateTimeZone('Europe/Paris')));
    }
}
