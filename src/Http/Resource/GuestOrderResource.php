<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Order\Order;
use Casamiza\Domain\Order\Sale;
use DateTimeInterface;

/** Une commande vue par le voyageur : ni identifiant Stripe, ni TVA, ni matériel. */
final class GuestOrderResource
{
    /**
     * @param array<string, string> $icons icône du catalogue par identifiant de service ; vide pour un service supprimé
     *
     * @return array<string, mixed>
     */
    public static function toArray(Order $order, string $locale, array $icons): array
    {
        return [
            'id' => $order->id,
            'status' => $order->paymentStatus->value,
            'paymentMethod' => $order->paymentMethod->value,
            'amount' => $order->amount,
            'createdAt' => $order->createdAt->format(DateTimeInterface::ATOM),
            'paidAt' => $order->paidAt?->format(DateTimeInterface::ATOM),
            'expiresAt' => $order->expiresAt?->format(DateTimeInterface::ATOM),
            'items' => array_map(static fn(Sale $sale): array => [
                'name' => $sale->serviceName->in($locale),
                'icon' => $icons[$sale->serviceId] ?? '',
                'option' => $sale->optionLabel->in($locale),
                'time' => $sale->optionTime,
                'quantity' => $sale->quantity,
                'total' => $sale->total,
                'status' => $sale->status->value,
                'refundStatus' => $sale->followUp->refundStatus?->value,
                'refundedAmount' => $sale->followUp->refundedAmount,
                'moment' => $sale->moment->value,
                'executionAt' => $sale->executionAt->format(DateTimeInterface::ATOM),
            ], $order->sales),
        ];
    }
}
