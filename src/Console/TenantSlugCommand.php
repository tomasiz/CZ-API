<?php

declare(strict_types=1);

namespace Casamiza\Console;

use Casamiza\Domain\Tenant\TenantService;
use Casamiza\Shared\Exception\ApiException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'tenant:slug', description: "Change l'adresse publique de la guest-app d'un tenant (<slug>.casamiza.app)")]
final class TenantSlugCommand extends Command
{
    public function __construct(private readonly TenantService $tenants)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Identifiant du tenant')
            ->addOption('slug', null, InputOption::VALUE_REQUIRED, 'Nouveau slug (minuscules, chiffres, tirets)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $tenantId = $input->getOption('tenant');
        $slug = $input->getOption('slug');
        if (!is_string($tenantId) || $tenantId === '' || !is_string($slug) || $slug === '') {
            $io->error('Les options --tenant et --slug sont obligatoires.');

            return Command::INVALID;
        }

        try {
            $tenant = $this->tenants->changeSlug($tenantId, $slug);
        } catch (ApiException $e) {
            $io->error([$e->errorCode(), ...array_map(
                static fn(string $field, array $codes): string => $field . ': ' . implode(', ', $codes),
                array_keys($e->errors()),
                $e->errors(),
            )]);

            return Command::FAILURE;
        }

        $io->success("Tenant « {$tenant->name} » : adresse guest-app {$tenant->slug}. Les liens déjà envoyés avec l'ancien slug ne fonctionnent plus.");

        return Command::SUCCESS;
    }
}
