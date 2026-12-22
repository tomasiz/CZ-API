<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/** Origine automatique du montant fixe d'un service quand il n'est pas saisi pour le logement. */
enum FixedPriceSource: string
{
    /** Le ménage du logement (`Property::$cleaningFee`, lu dans Guesty). */
    case CleaningFee = 'cleaning-fee';
}
