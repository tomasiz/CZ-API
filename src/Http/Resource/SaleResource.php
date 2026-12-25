<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Order\SaleView;
use DateTimeInterface;

/** Une vente vue par la conciergerie. Le lien vers le paiement chez Stripe est réservé aux administrateurs. */
final class SaleResource
{
    /**
     * @param array<string, string> $icons icône du catalogue par identifiant de service
     * @param ?string $stripeBase adresse des paiements dans le tableau de bord Stripe ; nul pour ne pas la montrer
     *
     * @return array<string, mixed>
     */
    public static function toArray(SaleView $view, array $icons, ?string $stripeBase): array
    {
        $sale = $view->sale;
        $order = $view->order;
        $followUp = $sale->followUp;
        $reservation = $view->reservation;

        return [
            'id' => $sale->id,
            'orderId' => $order->id,
            'serviceId' => $sale->serviceId,
            'serviceName' => $sale->serviceName->in('fr'),
            'icon' => $icons[$sale->serviceId] ?? '',
            'optionLabel' => $sale->optionLabel->in('fr'),
            'optionTime' => $sale->optionTime,
            'quantity' => $sale->quantity,
            'total' => $sale->total,
            'status' => $sale->status->value,
            'moment' => $sale->moment->value,
            'executionAt' => $view->executionAt->format(DateTimeInterface::ATOM),
            'createdAt' => $order->createdAt->format(DateTimeInterface::ATOM),
            'origin' => $order->origin->value,
            'paymentMethod' => $order->paymentMethod->value,
            'paymentStatus' => $order->paymentStatus->value,
            'paidAt' => $order->paidAt?->format(DateTimeInterface::ATOM),
            'paymentUrl' => $stripeBase === null || $order->paymentIntentId === null ? null : $stripeBase . $order->paymentIntentId,
            'cancelledAt' => $followUp->cancelledAt?->format(DateTimeInterface::ATOM),
            'refundStatus' => $followUp->refundStatus?->value,
            'refundedAmount' => $followUp->refundedAmount,
            'assignee' => $view->assignee === null ? null : [
                'id' => $view->assignee->id,
                'name' => trim($view->assignee->firstName . ' ' . $view->assignee->lastName),
            ],
            'note' => $followUp->note,
            'returnedAt' => $followUp->returnedAt?->format(DateTimeInterface::ATOM),
            'stock' => $view->stock,
            'reservationId' => $order->reservationId,
            'guest' => $reservation === null ? '' : $reservation->guest,
            'guestyReservationId' => $reservation?->guestyId,
            'checkIn' => $reservation?->checkIn->format(DateTimeInterface::ATOM),
            'checkOut' => $reservation?->checkOut->format(DateTimeInterface::ATOM),
            'reservationCancelled' => $reservation === null || $reservation->isArchived(),
            'propertyId' => $sale->propertyId,
            'propertyName' => $view->property === null ? '' : $view->property->name,
            'ownerId' => $view->owner?->id,
            'ownerName' => $view->owner === null ? '' : $view->owner->name,
        ];
    }
}
