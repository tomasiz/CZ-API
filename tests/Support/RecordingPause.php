<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Shared\Pause;

/** N'attend pas : retient les durées demandées. */
final class RecordingPause implements Pause
{
    /** @var list<float> */
    public array $pauses = [];

    public function seconds(float $seconds): void
    {
        $this->pauses[] = $seconds;
    }
}
