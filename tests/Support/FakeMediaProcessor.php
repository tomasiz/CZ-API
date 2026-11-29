<?php

declare(strict_types=1);

namespace Casamiza\Tests\Support;

use Casamiza\Domain\Knowledge\MediaProcessorInterface;
use Casamiza\Domain\Knowledge\ProcessedImage;
use Casamiza\Domain\Knowledge\ProcessedVideo;
use Casamiza\Domain\Property\MediaKind;
use Casamiza\Shared\Exception\ValidationException;

/**
 * Traitement des médias sans GD ni ffmpeg : la nature se lit sur le début du contenu (`IMG…` photo, `VID…` vidéo, `LONG…`
 * vidéo trop longue, `BROKEN…` photo illisible, tout le reste refusé).
 */
final class FakeMediaProcessor implements MediaProcessorInterface
{
    public function kind(string $localPath): ?MediaKind
    {
        $content = (string) file_get_contents($localPath);

        return match (true) {
            str_starts_with($content, 'IMG'), str_starts_with($content, 'BROKEN') => MediaKind::Image,
            str_starts_with($content, 'VID'), str_starts_with($content, 'LONG') => MediaKind::Video,
            default => null,
        };
    }

    public function image(string $localPath, int $maxWidth = 1280): ProcessedImage
    {
        $content = (string) file_get_contents($localPath);
        if (str_starts_with($content, 'BROKEN')) {
            throw new ValidationException(['file' => ['invalid_file']]);
        }

        return new ProcessedImage('webp:' . $content, 10, 20);
    }

    public function video(string $localPath): ProcessedVideo
    {
        $content = (string) file_get_contents($localPath);
        if (str_starts_with($content, 'LONG')) {
            throw new ValidationException(['file' => ['video_too_long']]);
        }
        $mp4 = (string) tempnam(sys_get_temp_dir(), 'fake-');
        file_put_contents($mp4, 'mp4:' . $content);

        return new ProcessedVideo($mp4, 'poster:' . $content, 42);
    }
}
