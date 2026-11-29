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

    /**
     * Range un fichier local sans le charger en mémoire (vidéos).
     *
     * @param non-empty-string $extension
     * @return non-empty-string
     */
    public function putFile(string $tenantId, string $localPath, string $extension): string;

    public function read(string $path): ?string;

    /**
     * Flux de lecture (à fermer par l'appelant) ; nul si le fichier n'existe pas.
     *
     * @return resource|null
     */
    public function open(string $path);

    /** Taille en octets ; nulle si le fichier n'existe pas. */
    public function size(string $path): ?int;

    public function delete(string $path): void;
}
