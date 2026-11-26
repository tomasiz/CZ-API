<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Property\CoverFetcherInterface;

/** Photos de Guesty simulées : une image par adresse, rien pour une adresse inconnue. Compte les téléchargements. */
final class FakeCoverFetcher implements CoverFetcherInterface
{
    /** @var array<string, string> image par adresse */
    public array $images = [];
    /** @var list<string> */
    public array $fetched = [];

    public function fetch(string $url): ?string
    {
        $this->fetched[] = $url;

        return $this->images[$url] ?? null;
    }
}
