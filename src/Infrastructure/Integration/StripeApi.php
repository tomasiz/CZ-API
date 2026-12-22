<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Integration;

use Casamiza\Domain\Integration\CheckFailure;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\ExceptionInterface;
use Stripe\Exception\PermissionException;
use Stripe\Exception\RateLimitException;
use Stripe\HttpClient\CurlClient;
use Stripe\Stripe;
use Stripe\StripeClient as StripeSdkClient;

/** Ce que partagent les appels à Stripe faits avec la clé de la conciergerie, via la bibliothèque officielle. */
final class StripeApi
{
    /** Version d'API épinglée, à monter en même temps que la bibliothèque et que Stripe.js dans la guest-app. */
    public const VERSION = '2026-12-16.endive';

    /** Un client par appel : la clé est celle du tenant, elle n'est jamais posée en global. */
    public static function client(string $secretKey): StripeSdkClient
    {
        Stripe::setEnableTelemetry(false);
        // La bibliothèque attend 80 s par défaut : trop long pour une requête HTTP de notre API.
        CurlClient::instance()->setTimeout(15)->setConnectTimeout(10);

        return new StripeSdkClient([
            'api_key' => $secretKey,
            'stripe_version' => self::VERSION,
            'max_network_retries' => 1,
        ]);
    }

    public static function failure(ExceptionInterface $e): CheckFailure
    {
        return match (true) {
            $e instanceof AuthenticationException => CheckFailure::InvalidCredentials,
            $e instanceof PermissionException => CheckFailure::Forbidden,
            $e instanceof RateLimitException => CheckFailure::RateLimited,
            default => CheckFailure::Unreachable,
        };
    }
}
