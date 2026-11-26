<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Property\CoverStorageInterface;

/** Photos de couverture en mémoire. */
final class InMemoryCoverStorage implements CoverStorageInterface
{
    /** @var array<string, string> contenu par chemin */
    public array $files = [];
    private int $counter = 0;

    public function put(string $tenantId, string $image): string
    {
        $path = 'covers/' . $tenantId . '-' . ++$this->counter . '.webp';
        $this->files[$path] = $image;

        return $path;
    }

    public function read(string $path): ?string
    {
        return $this->files[$path] ?? null;
    }

    public function delete(string $path): void
    {
        unset($this->files[$path]);
    }
}
