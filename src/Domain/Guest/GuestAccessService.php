<?php

declare(strict_types=1);

namespace Casamiza\Domain\Guest;

use Casamiza\Domain\Reservation\Platform;
use Casamiza\Domain\Reservation\Reservation;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Domain\Tenant\TenantRepositoryInterface;
use Casamiza\Domain\Tenant\TenantStatus;
use Casamiza\Infrastructure\Security\Encryptor;
use Casamiza\Infrastructure\Security\IssuedAccessToken;
use Casamiza\Infrastructure\Security\JwtService;
use Casamiza\Shared\Exception\GoneException;
use Casamiza\Shared\Exception\NotFoundException;
use Casamiza\Shared\Exception\UnprocessableException;
use Casamiza\Shared\Settings;
use Casamiza\Shared\TenantContext;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;

/**
 * Accès d'un voyageur à sa réservation : émission du lien (jeton aléatoire de 256 bits, stocké haché et chiffré) et échange
 * du lien contre un jeton d'accès court.
 *
 * Le tenant d'une session vient **du jeton**, jamais de l'hôte : l'hôte (slug de l'origine) doit seulement correspondre, pour
 * qu'un lien ne s'ouvre que sur l'adresse de sa conciergerie.
 */
final readonly class GuestAccessService
{
    /** 32 octets en base64url, sans remplissage. */
    private const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{43}$/';

    public function __construct(
        private GuestAccessTokenRepositoryInterface $tokens,
        private TenantRepositoryInterface $tenants,
        private ReservationRepositoryInterface $reservations,
        private Encryptor $encryptor,
        private JwtService $jwt,
        private GuestSessionThrottle $throttle,
        private TenantContext $context,
        private ClockInterface $clock,
        private Settings $settings,
    ) {}

    /**
     * Le lien actif de la réservation du tenant courant, émis au besoin. Un lien déjà actif est relu à l'identique (chiffré en
     * base) : réécrire le champ Guesty ne change jamais l'adresse déjà envoyée.
     *
     * @throws NotFoundException `reservation_not_found`
     * @throws UnprocessableException `guest_link_not_available` (séjour propriétaire, réservation archivée)
     */
    public function linkFor(string $reservationId): GuestLink
    {
        return $this->link($reservationId, false);
    }

    /** Révoque le lien actif de la réservation du tenant courant (réservation annulée). Vrai si un lien actif existait. */
    public function revokeFor(string $reservationId): bool
    {
        return $this->tokens->revoke($this->context->id(), $reservationId, $this->clock->now()) > 0;
    }

    /** Révoque le lien actif et en émet un nouveau (lien compromis, ou envoyé par erreur). Même règles que `linkFor`. */
    public function regenerate(string $reservationId): GuestLink
    {
        return $this->link($reservationId, true);
    }

    /**
     * Échange le jeton d'un lien contre un jeton d'accès.
     *
     * @param string|null $originSlug slug lu dans l'`Origin` de la requête
     * @throws NotFoundException `guest_link_invalid` (jeton inconnu, révoqué, autre conciergerie, réservation absente ou archivée)
     * @throws GoneException `guest_link_expired`
     * @throws \Casamiza\Shared\Exception\TooManyRequestsException `too_many_attempts`
     */
    public function exchange(string $token, ?string $originSlug, string $ip): IssuedAccessToken
    {
        $this->throttle->assertAllowed($ip);

        $stored = preg_match(self::TOKEN_PATTERN, $token) === 1 ? $this->tokens->findByHash(hash('sha256', $token)) : null;
        $tenant = $stored === null || $stored->revokedAt !== null ? null : $this->tenants->find($stored->tenantId);
        if ($stored === null || $tenant === null || $tenant->status !== TenantStatus::Active || $originSlug === null || $tenant->slug !== $originSlug) {
            $this->throttle->recordFailure($ip);
            throw new NotFoundException('guest_link_invalid');
        }

        $this->context->set($tenant->id);
        $reservation = $this->reservations->find($stored->reservationId);
        if ($reservation === null || !$this->isAvailable($reservation)) {
            $this->throttle->recordFailure($ip);
            throw new NotFoundException('guest_link_invalid');
        }
        if ($this->clock->now() > $reservation->checkOut->modify('+' . $this->settings->guest->linkGraceDays . ' days')) {
            throw new GoneException('guest_link_expired');
        }

        $this->tokens->markUsed($stored->id, $this->clock->now());

        return $this->jwt->issueGuest($tenant->id, $reservation->id);
    }

    private function link(string $reservationId, bool $replace): GuestLink
    {
        $tenantId = $this->context->id();
        $reservation = $this->reservations->find($reservationId) ?? throw new NotFoundException('reservation_not_found');
        if (!$this->isAvailable($reservation)) {
            throw new UnprocessableException('guest_link_not_available');
        }
        $tenant = $this->tenants->find($tenantId) ?? throw new NotFoundException('tenant_not_found');

        if ($replace) {
            $this->tokens->revoke($tenantId, $reservation->id, $this->clock->now());
        }
        $active = $this->tokens->findActive($tenantId, $reservation->id);
        if ($active !== null) {
            return new GuestLink($this->settings->guest->linkFor($tenant->slug, $this->encryptor->decrypt($active->tokenEncrypted)), false);
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->tokens->add(new GuestAccessToken(
            Uuid::uuid7()->toString(),
            $tenantId,
            $reservation->id,
            hash('sha256', $token),
            $this->encryptor->encrypt($token),
            $this->clock->now(),
        ));

        return new GuestLink($this->settings->guest->linkFor($tenant->slug, $token), true);
    }

    /** Une réservation disparue de Guesty (archivée) ou un séjour propriétaire n'ouvre aucun accès. */
    private function isAvailable(Reservation $reservation): bool
    {
        return !$reservation->isArchived() && $reservation->platform !== Platform::Owner;
    }
}
