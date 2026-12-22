<?php

declare(strict_types=1);

namespace Casamiza\Domain\Payment;

/** Un message Stripe dont la signature est vérifiée. Seuls son type et les références de son objet sont utilisés. */
final readonly class WebhookEvent
{
    public function __construct(
        public string $type,
        public string $objectId,
        /** `client_reference_id` d'une session : notre identifiant de commande. */
        public ?string $reference,
    ) {}
}
