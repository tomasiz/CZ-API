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

    public function putFile(string $tenantId, string $localPath, string $extension): string
    {
        return $this->put($tenantId, (string) file_get_contents($localPath), $extension);
    }

    public function read(string $path): ?string
    {
        return $this->files[$path] ?? null;
    }

    /** @return resource|null */
    public function open(string $path)
    {
        if (!isset($this->files[$path])) {
            return null;
        }
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            return null;
        }
        fwrite($stream, $this->files[$path]);
        rewind($stream);

        return $stream;
    }

    public function size(string $path): ?int
    {
        return isset($this->files[$path]) ? strlen($this->files[$path]) : null;
    }

    public function delete(string $path): void
    {
        unset($this->files[$path]);
    }
}
