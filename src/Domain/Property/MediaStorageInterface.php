<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

/** Stockage des médias des logements (hors webroot). Un chemin est une référence opaque : seule l'implémentation sait le lire. */
interface MediaStorageInterface
{
    /**
     * @param non-empty-string $extension `webp`, `mp4`…
     * @return non-empty-string chemin du nouveau fichier (jamais celui d'un fichier existant)
     */
    public function put(string $tenantId, string $content, string $extension): string;

    public function read(string $path): ?string;

    public function delete(string $path): void;
}
