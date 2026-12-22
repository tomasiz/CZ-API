<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

enum OrderOrigin: string
{
    case GuestApp = 'guest-app';
    case Manual = 'manual';
}
