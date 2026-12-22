<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Stock\StockCommitmentsInterface;
use Casamiza\Domain\Stock\StockPeriod;
use Casamiza\Shared\TenantContext;

/** Engagements de matériel posés par le test (les ventes n'existent pas encore), bornés au tenant courant. */
final class InMemoryStockCommitments implements StockCommitmentsInterface
{
    /** @var list<array{tenant: string, item: string, period: StockPeriod}> */
    private array $rows = [];

    public function __construct(private readonly TenantContext $context) {}

    public function commit(string $tenantId, string $stockItemId, StockPeriod $period): void
    {
        $this->rows[] = ['tenant' => $tenantId, 'item' => $stockItemId, 'period' => $period];
    }

    public function periodsFrom(string $stockItemId, int $fromDay, ?string $ignoreHoldsOf = null): array
    {
        $found = [];
        foreach ($this->rows as $row) {
            if ($row['tenant'] === $this->context->id() && $row['item'] === $stockItemId && $row['period']->endDay > $fromDay) {
                $found[] = $row['period'];
            }
        }

        return $found;
    }
}
