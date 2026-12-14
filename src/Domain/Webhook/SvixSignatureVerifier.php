<?php

declare(strict_types=1);

namespace Casamiza\Domain\Webhook;

use DateTimeImmutable;

/**
 * Vérification manuelle d'un message signé par Svix (le service de webhooks de Guesty) :
 * `HMAC-SHA256(base64_decode(secret sans « whsec_ »), "<svix-id>.<svix-timestamp>.<corps brut>")` en base64, comparé en temps
 * constant à chacune des signatures `v1,…` de l'en-tête (liste séparée par des espaces). L'horodatage doit être proche de
 * maintenant (anti-rejeu).
 *
 * @see https://docs.svix.com/receiving/verifying-payloads/how-manual
 */
final readonly class SvixSignatureVerifier
{
    /** Écart d'horloge accepté, en secondes (la doc de Svix ne chiffre pas la tolérance ; 5 minutes est l'usage de ses bibliothèques). */
    public const TOLERANCE_SECONDS = 300;

    /** @return WebhookRejection|null null = message authentique et récent */
    public function verify(string $secret, string $id, string $timestamp, string $rawBody, string $signatureHeader, DateTimeImmutable $now): ?WebhookRejection
    {
        if ($id === '' || $signatureHeader === '' || preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            return WebhookRejection::MissingHeaders;
        }
        if (abs($now->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return WebhookRejection::TimestampOutOfRange;
        }

        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);
        if ($key === false || $key === '') {
            return WebhookRejection::InvalidSignature;
        }
        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $rawBody, $key, true));

        foreach (explode(' ', $signatureHeader) as $entry) {
            [$version, $signature] = array_pad(explode(',', $entry, 2), 2, '');
            if ($version === 'v1' && $signature !== '' && hash_equals($expected, $signature)) {
                return null;
            }
        }

        return WebhookRejection::InvalidSignature;
    }
}
