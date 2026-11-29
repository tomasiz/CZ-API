<?php

declare(strict_types=1);

namespace Casamiza\Tests\Knowledge;

use Casamiza\Domain\Knowledge\KnowledgeCategoryPatch;
use Casamiza\Domain\Knowledge\KnowledgeCategoryService;
use Casamiza\Domain\Knowledge\KnowledgeImportLine;
use Casamiza\Domain\Knowledge\KnowledgeImportService;
use Casamiza\Domain\Property\Property;
use Casamiza\Domain\Service\LocalizedText;
use Casamiza\Shared\Exception\ValidationException;
use Casamiza\Tests\Auth\AuthTestCase;

/** `knowledge:import` : manifeste + fichiers, même traitement qu'un envoi, tout ou rien par (logement, catégorie), rejouable. */
final class KnowledgeImportTest extends AuthTestCase
{
    private const GLYCINES = '685d220c1f1a8800139a911e';
    private const CHALET = '685d220c1f1a8800139a9300';

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/knowledge-' . bin2hex(random_bytes(6));
        mkdir($this->directory);

        $this->context->set('tenant-a');
        $this->properties->add(new Property('prop-glycines', self::GLYCINES, null, 'Glycines', '27 rue', 0.0, 0.0, null));
        $this->context->reset();
        $this->context->set('tenant-b');
        $this->properties->add(new Property('prop-chalet', self::CHALET, null, 'Chalet', '1 chemin', 0.0, 0.0, null));
        $this->context->reset();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    /** @param array<string, string> $files nom → contenu */
    private function prepare(array $files, string $manifest): void
    {
        foreach ($files as $name => $content) {
            file_put_contents($this->directory . '/' . $name, $content);
        }
        file_put_contents($this->directory . '/manifest.json', $manifest);
    }

    /** @param list<array<string, string>> $items */
    private function manifest(array $items): string
    {
        return json_encode(['items' => $items], JSON_THROW_ON_ERROR);
    }

    private function createCategory(string $name): string
    {
        $container = $this->app->getContainer();
        self::assertNotNull($container);
        $this->context->set('tenant-a');
        try {
            return $container->get(KnowledgeCategoryService::class)->create(new KnowledgeCategoryPatch(name: new LocalizedText(['fr' => $name]), icon: 'tv'))->id;
        } finally {
            $this->context->reset();
        }
    }

    private function trashId(): string
    {
        $container = $this->app->getContainer();
        self::assertNotNull($container);
        $this->context->set('tenant-a');
        try {
            foreach ($container->get(KnowledgeCategoryService::class)->all() as $category) {
                if ($category->predefined?->value === 'trash') {
                    return $category->id;
                }
            }
        } finally {
            $this->context->reset();
        }

        self::fail('catégorie Poubelles introuvable');
    }

    /** @return list<KnowledgeImportLine> */
    private function importFor(bool $apply, string $tenant = 'tenant-a'): array
    {
        $container = $this->app->getContainer();
        self::assertNotNull($container);
        $this->context->set($tenant);
        try {
            return $container->get(KnowledgeImportService::class)->import($this->directory, $apply);
        } finally {
            $this->context->reset();
        }
    }

    private function countIn(string $categoryId, string $propertyId = 'prop-glycines', string $tenant = 'tenant-a'): int
    {
        $this->context->set($tenant);
        $count = $this->propertyMedia->countInCategory($propertyId, $categoryId);
        $this->context->reset();

        return $count;
    }

    public function testSimulationWritesNothingAndApplyImportsPredefinedAndCustomCategories(): void
    {
        $clim = $this->createCategory('Climatisation/Chauffage');
        $trash = $this->trashId();
        $this->prepare(
            ['a.bin' => 'IMG-a', 'b.bin' => 'VID-b', 'c.bin' => 'IMG-c'],
            $this->manifest([
                ['guestyId' => self::GLYCINES, 'category' => 'trash', 'file' => 'a.bin', 'label' => 'Local poubelle'],
                ['guestyId' => self::GLYCINES, 'category' => 'Climatisation / Chauffage', 'file' => 'b.bin', 'label' => 'Clim'],
                ['guestyId' => self::GLYCINES, 'category' => 'Climatisation / Chauffage', 'file' => 'c.bin', 'label' => 'Chauffage'],
            ]),
        );

        $simulated = $this->importFor(false);
        self::assertSame([KnowledgeImportLine::CREATED, KnowledgeImportLine::CREATED], array_map(static fn(KnowledgeImportLine $l): string => $l->status, $simulated));
        self::assertSame(0, $this->countIn($trash));
        self::assertSame(0, $this->countIn($clim));

        $applied = $this->importFor(true);
        self::assertSame([1, 2], array_map(static fn(KnowledgeImportLine $l): int => $l->files, $applied));
        self::assertSame(1, $this->countIn($trash));
        self::assertSame(2, $this->countIn($clim));

        $this->context->set('tenant-a');
        $items = array_values(array_filter($this->propertyMedia->knowledgeOf('prop-glycines'), static fn($m): bool => $m->categoryId === $clim));
        $this->context->reset();
        self::assertSame(['Clim', 'Chauffage'], array_map(static fn($m): ?string => $m->label, $items));
        self::assertSame([1, 2], array_map(static fn($m): int => $m->position, $items));
        self::assertSame(['video', 'image'], array_map(static fn($m): string => $m->kind->value, $items));
    }

