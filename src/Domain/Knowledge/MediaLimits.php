<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

/** Limites des médias de la base de connaissance (décidées le 28/11/2026 : vidéos de 200 Mo et 3 minutes au plus). */
final class MediaLimits
{
    public const MAX_VIDEO_BYTES = 200 * 1024 * 1024;
    public const MAX_VIDEO_SECONDS = 180;
    /** Photo d'origine (une photo de téléphone fait quelques Mo). */
    public const MAX_IMAGE_BYTES = 25 * 1024 * 1024;
    public const MAX_PER_CATEGORY = 20;
    public const MAX_LABEL = 120;
    public const MAX_TEXT = 2000;
    public const MAX_CATEGORY_NAME = 60;
}
