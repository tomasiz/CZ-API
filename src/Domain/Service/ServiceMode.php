<?php

declare(strict_types=1);

namespace Casamiza\Domain\Service;

/** Façon dont un service se commande pour un séjour donné : payé et accepté tout de suite, ou demande à valider. */
enum ServiceMode: string
{
    case Instant = 'instant';
    case Request = 'request';
}
