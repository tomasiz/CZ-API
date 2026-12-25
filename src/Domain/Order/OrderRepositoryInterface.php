<?php

declare(strict_types=1);

namespace Casamiza\Domain\Order;

use DateTimeImmutable;

/** Commandes et ventes du tenant courant. */
interface OrderRepositoryInterface
{
    public function add(Order $order): void;

    public function find(string $id): ?Order;

    /** @return list<Order> toutes les commandes d'un séjour, la plus récente d'abord */
    public function forReservation(string $reservationId): array;

    /** @return list<Order> commandes conclues (payées un jour, ou saisies par la conciergerie), la plus récente d'abord */
    public function sold(): array;

    public function findBySaleId(string $saleId): ?Order;

    public function findByRefundId(string $refundId): ?Order;

    /** Sérialise les changements d'une vente jusqu'à la fin de la transaction. */
    public function lockSale(string $saleId): void;

    /** Écrit le statut et le suivi ; le reste d'une vente est figé. */
    public function updateSale(Sale $sale): void;

    /** @return list<Order> commandes en attente qui ont une session de paiement, échéance antérieure à `$expiredBefore` */
    public function awaitingWithSession(DateTimeImmutable $expiredBefore): array;

    /**
     * Enregistre un paiement : la commande passe à `paid` (quel que soit son état : l'argent a été encaissé) et ses ventes en
     * attente à `accepted`.
     *
     * @return bool faux si elle était déjà payée (rejeu)
     */
    public function markPaid(string $orderId, ?string $paymentIntentId, DateTimeImmutable $paidAt): bool;

    /** Sérialise les commandes d'un même séjour jusqu'à la fin de la transaction. */
    public function lockReservation(string $reservationId): void;

    /** @return list<Order> paniers du voyageur encore en attente de paiement, échéance passée ou non */
    public function awaitingCartOrders(string $reservationId): array;

    /** @return bool faux si la commande n'est plus en attente (remplacée entre-temps) */
    public function attachSession(string $orderId, string $sessionId): bool;

    /** Sort une commande de l'attente (`expired` ou `cancelled`) ; sans effet si elle n'y est plus. */
    public function close(string $orderId, PaymentStatus $status): void;

    /**
     * Engagements d'un matériel pour les réservations non archivées dont le départ suit `$checkOutAfter` : ventes acceptées ou
     * rendues, plus les paniers en attente dont l'échéance n'est pas passée à `$now`.
     *
     * @param ?string $ignoreHoldsOf réservation dont les paniers en attente ne comptent pas (sa prochaine commande les remplace)
     * @return list<CommittedStock> une ligne par réservation
     */
    public function committedStock(string $stockItemId, DateTimeImmutable $checkOutAfter, DateTimeImmutable $now, ?string $ignoreHoldsOf = null): array;
}
