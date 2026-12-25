<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

/** Modification du suivi d'une vente : un champ nul reste inchangé. */
final readonly class SaleChanges
{
    public function __construct(
        public ?SaleStatus $status = null,
        /** Chaîne vide : retirer le responsable. */
        public ?string $assigneeId = null,
        public ?string $note = null,
        public ?bool $returned = null,
    ) {}
}
