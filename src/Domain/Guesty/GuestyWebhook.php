<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guesty;

/** Un abonnement webhook du compte Guesty (`GET /v1/webhooks`). */
final readonly class GuestyWebhook
{
    /** @param list<string> $events */
    public function __construct(
        public string $id,
        public string $url,
        public array $events,
    ) {}
}
