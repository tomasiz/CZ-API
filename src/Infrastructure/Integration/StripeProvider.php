<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Integration;

use Casamiza\Domain\Integration\AccessToken;
use Casamiza\Domain\Integration\CheckFailure;
use Casamiza\Domain\Integration\CheckResult;
use Casamiza\Domain\Integration\CredentialField;
use Casamiza\Domain\Integration\IntegrationProviderInterface;
use Casamiza\Domain\Integration\Provider;
use Casamiza\Domain\Payment\StripeKeys;
use Stripe\Exception\ExceptionInterface;

/**
 * Compte Stripe de la conciergerie (paiements des voyageurs). Une clé restreinte suffit ; elle doit pouvoir écrire les
 * Checkout Sessions, les PaymentIntents, les Charges (remboursements) et les domaines de paiement. Le contrôle ne peut
 * vérifier que la lecture de ces quatre ressources. Le secret du webhook n'est connu qu'après la création de l'endpoint
 * chez Stripe : il est facultatif, et rien ne permet de le vérifier avant le premier message reçu.
 *
 * @see https://docs.stripe.com/keys/restricted-api-keys
 */
final readonly class StripeProvider implements IntegrationProviderInterface
{
    public function provider(): Provider
    {
        return Provider::Stripe;
    }

    public function fields(): array
    {
        return [
            new CredentialField('publishableKey', pattern: StripeKeys::PUBLISHABLE_PATTERN),
            new CredentialField('secretKey', secret: true, pattern: StripeKeys::SECRET_PATTERN),
            new CredentialField('webhookSecret', secret: true, required: false, pattern: StripeKeys::WEBHOOK_SECRET_PATTERN),
        ];
    }

    public function check(array $values, ?AccessToken $cachedToken): CheckResult
    {
        $secretKey = $values['secretKey'] ?? '';
        if (StripeKeys::mode($secretKey) !== StripeKeys::mode($values['publishableKey'] ?? '')) {
            return CheckResult::failed(CheckFailure::KeyModeMismatch);
        }

        $stripe = StripeApi::client($secretKey);
        try {
            // Une lecture par ressource dont la clé a besoin.
            $stripe->checkout->sessions->all(['limit' => 1]);
            $stripe->paymentIntents->all(['limit' => 1]);
            $stripe->charges->all(['limit' => 1]);
            $stripe->paymentMethodDomains->all(['limit' => 1]);
        } catch (ExceptionInterface $e) {
            return CheckResult::failed(StripeApi::failure($e));
        }

        return CheckResult::connected();
    }
}
