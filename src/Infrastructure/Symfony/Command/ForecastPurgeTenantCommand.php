<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Command;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Domain\Port\CrmForecastTenantPurgeInterface;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function is_string;
use function sprintf;

/**
 * `nowo:crm-kit:forecast:purge-tenant <tenant>` (0.17.0, R-5): deletes every forecast and goal row of a deleted
 * tenant (operators; the host's backend calls {@see CrmForecastTenantPurgeInterface} itself).
 */
#[AsCommand(name: 'nowo:crm-kit:forecast:purge-tenant', description: 'Deletes every forecast and goal row of a deleted tenant.')]
final class ForecastPurgeTenantCommand extends Command
{
    /**
     * Wires the purge.
     */
    public function __construct(private readonly CrmForecastTenantPurgeInterface $purge)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('tenant', InputArgument::REQUIRED, 'The deleted tenant');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tenant = $input->getArgument('tenant');
        try {
            $ref = new TenantRef(is_string($tenant) ? $tenant : '');
        } catch (InvalidArgumentException) {
            $output->writeln('<error>Invalid tenant.</error>');

            return Command::INVALID;
        }
        $output->writeln(sprintf('forecast rows deleted: %d', $this->purge->purgeTenant($ref)));

        return Command::SUCCESS;
    }
}
