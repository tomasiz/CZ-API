<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Storage;

use Casamiza\Domain\Property\MediaStorageInterface;
use InvalidArgumentException;
use RuntimeException;

/**
 * Médias des logements sur disque, dans `storage/media/<tenant>/` (hors webroot). Chaque enregistrement crée un **nouveau**
 * fichier au nom aléatoire : un chemin ne se devine pas et un fichier lu n'est jamais réécrit.
 */
final readonly class FileMediaStorage implements MediaStorageInterface
{
    private const PATH_PATTERN = '/^media\/[A-Za-z0-9-]+\/[a-f0-9]{16}\.(webp|mp4)$/';

    /** @param string $root dossier `storage/` */
    public function __construct(private string $root) {}

    public function put(string $tenantId, string $content, string $extension): string
    {
        if (preg_match('/^[A-Za-z0-9-]+$/', $tenantId) !== 1 || !in_array($extension, ['webp', 'mp4'], true)) {
            throw new InvalidArgumentException('Identifiant de tenant ou extension invalide.');
        }
        $directory = $this->root . '/media/' . $tenantId;
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Impossible de créer le dossier des médias.');
        }

        $path = 'media/' . $tenantId . '/' . bin2hex(random_bytes(8)) . '.' . $extension;
        $temporary = $this->root . '/' . $path . '.tmp';
        if (file_put_contents($temporary, $content) === false || !chmod($temporary, 0640) || !rename($temporary, $this->root . '/' . $path)) {
            @unlink($temporary);
            throw new RuntimeException("Impossible d'enregistrer le média.");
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
