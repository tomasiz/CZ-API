<?php

declare(strict_types=1);

namespace Casamiza\Domain\Knowledge;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Audit\AuditLogInterface;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Property\PropertyMediaRepositoryInterface;
use Casamiza\Domain\Property\PropertyRepositoryInterface;
use Casamiza\Domain\Service\Locales;
use Casamiza\Shared\Exception\ApiException;
use Casamiza\Shared\Exception\ValidationException;
use Casamiza\Shared\TenantContext;

/**
 * Importe des photos et des vidéos préparées en local dans la base de connaissance des logements. Le dossier contient un
 * `manifest.json` :
 *
 *     { "items": [ { "guestyId": "…", "category": "tv" | "Télévision", "file": "dossier/fichier.mov", "label": "Fonctionnement TV" } ] }
 *
 * `category` est la clé d'une catégorie prédéfinie (`parking`, `trash`…) ou le nom français d'une catégorie personnalisée
 * (sans casse, accents ni ponctuation : « Climatisation / Chauffage » = « climatisation-chauffage »). Les fichiers d'un
 * logement et d'une catégorie sont importés dans l'ordre du manifeste, avec le **même traitement qu'un envoi depuis
 * l'interface** (`PropertyKnowledgeService::addMedia` : conversion WebP / MP4, limites, audit). Le tenant est déjà posé dans
 * `TenantContext`.
 *
 * Règles : **tout ou rien par (logement, catégorie)** (un fichier refusé : ceux déjà ajoutés pour ce groupe sont retirés) ;
 * **rejouable** (une catégorie qui contient déjà un média du logement n'est jamais touchée) ; une catégorie personnalisée
 * absente n'est **pas créée** (`unknown_category`) ; la simulation contrôle l'existence, la nature des fichiers et leur taille,
 * mais ne convertit rien (la durée d'une vidéo n'est lue qu'à l'écriture).
 */
