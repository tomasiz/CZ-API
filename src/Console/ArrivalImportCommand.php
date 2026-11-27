<?php

declare(strict_types=1);

namespace Casamiza\Console;

use Casamiza\Domain\Property\ArrivalImportLine;
use Casamiza\Domain\Property\ArrivalStepsImportService;
use Casamiza\Shared\TenantContext;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Importe les photos du chemin d'arrivée préparées en local (`Arrival_photos/<id Guesty>/N.webp`). Simulation par défaut,
 * `--apply` pour écrire. Même commande en local et en production (le dossier est envoyé en prod par `rsync`).
 */
#[AsCommand(name: 'arrival:import', description: "Importe les photos du chemin d'arrivée d'un dossier (simulation par défaut)")]
final class ArrivalImportCommand extends Command
{
    public function __construct(
        private readonly ArrivalStepsImportService $import,
        private readonly TenantContext $context,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Identifiant du tenant')
            ->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Dossier contenant un sous-dossier par logement (id Guesty)')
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
        } finally {
            $this->context->reset();
        }

        $counts = [];
        foreach ($lines as $line) {
            $counts[$line->status] = ($counts[$line->status] ?? 0) + 1;
            if ($line->status === ArrivalImportLine::UNCHANGED) {
                continue;
            }
            $io->writeln(sprintf(
                '%-26s %-18s %2d étapes %s',
                $line->propertyName ?? $line->folder,
                $line->status,
                $line->steps,
                $line->problems === [] ? '' : implode(', ', $line->problems),
            ));
        }
        $io->newLine();
        $io->writeln(($apply ? 'Écrit' : 'Simulation (rien n\'est écrit)') . ' : ' . json_encode($counts, JSON_THROW_ON_ERROR));

        return in_array(ArrivalImportLine::INVALID, array_keys($counts), true) ? Command::FAILURE : Command::SUCCESS;
    }
}
