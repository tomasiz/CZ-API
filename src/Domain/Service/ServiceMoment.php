<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/** Moment du séjour où le service est rendu. */
enum ServiceMoment: string
{
    case BeforeArrival = 'before-arrival';
    case Arrival = 'arrival';
    case During = 'during';
    case Departure = 'departure';
}
