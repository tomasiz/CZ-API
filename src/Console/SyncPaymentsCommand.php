<?php

declare(strict_types=1);

namespace Casamiza\Console;

use Casamiza\Domain\Integration\IntegrationService;
use Casamiza\Domain\Integration\Provider;
use Casamiza\Domain\Order\OrderRepositoryInterface;
use Casamiza\Domain\Order\PaymentReconciler;
use Casamiza\Domain\Tenant\TenantRepositoryInterface;
use Casamiza\Shared\Exception\ApiException;
use Casamiza\Shared\TenantContext;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Rattrapage des webhooks perdus : relit chez Stripe les commandes en attente dont l'échéance est passée, pour chaque tenant
 * qui a Stripe. Cron (CloudPanel), toutes les 15 minutes : `*\/15 * * * * bin/php bin/console sync:payments`.
 */
#[AsCommand(name: 'sync:payments', description: 'Relit chez Stripe les paiements restés en attente (tous les tenants)')]
final class SyncPaymentsCommand extends Command
{
    public function __construct(
        private readonly TenantRepositoryInterface $tenants,
        private readonly TenantContext $context,
        private readonly IntegrationService $integrations,
        private readonly OrderRepositoryInterface $orders,
        private readonly PaymentReconciler $payments,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $failures = 0;
        foreach ($this->tenants->idsWithIntegration(Provider::Stripe) as $tenantId) {
            $this->context->reset();
            $this->context->set($tenantId);
            try {
                $secretKey = $this->integrations->values(Provider::Stripe->value)['secretKey'] ?? '';
                $counts = [];
                foreach ($this->orders->awaitingWithSession($this->clock->now()) as $order) {
                    $outcome = $this->payments->reconcile($order, $secretKey)->value;
                    $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
                }
                $output->writeln($tenantId . ' : ' . ($counts === [] ? 'rien en attente' : (string) json_encode($counts)));
            } catch (ApiException $e) {
                $failures++;
                $this->logger->error('payments_sync_failed', ['code' => $e->errorCode()]);
                $output->writeln(sprintf('%s : échec (%s)', $tenantId, $e->errorCode()));
            } catch (Throwable $e) {
                $failures++;
                $this->logger->error('payments_sync_failed', ['exception' => $e::class]);
                $output->writeln(sprintf('%s : échec (internal_error)', $tenantId));
            }
        }
        $this->context->reset();

        return $failures === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
