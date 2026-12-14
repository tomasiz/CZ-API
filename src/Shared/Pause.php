<?php

declare(strict_types=1);

namespace Casamiza\Shared;

/** Attente entre deux tentatives (remplaçable dans les tests, pour qu'ils n'attendent pas vraiment). */
interface Pause
{
    public function seconds(float $seconds): void;
}
