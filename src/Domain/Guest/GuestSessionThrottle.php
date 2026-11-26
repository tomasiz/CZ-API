<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Auth\LoginAttemptRepositoryInterface;
use Casamiza\Shared\Exception\TooManyRequestsException;
use DateInterval;
use Psr\Clock\ClockInterface;

/**
 * Limite les ouvertures de lien ratées : 10 échecs par adresse IP sur 15 minutes (même table que les connexions, avec une
 * clé distincte). Un jeton de 256 bits ne se devine pas : la limite freine surtout le bruit et l'énumération.
 */
final readonly class GuestSessionThrottle
{
    private const WINDOW = 'PT15M';
    private const MAX_PER_IP = 10;

    public function __construct(
        private LoginAttemptRepositoryInterface $attempts,
        private ClockInterface $clock,
    ) {}

    /** @throws TooManyRequestsException `too_many_attempts` */
    public function assertAllowed(string $ip): void
    {
        $since = $this->clock->now()->sub(new DateInterval(self::WINDOW));
        if ($this->attempts->countFailures($this->key(), $ip, $since) >= self::MAX_PER_IP) {
            throw new TooManyRequestsException('too_many_attempts');
        }
    }

    public function recordFailure(string $ip): void
    {
        $this->attempts->record($this->key(), $ip, false, $this->clock->now());
    }

    private function key(): string
    {
        return hash('sha256', 'guest-session');
    }
}
