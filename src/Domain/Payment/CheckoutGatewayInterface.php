<?php

declare(strict_types=1);

namespace Casamiza\Domain\Payment;

use Casamiza\Shared\Exception\ServiceUnavailableException;

/** Sessions de paiement chez Stripe, avec la clé de la conciergerie. */
interface CheckoutGatewayInterface
{
    /** @throws ServiceUnavailableException `payment_unavailable` */
    public function open(string $secretKey, CheckoutRequest $request): CheckoutSession;

    /**
     * @return ?CheckoutState nul si ce compte Stripe ne connaît pas la session
     * @throws ServiceUnavailableException `payment_unavailable`
     */
    public function state(string $secretKey, string $sessionId): ?CheckoutState;

    /**
     * Ferme une session pour qu'elle ne puisse plus être payée.
     *
     * @return bool faux si elle est **déjà payée** ; vrai si elle est fermée, expirée ou introuvable
     * @throws ServiceUnavailableException `payment_unavailable`
     */
    public function expire(string $secretKey, string $sessionId): bool;
}
