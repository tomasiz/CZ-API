<?php

declare(strict_types=1);

namespace Casamiza\Domain\Payment;

/** Forme des clés Stripe saisies par un administrateur. Le mode (test ou réel) se lit dans la clé. */
final class StripeKeys
{
    public const SECRET_PATTERN = '/^(sk|rk)_(test|live)_[A-Za-z0-9]+$/';
    public const PUBLISHABLE_PATTERN = '/^pk_(test|live)_[A-Za-z0-9]+$/';
    public const WEBHOOK_SECRET_PATTERN = '/^whsec_[A-Za-z0-9+\/=]+$/';

    /** @return 'test'|'live'|null */
    public static function mode(string $key): ?string
    {
        if (preg_match('/^(?:sk|rk|pk)_(test|live)_/', $key, $matches) !== 1) {
            return null;
        }

        return $matches[1] === 'live' ? 'live' : 'test';
    }
}
