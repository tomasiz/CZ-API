<?php

declare(strict_types=1);

namespace Casamiza\Http\Resource;

use Casamiza\Domain\Guest\GuestAccessWindow;
use Casamiza\Domain\Guest\GuestGuide;

/**
 * Livret d'accueil vu par le voyageur. Rien de ce qui sert à la conciergerie (étiquettes, licence, fuseau) ; les équipements (libellés Guesty, triés côté application) y sont :
 * seulement ce que le livret montre. Wi-Fi, codes et consignes d'arrivée **uniquement** quand `access.status` vaut `open`.
 */
final class GuestGuideResource
{
    /** @return array<string, mixed> */
    public static function toArray(GuestGuide $g): array
    {
        $guide = $g->guide;
        // Les secrets ne sortent que fenêtre ouverte, même si l'appelant en a fourni hors fenêtre.
        $access = $g->window === GuestAccessWindow::Open ? $g->access : null;
        $open = $g->window === GuestAccessWindow::Open;

        return [
            'address' => $g->address,
            'latitude' => $guide->latitude,
            'longitude' => $guide->longitude,
            'checkInTime' => $guide->checkInTime,
            'checkOutTime' => $guide->checkOutTime,
            'checkOutInstructions' => $guide->checkOutInstructions,
            'parking' => $guide->parkingInstructions,
            'trash' => $guide->trashInstructions,
            'luggage' => $guide->luggageStorage,
            'amenities' => $guide->amenities,
            'coffeeMachine' => $guide->coffeeMachine,
            'hostName' => $guide->hostName,
            'contactPhone' => $guide->contactPhone,
            'access' => [
                'status' => $g->window->value,
                'availableFrom' => $g->availableFrom->format('c'),
                'hasWifi' => $g->hasWifi,
                'hasCodes' => $g->hasCodes,
                'hasArrivalNotes' => $g->hasArrivalNotes,
                'hasArrivalSteps' => $g->hasArrivalSteps,
                'checkInNotes' => $open ? $guide->checkInNotes : null,
                'wifiName' => $open ? $guide->wifiName : null,
                'wifiPassword' => $access?->wifiPassword,
                'doorCode' => $access?->doorCode,
                'lockCode' => $access?->lockCode,
            ] + ($open && $g->arrivalSteps > 0 ? ['arrivalSteps' => $g->arrivalSteps] : []),
        ];
    }
}
