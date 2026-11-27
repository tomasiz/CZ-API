<?php

declare(strict_types=1);

namespace Casamiza\Tests\Guest;

use Casamiza\Domain\Audit\AuditAction;
use Casamiza\Domain\Property\ArrivalImportLine;
use Casamiza\Domain\Property\ArrivalStepsImportService;
use Casamiza\Domain\Property\MediaCollection;
use Casamiza\Domain\Property\Property;
use Casamiza\Tests\Auth\AuthTestCase;
use Casamiza\Tests\Support\Webp;

/** `arrival:import` : un dossier par logement (`<id Guesty>/1.webp`…), tout ou rien par logement, rejouable. */
final class ArrivalStepsImportTest extends AuthTestCase
{
    private const GLYCINES = '685d220c1f1a8800139a911e';
    private const CASA = '685d220c1f1a8800139a9200';

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/arrival-' . bin2hex(random_bytes(6));
        mkdir($this->directory);

        $this->context->set('tenant-a');
        $this->properties->add(new Property('prop-glycines', self::GLYCINES, null, 'Glycines', '27 rue', 0.0, 0.0, null));
        $this->properties->add(new Property('prop-casa', self::CASA, null, 'Casa Lara', '1 rue', 0.0, 0.0, null));
        $this->context->reset();
        $this->context->set('tenant-b');
        $this->properties->add(new Property('prop-b', '685d220c1f1a8800139a9300', null, 'Chalet', '2 rue', 0.0, 0.0, null));
        $this->context->reset();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->directory . '/*', GLOB_ONLYDIR) ?: [] as $folder) {
            rmdir($folder);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    /** @param list<int> $shades une photo par valeur, numérotée à partir de 1 */
    private function folder(string $name, array $shades): void
    {
        mkdir($this->directory . '/' . $name);
        foreach ($shades as $index => $shade) {
            file_put_contents($this->directory . '/' . $name . '/' . ($index + 1) . '.webp', Webp::bytes($shade));
        }
    }

    /** @return list<ArrivalImportLine> */
    private function importFor(bool $apply, string $tenant = 'tenant-a'): array
    {
        $container = $this->app->getContainer();
        self::assertNotNull($container);
        $this->context->set($tenant);
        try {
            return $container->get(ArrivalStepsImportService::class)->import($this->directory, $apply);
        } finally {
            $this->context->reset();
        }
    }

    private function stepsOf(string $propertyId, string $tenant = 'tenant-a'): int
    {
        $this->context->set($tenant);
        $count = $this->propertyMedia->countFor($propertyId, MediaCollection::ArrivalStep);
        $this->context->reset();

        return $count;
    }

    public function testASimulationWritesNothing(): void
    {
        $this->folder(self::GLYCINES, [10, 20, 30]);

        $lines = $this->importFor(false);

        self::assertSame([ArrivalImportLine::CREATED], array_map(static fn(ArrivalImportLine $l): string => $l->status, $lines));
        self::assertSame(3, $lines[0]->steps);
        self::assertSame(0, $this->stepsOf('prop-glycines'));
        self::assertSame([], $this->mediaStorage->files);
        self::assertSame([], $this->audit->entries);
    }

    public function testApplyStoresThePhotosInOrderAndAuditsIt(): void
    {
        $this->folder(self::GLYCINES, [10, 20, 30]);

        $lines = $this->importFor(true);

        self::assertSame(ArrivalImportLine::CREATED, $lines[0]->status);
        self::assertSame(3, $this->stepsOf('prop-glycines'));
        self::assertCount(3, $this->mediaStorage->files);
        $this->context->set('tenant-a');
        $second = $this->propertyMedia->find('prop-glycines', MediaCollection::ArrivalStep, 2);
        $this->context->reset();
        self::assertNotNull($second);
        self::assertNull($second->label);
        self::assertSame(Webp::bytes(20), $this->mediaStorage->read($second->path));
        self::assertCount(1, $this->audit->entries);
        self::assertSame(AuditAction::ArrivalStepsImported, $this->audit->entries[0]->action);
    }

    public function testReplayingTheSameFilesChangesNothing(): void
    {
        $this->folder(self::GLYCINES, [10, 20]);
        $this->importFor(true);
        $files = $this->mediaStorage->files;

        $lines = $this->importFor(true);

        self::assertSame(ArrivalImportLine::UNCHANGED, $lines[0]->status);
        self::assertSame($files, $this->mediaStorage->files);
        self::assertCount(1, $this->audit->entries);
    }

    public function testAChangedFolderReplacesTheStepsAndDeletesTheOldFiles(): void
    {
        $this->folder(self::GLYCINES, [10, 20, 30]);
        $this->importFor(true);

        // Le dossier est refait avec deux photos seulement.
        foreach (glob($this->directory . '/' . self::GLYCINES . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory . '/' . self::GLYCINES);
        $this->folder(self::GLYCINES, [10, 99]);

        $lines = $this->importFor(true);

        self::assertSame(ArrivalImportLine::UPDATED, $lines[0]->status);
        self::assertSame(2, $this->stepsOf('prop-glycines'));
        self::assertCount(2, $this->mediaStorage->files);
    }

    public function testAFolderWithAGapInTheNumberingIsRefusedAndNothingIsWritten(): void
    {
        mkdir($this->directory . '/' . self::GLYCINES);
        file_put_contents($this->directory . '/' . self::GLYCINES . '/1.webp', Webp::bytes(10));
        file_put_contents($this->directory . '/' . self::GLYCINES . '/3.webp', Webp::bytes(30));

        $lines = $this->importFor(true);

        self::assertSame(ArrivalImportLine::INVALID, $lines[0]->status);
        self::assertSame(['numbering_not_consecutive'], $lines[0]->problems);
        self::assertSame(0, $this->stepsOf('prop-glycines'));
        self::assertSame([], $this->mediaStorage->files);
    }

    public function testAFileThatIsNotAWebpRefusesTheWholeFolderButNotTheOthers(): void
    {
        mkdir($this->directory . '/' . self::GLYCINES);
        file_put_contents($this->directory . '/' . self::GLYCINES . '/1.webp', Webp::bytes(10));
        file_put_contents($this->directory . '/' . self::GLYCINES . '/2.webp', '<?php echo 1;');
        $this->folder(self::CASA, [50]);

        $lines = $this->importFor(true);

        $byFolder = [];
        foreach ($lines as $line) {
            $byFolder[$line->folder] = $line;
        }
        self::assertSame(ArrivalImportLine::INVALID, $byFolder[self::GLYCINES]->status);
        self::assertSame(['step_2_not_webp'], $byFolder[self::GLYCINES]->problems);
        self::assertSame(ArrivalImportLine::CREATED, $byFolder[self::CASA]->status);
        self::assertSame(0, $this->stepsOf('prop-glycines'));
        self::assertSame(1, $this->stepsOf('prop-casa'));
    }

    public function testAnUnknownFolderIsReportedAndIgnored(): void
    {
        $this->folder('000000000000000000000000', [10]);

        $lines = $this->importFor(true);

        self::assertSame(ArrivalImportLine::UNKNOWN_PROPERTY, $lines[0]->status);
        self::assertSame([], $this->mediaStorage->files);
    }

    public function testAPropertyOfAnotherTenantIsUnknown(): void
    {
        // Le logement du tenant B existe, mais l'import tourne pour le tenant A.
        $this->folder('685d220c1f1a8800139a9300', [10]);

        $lines = $this->importFor(true);

        self::assertSame(ArrivalImportLine::UNKNOWN_PROPERTY, $lines[0]->status);
        self::assertSame(0, $this->stepsOf('prop-b', 'tenant-b'));
    }

    public function testAFolderAbsentFromTheDirectoryIsNeverTouched(): void
    {
        $this->folder(self::GLYCINES, [10]);
        $this->importFor(true);

        // Un second import sans le dossier des Glycines : ses étapes restent.
        foreach (glob($this->directory . '/' . self::GLYCINES . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory . '/' . self::GLYCINES);
        $this->folder(self::CASA, [50]);
        $this->importFor(true);

        self::assertSame(1, $this->stepsOf('prop-glycines'));
        self::assertSame(1, $this->stepsOf('prop-casa'));
    }
}
