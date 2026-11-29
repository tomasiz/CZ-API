<?php

declare(strict_types=1);

namespace Casamiza\Infrastructure\Media;

use Casamiza\Domain\Knowledge\MediaLimits;
use Casamiza\Domain\Knowledge\MediaProcessorInterface;
use Casamiza\Domain\Knowledge\ProcessedImage;
use Casamiza\Domain\Knowledge\ProcessedVideo;
use Casamiza\Domain\Property\MediaKind;
use Casamiza\Shared\Exception\ServiceUnavailableException;
use Casamiza\Shared\Exception\ValidationException;
use GdImage;

/**
 * Photos avec GD (JPEG, PNG, WebP) et `ffmpeg`, à défaut `heif-convert`, pour le HEIC ; vidéos avec `ffmpeg` / `ffprobe` (durée, MP4 H.264 réduit,
 * aperçu). Aucune commande n'est lancée par un shell : les arguments sont passés en tableau, jamais le nom du fichier envoyé.
 */
final readonly class FfmpegMediaProcessor implements MediaProcessorInterface
{
    private const IMAGE_WIDTH = 1280;
    private const IMAGE_QUALITY = 80;
    private const MAX_PIXELS = 50_000_000;
    private const PROBE_TIMEOUT = 30;
    private const IMAGE_TIMEOUT = 60;
    private const VIDEO_TIMEOUT = 900;
    private const HEIF_BRANDS = ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'mif1', 'msf1', 'avif'];

    public function __construct(
        private string $ffmpeg = 'ffmpeg',
        private string $ffprobe = 'ffprobe',
        private string $tempDirectory = '',
        private string $heifConvert = 'heif-convert',
    ) {}

    public function kind(string $localPath): ?MediaKind
    {
        $head = @file_get_contents($localPath, false, null, 0, 16);
        if ($head === false || strlen($head) < 12) {
            return null;
        }
        if (substr($head, 4, 4) === 'ftyp') {
            return in_array(strtolower(substr($head, 8, 4)), self::HEIF_BRANDS, true) ? MediaKind::Image : MediaKind::Video;
        }
        if (str_starts_with($head, "\x1A\x45\xDF\xA3")) {
            return MediaKind::Video; // Matroska / WebM
        }
        $info = @getimagesize($localPath);

        return $info !== false && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) ? MediaKind::Image : null;
    }

    public function image(string $localPath, int $maxWidth = self::IMAGE_WIDTH): ProcessedImage
    {
        $source = $localPath;
        $converted = null;
        $info = @getimagesize($localPath);
        if ($info === false) {
            // HEIC : GD ne le lit pas, on le convertit en JPEG d'abord.
            $converted = $this->heicToJpeg($localPath);
            $source = $converted;
            $info = @getimagesize($source);
        }

        try {
            if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
                throw new ValidationException(['file' => ['invalid_file']]);
            }
            $image = @imagecreatefromstring((string) file_get_contents($source));
            if (!$image instanceof GdImage) {
                throw new ValidationException(['file' => ['invalid_file']]);
            }
            if ($info[2] === IMAGETYPE_JPEG) {
                $image = $this->orient($image, $source);
            }

            return $this->encode($image, $maxWidth);
        } finally {
            if ($converted !== null) {
                @unlink($converted);
            }
        }
    }

    public function video(string $localPath): ProcessedVideo
    {
        $probe = $this->run(
            [$this->ffprobe, '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $localPath],
            self::PROBE_TIMEOUT,
            'invalid_file',
        );
        $duration = (float) trim($probe);
        if ($duration <= 0) {
            throw new ValidationException(['file' => ['invalid_file']]);
        }
        if ($duration > MediaLimits::MAX_VIDEO_SECONDS) {
            throw new ValidationException(['file' => ['video_too_long']]);
        }

        $mp4 = $this->temporary('mp4');
        $poster = $this->temporary('jpg');
        try {
            $this->run([
                $this->ffmpeg, '-y', '-v', 'error', '-i', $localPath,
                '-vf', 'scale=\'min(1280,iw)\':-2', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '26', '-pix_fmt', 'yuv420p',
                '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart', $mp4,
            ], self::VIDEO_TIMEOUT, 'invalid_file');
            $this->run([
                $this->ffmpeg, '-y', '-v', 'error', '-ss', (string) min(1.0, $duration / 2), '-i', $mp4,
                '-frames:v', '1', '-vf', 'scale=\'min(640,iw)\':-2', $poster,
            ], self::IMAGE_TIMEOUT, 'invalid_file');

            $posterImage = @imagecreatefromstring((string) file_get_contents($poster));
            if (!$posterImage instanceof GdImage) {
                throw new ValidationException(['file' => ['invalid_file']]);
            }

            return new ProcessedVideo($mp4, $this->encode($posterImage)->webp, (int) ceil($duration));
        } catch (\Throwable $e) {
            @unlink($mp4);
            throw $e;
        } finally {
            @unlink($poster);
        }
    }

    /**
     * Convertit un HEIC en JPEG temporaire. `ffmpeg` d'abord (à partir de la 7.1 il lit les grilles de tuiles des photos
     * d'iPhone), puis `heif-convert` (libheif) quand `ffmpeg` refuse le fichier ou n'est pas assez récent. Si les deux
     * échouent, c'est `heif-convert` qui répond : `media_processing_unavailable` s'il manque, `invalid_file` sinon.
     *
     * @return non-empty-string
     */
    private function heicToJpeg(string $localPath): string
    {
        $jpeg = $this->temporary('jpg');
        try {
            $this->run([$this->ffmpeg, '-y', '-v', 'error', '-i', $localPath, '-frames:v', '1', $jpeg], self::IMAGE_TIMEOUT, 'invalid_file');
            if (@getimagesize($jpeg) !== false) {
                return $jpeg;
            }
        } catch (ValidationException|ServiceUnavailableException) {
            // repli ci-dessous
        }

        // `heif-convert` écrit `<nom>.jpg`, ou `<nom>-1.jpg`, `<nom>-2.jpg`… quand le fichier contient plusieurs images
        $base = substr($jpeg, 0, -4);
        @unlink($jpeg); // heif-convert peut refuser d'écraser un fichier existant
        try {
            $this->run([$this->heifConvert, '-q', '90', $localPath, $jpeg], self::IMAGE_TIMEOUT, 'invalid_file');
            foreach ([$jpeg, $base . '-1.jpg'] as $candidate) {
                if (is_file($candidate) && filesize($candidate) > 0) {
                    if ($candidate !== $jpeg) {
                        rename($candidate, $jpeg);
                    }

                    return $jpeg;
                }
            }
            throw new ValidationException(['file' => ['invalid_file']]);
        } catch (\Throwable $e) {
            @unlink($jpeg);
            throw $e;
        } finally {
            foreach (glob($base . '-*.jpg') ?: [] as $extra) {
                @unlink($extra);
            }
        }
    }

    /** Réduit à `$maxWidth` px de large au plus (jamais agrandi) et encode en WebP. */
    private function encode(GdImage $image, int $maxWidth = self::IMAGE_WIDTH): ProcessedImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        if ($width > $maxWidth) {
            $scaled = imagescale($image, $maxWidth, (int) max(1, round($height * $maxWidth / $width)));
            if (!$scaled instanceof GdImage) {
                throw new ValidationException(['file' => ['invalid_file']]);
            }
            $image = $scaled;
            $width = imagesx($image);
            $height = imagesy($image);
        }
        imagepalettetotruecolor($image);
        ob_start();
        $ok = imagewebp($image, null, self::IMAGE_QUALITY);
        $webp = (string) ob_get_clean();
        if (!$ok || $webp === '') {
            throw new ValidationException(['file' => ['invalid_file']]);
        }

        return new ProcessedImage($webp, $width, $height);
    }

    /** Applique l'orientation EXIF des photos de téléphone (GD ne le fait pas). */
    private function orient(GdImage $image, string $path): GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }
        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? ($exif['Orientation'] ?? 1) : 1;
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    /** @return non-empty-string */
    private function temporary(string $extension): string
    {
        $directory = $this->tempDirectory !== '' ? $this->tempDirectory : sys_get_temp_dir();
        $path = tempnam($directory, 'media-');
        if ($path === false) {
            throw new ServiceUnavailableException('media_processing_unavailable');
        }
        $renamed = $path . '.' . $extension;
        if (!rename($path, $renamed)) {
            @unlink($path);
            throw new ServiceUnavailableException('media_processing_unavailable');
        }

        return $renamed;
    }

    /**
     * @param non-empty-list<string> $command
     * @param string $failureCode code renvoyé sur le champ `file` quand la commande refuse le fichier
     * @return string sortie standard
     */
    private function run(array $command, int $timeout, string $failureCode): string
    {
        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new ServiceUnavailableException('media_processing_unavailable');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $started = time();
        while (true) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]); // vidé pour ne pas bloquer le processus
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (time() - $started > $timeout) {
                proc_terminate($process, 9);
                proc_close($process);
                throw new ServiceUnavailableException('media_processing_unavailable');
            }
            usleep(50_000);
        }
        $stdout .= (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = $status['exitcode'];
        proc_close($process);

        if ($code === 127) {
            throw new ServiceUnavailableException('media_processing_unavailable');
        }
        if ($code !== 0) {
            throw new ValidationException(['file' => [$failureCode]]);
        }

        return $stdout;
    }
}
