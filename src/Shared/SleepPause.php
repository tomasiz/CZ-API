<?php

declare(strict_types=1);

namespace Casamiza\Shared;

/** Attente réelle. */
final class SleepPause implements Pause
{
    public function seconds(float $seconds): void
    {
        if ($seconds > 0) {
            usleep((int) round($seconds * 1_000_000));
        }
    }
}
