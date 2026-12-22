<?php

declare(strict_types=1);

namespace Casamiza\Domain\Payment;

/** Domaines de paiement du compte Stripe de la conciergerie. Chaque appel reçoit la clé secrète du tenant. */
interface PaymentDomainGatewayInterface
{
    /** @throws \Casamiza\Shared\Exception\ApiException */
    public function find(string $secretKey, string $domainName): ?PaymentDomain;

    /** @throws \Casamiza\Shared\Exception\ApiException */
    public function create(string $secretKey, string $domainName): PaymentDomain;

    /**
     * Réactive un domaine désactivé et redemande sa vérification à Stripe.
     *
     * @throws \Casamiza\Shared\Exception\ApiException
     */
    public function revalidate(string $secretKey, PaymentDomain $domain): PaymentDomain;
}
