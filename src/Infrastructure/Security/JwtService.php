<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Security;

use Casamiza\Domain\Auth\AccessClaims;
use Casamiza\Domain\Guest\GuestClaims;
use Casamiza\Domain\Guest\GuestMediaClaims;
use Casamiza\Domain\User\Role;
use Casamiza\Domain\User\User;
use Casamiza\Shared\Exception\UnauthorizedException;
use Casamiza\Shared\Settings;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Émet et vérifie les access tokens (JWT HS256 de courte durée), de deux familles qui ne s'ouvrent pas l'une l'autre :
 * l'administration (audience `casamiza-admin`) et la guest-app (audience `casamiza-guest`).
 */
final readonly class JwtService
{
    /** Audience des jetons de la guest-app : un jeton de voyageur n'ouvre aucune route d'administration, et inversement. */
    public const GUEST_AUDIENCE = 'casamiza-guest';

    /** Audience des liens de lecture vidéo de la guest-app (un seul média, quelques minutes). */
    public const GUEST_MEDIA_AUDIENCE = 'casamiza-guest-media';

    /** Durée d'un lien de lecture : une vidéo dure 3 minutes au plus, mais le lecteur redemande des morceaux avec la même adresse. */
    public const GUEST_MEDIA_TTL_MINUTES = 15;

    private Configuration $config;

    public function __construct(private Settings $settings, private ClockInterface $clock)
    {
        $this->config = Configuration::forSymmetricSigner(
            new Sha256(),
            InMemory::plainText($settings->auth->jwtSecret),
        );
    }

    public function issue(User $user): IssuedAccessToken
    {
        $auth = $this->settings->auth;
        $now = $this->clock->now();
        $expiresAt = $now->modify("+{$auth->accessTtlMinutes} minutes");

        $token = $this->config->builder()
            ->issuedBy($auth->issuer)
            ->permittedFor($auth->audience)
            ->identifiedBy(Uuid::uuid7()->toString())
            ->issuedAt($now)
            ->expiresAt($expiresAt)
            ->relatedTo($user->id)
            ->withClaim('tid', $user->tenantId)
            ->withClaim('role', $user->role->value)
            ->getToken($this->config->signer(), $this->config->signingKey());

        return new IssuedAccessToken($token->toString(), $auth->accessTtlMinutes * 60);
    }

    /** Jeton d'accès d'un voyageur : le tenant (`tid`) et sa réservation (`sub`), rien d'autre. */
    public function issueGuest(string $tenantId, string $reservationId): IssuedAccessToken
    {
        if ($reservationId === '') {
            throw new \InvalidArgumentException('Un jeton de voyageur désigne une réservation.');
        }
        $minutes = $this->settings->guest->accessTtlMinutes;
        $now = $this->clock->now();

        $token = $this->config->builder()
            ->issuedBy($this->settings->auth->issuer)
            ->permittedFor(self::GUEST_AUDIENCE)
            ->identifiedBy(Uuid::uuid7()->toString())
            ->issuedAt($now)
            ->expiresAt($now->modify("+{$minutes} minutes"))
            ->relatedTo($reservationId)
            ->withClaim('tid', $tenantId)
            ->getToken($this->config->signer(), $this->config->signingKey());

        return new IssuedAccessToken($token->toString(), $minutes * 60);
    }

    /**
     * Lien de lecture d'**une** vidéo : un lecteur `<video>` ne peut pas envoyer d'en-tête `Authorization`, l'adresse porte donc
     * ce jeton signé et de courte durée. Audience distincte : il n'ouvre aucune autre route, et aucun autre jeton n'ouvre celle-là.
     */
    public function issueGuestMedia(string $tenantId, string $reservationId, string $mediaId): IssuedAccessToken
    {
        if ($reservationId === '' || $mediaId === '') {
            throw new \InvalidArgumentException('Un lien de lecture désigne une réservation et un média.');
        }
        $now = $this->clock->now();

        $token = $this->config->builder()
            ->issuedBy($this->settings->auth->issuer)
            ->permittedFor(self::GUEST_MEDIA_AUDIENCE)
            ->identifiedBy(Uuid::uuid7()->toString())
            ->issuedAt($now)
            ->expiresAt($now->modify('+' . self::GUEST_MEDIA_TTL_MINUTES . ' minutes'))
            ->relatedTo($reservationId)
            ->withClaim('tid', $tenantId)
            ->withClaim('mid', $mediaId)
            ->getToken($this->config->signer(), $this->config->signingKey());

        return new IssuedAccessToken($token->toString(), self::GUEST_MEDIA_TTL_MINUTES * 60);
    }

    /** @throws UnauthorizedException `invalid_token` ou `token_expired` */
    public function parseGuestMedia(string $jwt): GuestMediaClaims
    {
        $claims = $this->verified($jwt, self::GUEST_MEDIA_AUDIENCE)->claims();
        $reservationId = $claims->get('sub');
        $tenantId = $claims->get('tid');
        $mediaId = $claims->get('mid');

        if (!is_string($reservationId) || $reservationId === '' || !is_string($tenantId) || $tenantId === '' || !is_string($mediaId) || $mediaId === '') {
            throw new UnauthorizedException('invalid_token');
        }

        return new GuestMediaClaims($tenantId, $reservationId, $mediaId);
    }

    /**
     * @throws UnauthorizedException `invalid_token` (illisible, mal signé, mauvais émetteur…) ou `token_expired`
     */
    public function parse(string $jwt): AccessClaims
    {
        $claims = $this->verified($jwt, $this->settings->auth->audience)->claims();
        $userId = $claims->get('sub');
        $tenantId = $claims->get('tid');
        $role = Role::tryFrom((string) $claims->get('role'));

        if (!is_string($userId) || !is_string($tenantId) || $role === null) {
            throw new UnauthorizedException('invalid_token');
        }

        return new AccessClaims($userId, $tenantId, $role);
    }

    /** @throws UnauthorizedException `invalid_token` ou `token_expired` */
    public function parseGuest(string $jwt): GuestClaims
    {
        $claims = $this->verified($jwt, self::GUEST_AUDIENCE)->claims();
        $reservationId = $claims->get('sub');
        $tenantId = $claims->get('tid');

        if (!is_string($reservationId) || $reservationId === '' || !is_string($tenantId) || $tenantId === '') {
            throw new UnauthorizedException('invalid_token');
        }

        return new GuestClaims($tenantId, $reservationId);
    }

    /**
     * Signature, émetteur, audience et expiration d'un jeton.
     *
     * @param non-empty-string $audience
     */
    private function verified(string $jwt, string $audience): UnencryptedToken
    {
        if ($jwt === '') {
            throw new UnauthorizedException('invalid_token');
        }

        try {
            $token = $this->config->parser()->parse($jwt);
        } catch (Throwable) {
            throw new UnauthorizedException('invalid_token');
        }

        $valid = $token instanceof UnencryptedToken
            && $this->config->validator()->validate(
                $token,
                new SignedWith($this->config->signer(), $this->config->verificationKey()),
                new IssuedBy($this->settings->auth->issuer),
                new PermittedFor($audience),
            );
        if (!$valid) {
            throw new UnauthorizedException('invalid_token');
        }

        if ($token->isExpired($this->clock->now())) {
            throw new UnauthorizedException('token_expired');
        }

        return $token;
    }
}
