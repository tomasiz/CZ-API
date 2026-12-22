<?php

declare(strict_types=1);

namespace Casamiza\Domain\Stock;

/**
 * Ce que les ventes engagent déjà d'un matériel (implémentation : `Domain\Order\SaleStockCommitments`). Comptent les ventes
 * acceptées (en attente de paiement comprises) et les paniers en cours de paiement ; pas les demandes non acceptées.
 */
interface StockCommitmentsInterface
{
    /**
     * Séjours du tenant courant dont le **départ** (exclu, sans tampon) tombe après `$fromDay` (jour calendaire dans le fuseau du
     * logement). Le tampon du matériel n'est **pas** appliqué ici : c'est l'appelant qui le pose, et qui recule `$fromDay` du
     * tampon pour ne pas perdre un séjour terminé mais encore en nettoyage.
     *
     * @param ?string $ignoreHoldsOf réservation dont le panier en attente ne compte pas (sa prochaine commande le remplace)
     * @return list<StockPeriod>
     */
    public function periodsFrom(string $stockItemId, int $fromDay, ?string $ignoreHoldsOf = null): array;
}