final readonly class KnowledgeImportService
{
    public function __construct(
        private PropertyRepositoryInterface $properties,
        private KnowledgeCategoryRepositoryInterface $categories,
        private PropertyMediaRepositoryInterface $media,
        private PropertyKnowledgeService $knowledge,
        private MediaProcessorInterface $processor,
        private AuditLogInterface $audit,
        private TenantContext $tenant,
    ) {}

    /** @return list<KnowledgeImportLine> un par (logement, catégorie), dans l'ordre du manifeste */
    public function import(string $directory, bool $apply): array
    {
        $groups = $this->readManifest(rtrim($directory, '/'));

        $properties = [];
        foreach ($this->properties->all() as $property) {
            $properties[$property->guestyId] = $property;
        }
        $categories = $this->categories->all();

        $lines = [];
        foreach ($groups as $group) {
            $property = $properties[$group['guestyId']] ?? null;
            if ($property === null) {
                $lines[] = new KnowledgeImportLine($group['guestyId'], null, $group['category'], KnowledgeImportLine::UNKNOWN_PROPERTY, count($group['items']));

                continue;
            }
            $category = $this->resolve($group['category'], $categories);
            if ($category === null) {
                $lines[] = new KnowledgeImportLine($group['guestyId'], $property->name, $group['category'], KnowledgeImportLine::UNKNOWN_CATEGORY, count($group['items']));

                continue;
            }
            $lines[] = $this->importGroup($property, $category, $group, $apply);
        }

        return $lines;
    }

    /**
     * @param array{guestyId: string, category: string, items: list<array{file: string, label: ?string}>} $group
     */
    private function importGroup(Property $property, KnowledgeCategory $category, array $group, bool $apply): KnowledgeImportLine
    {
        $count = count($group['items']);
        if ($this->media->countInCategory($property->id, $category->id) > 0) {
            return new KnowledgeImportLine($group['guestyId'], $property->name, $group['category'], KnowledgeImportLine::UNCHANGED, $count);
        }

        $problems = [];
        foreach ($group['items'] as $item) {
            if (!is_file($item['file']) || !is_readable($item['file'])) {
                $problems[] = 'file_not_found';
            } elseif ($this->processor->kind($item['file']) === null) {
                $problems[] = 'unsupported_media_type';
            }
        }
        if ($count > MediaLimits::MAX_PER_CATEGORY) {
            $problems[] = 'too_many_media';
        }
        if ($problems !== []) {
            return new KnowledgeImportLine($group['guestyId'], $property->name, $group['category'], KnowledgeImportLine::INVALID, $count, array_values(array_unique($problems)));
        }
        if (!$apply) {
            return new KnowledgeImportLine($group['guestyId'], $property->name, $group['category'], KnowledgeImportLine::CREATED, $count);
        }

        $added = [];
        try {
            foreach ($group['items'] as $item) {
                $added[] = $this->knowledge->addMedia($property->id, $category->id, $item['file'], (int) filesize($item['file']), $item['label']);
            }
        } catch (ApiException $e) {
            // Tout ou rien : on retire ce qui a déjà été ajouté pour ce groupe.
            foreach ($added as $done) {
                $this->knowledge->removeMedia($property->id, $done->id);
            }
            $code = $e instanceof ValidationException ? ($e->errors()['file'][0] ?? 'invalid_file') : $e->errorCode();

            return new KnowledgeImportLine($group['guestyId'], $property->name, $group['category'], KnowledgeImportLine::INVALID, $count, [$code]);
        }

        $this->audit->recordSystem($this->tenant->id(), 'cli', AuditAction::KnowledgeMediaImported, 'property', $property->id, $property->name, [
            'category' => $category->id,
            'files' => $count,
        ]);

        return new KnowledgeImportLine($group['guestyId'], $property->name, $group['category'], KnowledgeImportLine::CREATED, $count);
    }

    /** @param list<KnowledgeCategory> $categories */
    private function resolve(string $key, array $categories): ?KnowledgeCategory
    {
        $predefined = PredefinedCategory::tryFrom($key);
        $wanted = self::normalize($key);
        foreach ($categories as $category) {
            if ($predefined !== null && $category->predefined === $predefined) {
                return $category;
            }
            if ($category->predefined === null && self::normalize($category->name->in(Locales::DEFAULT)) === $wanted) {
                return $category;
            }
        }

        return null;
    }

    /** Sans casse, accents ni ponctuation : « Climatisation / Chauffage » = « climatisationchauffage ». */
    private static function normalize(string $name): string
    {
        $ascii = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $name);

        return preg_replace('/[^a-z0-9]+/', '', is_string($ascii) ? $ascii : strtolower($name)) ?? '';
    }

    /**
     * @return list<array{guestyId: string, category: string, items: list<array{file: string, label: ?string}>}>
     */
    private function readManifest(string $directory): array
    {
        $json = is_file($directory . '/manifest.json') ? file_get_contents($directory . '/manifest.json') : false;
        $manifest = $json === false ? null : json_decode($json, true);
        if (!is_array($manifest) || !isset($manifest['items']) || !is_array($manifest['items'])) {
            throw new ValidationException(['manifest' => ['invalid_file']]);
        }

        $groups = [];
        foreach ($manifest['items'] as $item) {
            if (!is_array($item) || !is_string($item['guestyId'] ?? null) || !is_string($item['category'] ?? null) || !is_string($item['file'] ?? null)) {
                throw new ValidationException(['manifest' => ['invalid_file']]);
            }
            // Le fichier reste dans le dossier : pas de chemin absolu ni de remontée (`..`).
            if (str_starts_with($item['file'], '/') || str_contains($item['file'], '..')) {
                throw new ValidationException(['manifest' => ['invalid_file']]);
            }
            $label = isset($item['label']) && is_string($item['label']) && trim($item['label']) !== '' ? mb_substr(trim($item['label']), 0, MediaLimits::MAX_LABEL) : null;
            $key = $item['guestyId'] . '|' . $item['category'];
            $groups[$key] ??= ['guestyId' => $item['guestyId'], 'category' => $item['category'], 'items' => []];
            $groups[$key]['items'][] = ['file' => $directory . '/' . $item['file'], 'label' => $label];
        }

        return array_values($groups);
    }
}
