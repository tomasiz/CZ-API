<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

/** Collection de médias d'un logement. Les catégories d'informations s'y ajouteront. */
enum MediaCollection: string
{
    /** Photos du chemin d'arrivée, dans l'ordre : « Étape 1 sur M »… Sans légende. */
    case ArrivalStep = 'arrival-step';
}
