<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Integration;

use Casamiza\Domain\Payment\PaymentDomain;
use Casamiza\Domain\Payment\PaymentDomainGatewayInterface;
use Casamiza\Shared\Exception\ApiException;
use Casamiza\Shared\Exception\UnprocessableException;
use Psr\Log\LoggerInterface;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\ExceptionInterface;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentMethodDomain;

/**
 * Domaines de paiement. Stripe s'occupe de la vérification Apple : aucun fichier à héberger.
 *
 * @see https://docs.stripe.com/api/payment_method_domains
 */
final readonly class StripePaymentDomainClient implements PaymentDomainGatewayInterface
{
    public function __construct(private LoggerInterface $logger) {}

    public function find(string $secretKey, string $domainName): ?PaymentDomain
    {
        try {
            $list = StripeApi::client($secretKey)->paymentMethodDomains->all(['domain_name' => $domainName, 'limit' => 1]);
        } catch (ExceptionInterface $e) {
            throw $this->translate($e);
        }
        $first = $list->data[0] ?? null;

        return $first === null ? null : self::domain($first);
    }

    public function create(string $secretKey, string $domainName): PaymentDomain
    {
        try {
            return self::domain(StripeApi::client($secretKey)->paymentMethodDomains->create(['domain_name' => $domainName]));
        } catch (ExceptionInterface $e) {
            throw $this->translate($e);
        }
    }

    public function revalidate(string $secretKey, PaymentDomain $domain): PaymentDomain
    {
        $domains = StripeApi::client($secretKey)->paymentMethodDomains;
        try {
            if (!$domain->enabled) {
                $domains->update($domain->id, ['enabled' => true]);
            }

            return self::domain($domains->validate($domain->id));
        } catch (ExceptionInterface $e) {
            throw $this->translate($e);
        }
    }

    private function translate(ExceptionInterface $e): ApiException
    {
        $status = $e instanceof ApiErrorException ? $e->getHttpStatus() : null;
        // Type et statut seulement : le message de Stripe peut citer un morceau de la clé.
        $this->logger->warning('stripe_request_failed', ['error' => $e::class, 'status' => $status]);

        return $e instanceof InvalidRequestException && $status === 400
            ? new UnprocessableException('domain_rejected')
            : StripeApi::failure($e)->toException();
    }

    private static function domain(PaymentMethodDomain $domain): PaymentDomain
    {
        return new PaymentDomain(
            id: $domain->id,
            name: $domain->domain_name,
            enabled: $domain->enabled,
            applePay: $domain->apple_pay->status,
            googlePay: $domain->google_pay->status,
            link: $domain->link->status,
        );
    }
}