    public function testReplayingNeverTouchesACategoryThatAlreadyHasMedia(): void
    {
        $tv = $this->createCategory('Télévision');
        $this->prepare(['a.bin' => 'IMG-a'], $this->manifest([['guestyId' => self::GLYCINES, 'category' => 'télévision', 'file' => 'a.bin', 'label' => 'TV']]));

        self::assertSame(KnowledgeImportLine::CREATED, $this->importFor(true)[0]->status);
        self::assertSame(KnowledgeImportLine::UNCHANGED, $this->importFor(true)[0]->status);
        self::assertSame(1, $this->countIn($tv));
    }

    public function testAGroupIsAllOrNothing(): void
    {
        $tv = $this->createCategory('Télévision');
        $this->prepare(
            ['a.bin' => 'IMG-a', 'b.bin' => 'BROKEN'],
            $this->manifest([
                ['guestyId' => self::GLYCINES, 'category' => 'Télévision', 'file' => 'a.bin', 'label' => 'Bonne'],
                ['guestyId' => self::GLYCINES, 'category' => 'Télévision', 'file' => 'b.bin', 'label' => 'Cassée'],
            ]),
        );

        $line = $this->importFor(true)[0];
        self::assertSame(KnowledgeImportLine::INVALID, $line->status);
        self::assertSame(['invalid_file'], $line->problems);
        self::assertSame(0, $this->countIn($tv));
    }

    public function testUnknownPropertyUnknownCategoryAndMissingFilesAreReported(): void
    {
        $this->createCategory('Télévision');
        $this->prepare(['a.bin' => 'IMG-a', 'x.bin' => 'texte'], $this->manifest([
            ['guestyId' => 'inconnu', 'category' => 'Télévision', 'file' => 'a.bin'],
            ['guestyId' => self::GLYCINES, 'category' => 'Porte d\'entrée', 'file' => 'a.bin'],
            ['guestyId' => self::GLYCINES, 'category' => 'Télévision', 'file' => 'absent.bin'],
            ['guestyId' => self::GLYCINES, 'category' => 'parking', 'file' => 'x.bin'],
        ]));

        $lines = $this->importFor(false);
        self::assertSame(
            [KnowledgeImportLine::UNKNOWN_PROPERTY, KnowledgeImportLine::UNKNOWN_CATEGORY, KnowledgeImportLine::INVALID, KnowledgeImportLine::INVALID],
            array_map(static fn(KnowledgeImportLine $l): string => $l->status, $lines),
        );
        self::assertSame(['file_not_found'], $lines[2]->problems);
        self::assertSame(['unsupported_media_type'], $lines[3]->problems);
    }

    public function testAnotherTenantsPropertyIsNeverTouched(): void
    {
        $this->createCategory('Télévision');
        $this->prepare(['a.bin' => 'IMG-a'], $this->manifest([['guestyId' => self::CHALET, 'category' => 'Télévision', 'file' => 'a.bin']]));

        self::assertSame(KnowledgeImportLine::UNKNOWN_PROPERTY, $this->importFor(true)[0]->status);
        $this->context->set('tenant-b');
        self::assertSame([], $this->propertyMedia->knowledgeOf('prop-chalet'));
        $this->context->reset();
    }

    public function testAManifestThatLeavesTheFolderIsRefused(): void
    {
        $this->prepare([], $this->manifest([['guestyId' => self::GLYCINES, 'category' => 'parking', 'file' => '../secret.bin']]));

        $this->expectException(ValidationException::class);
        $this->importFor(false);
    }
}
