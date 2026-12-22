<?php

declare(strict_types=1);

namespace Casamiza\Domain\Stock;

/** Motif d'un changement de quantité. `correction` sert aussi quand un administrateur modifie la quantité d'un matériel. */
enum StockAdjustmentReason: string
{
    case Broken = 'broken';
    case Lost = 'lost';
    case Found = 'found';
    case Correction = 'correction';
}
