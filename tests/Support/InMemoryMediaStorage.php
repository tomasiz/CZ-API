<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Property\MediaStorageInterface;

/** Médias des logements en mémoire. */
final class InMemoryMediaStorage implements MediaStorageInterface
{
    /** @var array<string, string> contenu par chemin */
    public array $files = [];
    private int $counter = 0;

    public function put(string $tenantId, string $content, string $extension): string
    {
        $path = 'media/' . $tenantId . '/' . ++$this->counter . '.' . $extension;
        $this->files[$path] = $content;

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
