<?php

declare(strict_types=1);

namespace Casamiza\Domain\Property;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Audit\AuditLogInterface;
use Casamiza\Shared\TenantContext;
use Casamiza\Shared\Transaction;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Importe les photos du chemin d'arrivée préparées en local (un dossier par logement, nommé d'après son identifiant Guesty :
 * `<id Guesty>/1.webp`, `2.webp`…). Le tenant est déjà posé dans `TenantContext` (la commande `arrival:import`).
 *
 * Règles : un dossier est **tout ou rien** (une photo invalide, une numérotation avec un trou : rien n'est écrit pour ce
 * logement) ; chaque logement est indépendant des autres ; rejouable (mêmes fichiers dans le même ordre = `unchanged`) ; un
 * logement absent du dossier n'est **jamais** touché ; les fichiers sont rangés avant la transaction (supprimés si elle échoue)
 * et les anciens supprimés après elle.
 */
final readonly class ArrivalStepsImportService
{
    public const MAX_STEPS = 30;
    public const MAX_BYTES = 2_000_000;
    public const MAX_WIDTH = 2000;
    public const MAX_HEIGHT = 4000;

    public function __construct(
        private PropertyRepositoryInterface $properties,
        private PropertyMediaRepositoryInterface $media,
        private MediaStorageInterface $storage,
        private Transaction $transaction,
        private AuditLogInterface $audit,
        private TenantContext $tenant,
    ) {}

    /** @return list<ArrivalImportLine> un par dossier, dans l'ordre alphabétique */
    public function import(string $directory, bool $apply): array
    {
        $folders = glob(rtrim($directory, '/') . '/*', GLOB_ONLYDIR) ?: [];
        sort($folders);

        $byGuestyId = [];
        foreach ($this->properties->all() as $property) {
            $byGuestyId[$property->guestyId] = $property;
        }

        $lines = [];
        foreach ($folders as $folder) {
            $name = basename($folder);
            $property = $byGuestyId[$name] ?? null;
            if ($property === null) {
                $lines[] = new ArrivalImportLine($name, null, ArrivalImportLine::UNKNOWN_PROPERTY, 0);

                continue;
            }
            $lines[] = $this->importFolder($folder, $name, $property, $apply);
        }

        return $lines;
    }

    private function importFolder(string $folder, string $name, Property $property, bool $apply): ArrivalImportLine
    {
        ['files' => $files, 'problems' => $problems] = $this->read($folder);
        if ($problems !== []) {
            return new ArrivalImportLine($name, $property->name, ArrivalImportLine::INVALID, 0, $problems);
        }

        $existing = $this->media->listFor($property->id, MediaCollection::ArrivalStep);
        $newHashes = array_map(static fn(array $file): string => $file['sha256'], $files);
        $oldHashes = array_map(static fn(PropertyMedia $media): string => $media->sha256, $existing);
        if ($newHashes === $oldHashes) {
            return new ArrivalImportLine($name, $property->name, ArrivalImportLine::UNCHANGED, count($files));
        }
        $status = $existing === [] ? ArrivalImportLine::CREATED : ArrivalImportLine::UPDATED;
        if (!$apply) {
            return new ArrivalImportLine($name, $property->name, $status, count($files));
        }

        $tenantId = $this->tenant->id();
        $stored = [];
        try {
            $rows = [];
            foreach ($files as $index => $file) {
                $path = $this->storage->put($tenantId, $file['content'], 'webp');
                $stored[] = $path;
                $rows[] = new PropertyMedia(
                    Uuid::uuid7()->toString(),
                    $property->id,
                    MediaCollection::ArrivalStep,
                    MediaKind::Image,
                    $index + 1,
                    null,
                    $path,
                    'image/webp',
                    strlen($file['content']),
                    $file['sha256'],
                );
            }
            $this->transaction->run(function () use ($property, $rows, $existing): void {
                $this->media->replace($property->id, MediaCollection::ArrivalStep, $rows);
                $this->audit->recordSystem(
                    $this->tenant->id(),
                    'cli',
                    AuditAction::ArrivalStepsImported,
                    'property',
                    $property->id,
                    $property->name,
                    ['steps' => count($rows), 'replaced' => count($existing)],
                );
            });
        } catch (Throwable $e) {
            foreach ($stored as $path) {
                $this->storage->delete($path);
            }

            throw $e;
        }
        foreach ($existing as $old) {
            $this->storage->delete($old->path);
        }

        return new ArrivalImportLine($name, $property->name, $status, count($files));
    }

    /**
     * Lit et contrôle les photos d'un dossier : `1.webp` à `M.webp` sans trou.
     *
     * @return array{files: list<array{content: string, sha256: string}>, problems: list<string>} photos dans l'ordre des étapes
     *         (vide dès qu'il y a un problème : le dossier est refusé en entier)
     */
    private function read(string $folder): array
    {
        $problems = [];
        $numbers = [];
        foreach (glob($folder . '/*.webp') ?: [] as $file) {
            if (preg_match('/^([1-9][0-9]{0,2})\.webp$/', basename($file), $m) === 1) {
                $numbers[(int) $m[1]] = $file;
            } else {
                $problems[] = 'file_name_invalid';
            }
        }
        ksort($numbers);
        if ($numbers === []) {
            $problems[] = 'no_steps';

            return ['files' => [], 'problems' => $problems];
        }
        if (array_keys($numbers) !== range(1, count($numbers))) {
            $problems[] = 'numbering_not_consecutive';
        }
        if (count($numbers) > self::MAX_STEPS) {
            $problems[] = 'too_many_steps';
        }
        if ($problems !== []) {
            return ['files' => [], 'problems' => $problems];
        }

        $files = [];
        foreach ($numbers as $number => $file) {
            $content = @file_get_contents($file);
            if ($content === false || $content === '') {
                $problems[] = "step_{$number}_unreadable";

                continue;
            }
            if (strlen($content) > self::MAX_BYTES) {
                $problems[] = "step_{$number}_too_large";

                continue;
            }
            $size = @getimagesizefromstring($content);
            if ($size === false || $size[2] !== IMAGETYPE_WEBP) {
                $problems[] = "step_{$number}_not_webp";

                continue;
            }
            if ($size[0] > self::MAX_WIDTH || $size[1] > self::MAX_HEIGHT) {
                $problems[] = "step_{$number}_dimensions_too_large";

                continue;
            }
            $files[] = ['content' => $content, 'sha256' => hash('sha256', $content)];
        }

        return ['files' => $problems === [] ? $files : [], 'problems' => $problems];
    }
}
