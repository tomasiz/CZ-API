<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/** Façon dont un service se tarife : prix unitaire × quantité, ou une option choisie (quantité forcée à 1). */
enum ServicePricing: string
{
    case PerUnit = 'per-unit';
    case Options = 'options';
}
