<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Storage;

use Casamiza\Domain\Property\CoverStorageInterface;
use InvalidArgumentException;
use RuntimeException;

/**
 * Photos de couverture sur disque, dans `storage/covers/` (hors webroot). Chaque enregistrement crée un **nouveau** fichier
 * au nom aléatoire, comme les logos : un chemin ne se devine pas et un fichier lu n'est jamais réécrit.
 */
final readonly class FileCoverStorage implements CoverStorageInterface
{
    private const PATH_PATTERN = '/^covers\/[A-Za-z0-9-]+\.webp$/';

    /** @param string $root dossier `storage/` */
    public function __construct(private string $root) {}

    public function put(string $tenantId, string $image): string
    {
        if (preg_match('/^[A-Za-z0-9-]+$/', $tenantId) !== 1) {
            throw new InvalidArgumentException('Identifiant de tenant invalide.');
        }
        $directory = $this->root . '/covers';
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Impossible de créer le dossier des photos.');
        }

        $path = 'covers/' . $tenantId . '-' . bin2hex(random_bytes(8)) . '.webp';
        $temporary = $this->root . '/' . $path . '.tmp';
        if (file_put_contents($temporary, $image) === false || !chmod($temporary, 0640) || !rename($temporary, $this->root . '/' . $path)) {
            @unlink($temporary);
            throw new RuntimeException("Impossible d'enregistrer la photo.");
        }

        return $path;
    }

    public function read(string $path): ?string
    {
        if (preg_match(self::PATH_PATTERN, $path) !== 1) {
            return null;
        }
        $content = @file_get_contents($this->root . '/' . $path);

        return $content === false ? null : $content;
    }

    public function delete(string $path): void
    {
        if (preg_match(self::PATH_PATTERN, $path) === 1) {
            @unlink($this->root . '/' . $path);
        }
    }
}
