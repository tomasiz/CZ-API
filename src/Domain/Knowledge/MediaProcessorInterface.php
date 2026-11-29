<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

use Casamiza\Domain\Property\MediaKind;
use Casamiza\Shared\Exception\ServiceUnavailableException;
use Casamiza\Shared\Exception\ValidationException;

/**
 * Contrôle et normalise un fichier envoyé : la nature se lit **sur le contenu**, jamais sur le nom ni le type déclaré.
 * Photos (JPEG, PNG, WebP, HEIC) → WebP réduit ; vidéos → MP4 H.264 réduit, avec une image d'aperçu.
 */
interface MediaProcessorInterface
{
    /** Nature du fichier d'après son contenu ; nulle s'il n'est ni une photo ni une vidéo prise en charge. */
    public function kind(string $localPath): ?MediaKind;

    /**
     * @param int $maxWidth largeur maximale en pixels (la photo n'est jamais agrandie)
     * @throws ValidationException champ `file` : `invalid_file`
     * @throws ServiceUnavailableException `media_processing_unavailable`
     */
    public function image(string $localPath, int $maxWidth = 1280): ProcessedImage;

    /**
     * @throws ValidationException champ `file` : `invalid_file`, `video_too_long`
     * @throws ServiceUnavailableException `media_processing_unavailable`
     */
    public function video(string $localPath): ProcessedVideo;
}
