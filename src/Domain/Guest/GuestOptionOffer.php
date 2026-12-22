<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

/**
 * Une option d'un service telle que la voit le voyageur : libellé (ou heure pour un créneau), prix TTC effectif pour son séjour,
 * prix barré d'une formule qui regroupe d'autres options, et si elle est proposable. Aucune raison d'indisponibilité : rien ne
 * doit révéler les séjours des autres voyageurs.
 */
final readonly class GuestOptionOffer
{
    public function __construct(
        public string $id,
        public string $label,
        public string $description,
        /** `HH:MM`, pour un créneau d'early check-in / late check-out. */
        public ?string $time,
        /** Prix TTC pour ce séjour ; nul si la partie fixe du prix n'est pas renseignée (l'option n'est alors pas proposable). */
        public ?float $price,
        /** Somme des prix des options regroupées, quand elle dépasse `price`. */
        public ?float $strikePrice,
        public bool $available,
        /** Quantité maximale commandable pour ce séjour (1 pour un créneau) ; nul = sans plafond. Jamais le stock restant. */
        public ?int $maxQuantity,
    ) {}
}
