<?php

declare(strict_types=1);

namespace Casamiza\Domain\Reservation;

use DateTimeImmutable;

/** Réservations du tenant courant (signalements inclus). */
interface ReservationRepositoryInterface
{
    /**
     * Réservations **non archivées** dont le check-out tombe dans `[$from, $to[`, triées par check-out.
     *
     * @return list<Reservation>
     */
    public function checkingOutBetween(DateTimeImmutable $from, DateTimeImmutable $to): array;

    /**
     * Réservations **non archivées** d'un logement dont le check-in **ou** le check-out tombe dans `[$from, $to[` (séjours
     * propriétaire compris), triées par check-in.
     *
     * @return list<Reservation>
     */
    public function touchingWindow(string $propertyId, DateTimeImmutable $from, DateTimeImmutable $to): array;

    /**
     * Toutes les réservations dont le check-out est postérieur ou égal à `$from` (et antérieur à `$before` s'il est donné),
     * archivées comprises (pour la synchronisation).
     *
     * @return list<Reservation>
     */
    public function allCheckingOutSince(DateTimeImmutable $from, ?DateTimeImmutable $before = null): array;

    /**
     * Recherche paginée, filtrée et triée côté base. Le texte libre porte sur tout élément de la réservation : voyageur,
     * logement (nom, adresse), propriétaire (nom, raison sociale), plateforme et sa référence, identifiant Guesty, dates
     * (`jj/mm/aaaa` ou `aaaa-mm-jj`), nombre de nuits et de voyageurs, et tous les montants.
     */
    public function search(ReservationQuery $query): ReservationPage;

    public function find(string $id): ?Reservation;

    public function findByGuestyId(string $guestyId): ?Reservation;

    /** Insère la réservation et ses signalements. */
    public function add(Reservation $reservation): void;

    /** Réécrit la réservation et remplace ses signalements. */
    public function update(Reservation $reservation): void;

    /**
     * Rattache à `$ownerId` (null = aucun) les réservations du logement, archivées comprises, sauf celles de `$frozenIds`
     * (déjà portées par une facture : elles restent chez le propriétaire facturé).
     *
     * @param list<string> $frozenIds
     * @return int nombre de réservations déplacées
     */
    public function reassignProperty(string $propertyId, ?string $ownerId, array $frozenIds = []): int;

    /**
     * Identifiants de toutes les réservations du logement, archivées comprises.
     *
     * @return list<string>
     */
    public function idsOfProperty(string $propertyId): array;
}
