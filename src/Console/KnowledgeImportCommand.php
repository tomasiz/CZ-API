<?php

declare(strict_types=1);

namespace Casamiza\Console;

use Casamiza\Domain\Knowledge\KnowledgeImportLine;
use Casamiza\Domain\Knowledge\KnowledgeImportService;
use Casamiza\Shared\Exception\ApiException;
use Casamiza\Shared\TenantContext;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Importe des photos et vidéos préparées en local (dossier avec un `manifest.json`) dans la base de connaissance des
 * logements. Simulation par défaut, `--apply` pour écrire. Même commande en local et en production.
 */
#[AsCommand(name: 'knowledge:import', description: 'Importe des médias dans la base de connaissance des logements (simulation par défaut)')]
final class KnowledgeImportCommand extends Command
{
    public function __construct(
        private readonly KnowledgeImportService $import,
        private readonly TenantContext $context,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Identifiant du tenant')
            ->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Dossier contenant manifest.json et les fichiers')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Écrit réellement (sinon simulation)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $tenant = $input->getOption('tenant');
        $directory = $input->getOption('dir');
        if (!is_string($tenant) || $tenant === '' || !is_string($directory) || !is_dir($directory)) {
            $io->error('Les options --tenant et --dir (un dossier existant) sont obligatoires.');

            return Command::INVALID;
        }
        $apply = $input->getOption('apply') === true;

        $this->context->reset();
        $this->context->set($tenant);
        try {
            $lines = $this->import->import($directory, $apply);
        } catch (ApiException $e) {
            $io->error('Manifeste illisible : ' . $e->errorCode());

            return Command::FAILURE;
        } finally {
            $this->context->reset();
        }

        $counts = [];
        foreach ($lines as $line) {
            $counts[$line->status] = ($counts[$line->status] ?? 0) + 1;
            $io->writeln(sprintf(
                '%-22s %-26s %-18s %2d fichier(s) %s',
                $line->propertyName ?? $line->guestyId,
                $line->category,
                $line->status,
                $line->files,
                $line->problems === [] ? '' : implode(', ', $line->problems),
            ));
        }
        $io->newLine();
        $io->writeln(($apply ? 'Écrit' : 'Simulation (rien n\'est écrit)') . ' : ' . json_encode($counts, JSON_THROW_ON_ERROR));

        $failed = array_intersect(array_keys($counts), [KnowledgeImportLine::INVALID, KnowledgeImportLine::UNKNOWN_PROPERTY, KnowledgeImportLine::UNKNOWN_CATEGORY]);

        return $failed === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
