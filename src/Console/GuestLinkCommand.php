<?php

declare(strict_types=1);

namespace Casamiza\Console;

use Casamiza\Domain\Guest\GuestAccessService;
use Casamiza\Domain\Reservation\ReservationRepositoryInterface;
use Casamiza\Shared\Exception\ApiException;
use Casamiza\Shared\TenantContext;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'guest:link', description: "Affiche le lien guest-app d'une réservation (l'émet au besoin)")]
final class GuestLinkCommand extends Command
{
    public function __construct(
        private readonly GuestAccessService $access,
        private readonly ReservationRepositoryInterface $reservations,
        private readonly TenantContext $context,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Identifiant du tenant')
            ->addOption('reservation', null, InputOption::VALUE_REQUIRED, 'Identifiant Casamiza ou identifiant Guesty de la réservation')
            ->addOption('regenerate', null, InputOption::VALUE_NONE, "Révoque le lien actif et en émet un nouveau (les liens déjà envoyés cessent de fonctionner)");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $tenantId = $input->getOption('tenant');
        $reference = $input->getOption('reservation');
        if (!is_string($tenantId) || $tenantId === '' || !is_string($reference) || $reference === '') {
            $io->error('Les options --tenant et --reservation sont obligatoires.');

            return Command::INVALID;
        }

        $this->context->set($tenantId);
        $reservation = $this->reservations->find($reference) ?? $this->reservations->findByGuestyId($reference);
        if ($reservation === null) {
            $io->error('reservation_not_found');

            return Command::FAILURE;
        }

        try {
            $link = $input->getOption('regenerate') === true
                ? $this->access->regenerate($reservation->id)
                : $this->access->linkFor($reservation->id);
        } catch (ApiException $e) {
            $io->error($e->errorCode());

            return Command::FAILURE;
        }

        // Le lien est un secret : il va sur la sortie standard, jamais dans un journal.
        $io->writeln($link->url);
        $io->note($link->created ? 'Lien émis.' : 'Lien déjà actif, relu à l\'identique.');

        return Command::SUCCESS;
    }
}
