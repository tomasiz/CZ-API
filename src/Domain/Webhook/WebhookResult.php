<?php

declare(strict_types=1);

namespace Casamiza\Domain\Webhook;

/**
 * Issue du traitement d'un message, renvoyée à Guesty (visible dans son journal de livraisons) et écrite dans les journaux.
 * Des codes seulement : `outcome` (`reservation_created`, `reservation_updated`, `reservation_unchanged`, `reservation_archived`,
 * `ignored_*`, `reservation_not_found`, `property_unknown`) et `link` (`none`, `written`, `unchanged`, `field_missing`, `revoked`,
 * `not_available`).
 */
final readonly class WebhookResult
{
    public function __construct(
        public string $outcome,
        public string $link = 'none',
    ) {}

    /** @return array{outcome: string, link: string} */
    public function toArray(): array
    {
        return ['outcome' => $this->outcome, 'link' => $this->link];
    }
}
