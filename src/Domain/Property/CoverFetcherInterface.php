<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

/** Va chercher la photo d'un logement chez Guesty et la réduit pour l'affichage mobile. */
interface CoverFetcherInterface
{
    /**
     * @return string|null l'image réduite (WebP), ou null si l'adresse est refusée, injoignable ou ne donne pas une image
     *                     exploitable : l'appelant n'en fait pas une erreur, le voyageur voit simplement un séjour sans photo
     */
    public function fetch(string $url): ?string;
}
