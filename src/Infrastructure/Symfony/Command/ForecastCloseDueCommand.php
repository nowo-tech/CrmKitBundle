<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Command;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Application\Forecast\ForecastHousekeeping;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function is_string;
use function sprintf;

/**
 * `nowo:crm-kit:forecast:close-due` (0.17.0, Q-G-9): closes, as the system, the forecast periods that ended
 * `forecast.auto_close_after_days` ago (daily; nothing while the option is null).
 */
#[AsCommand(name: 'nowo:crm-kit:forecast:close-due', description: 'Closes the forecast periods that ended forecast.auto_close_after_days ago (off while the option is null).')]
final class ForecastCloseDueCommand extends Command
{
    /**
     * Wires the housekeeping.
     */
    public function __construct(private readonly ForecastHousekeeping $housekeeping)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Only this tenant');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tenant = $input->getOption('tenant');
        try {
            $only = is_string($tenant) ? new TenantRef($tenant) : null;
        } catch (InvalidArgumentException) {
            $output->writeln('<error>Invalid tenant.</error>');

            return Command::INVALID;
        }
        $closed = $this->housekeeping->closeDue($only);
        $output->writeln($closed === null ? 'Another auto-close is running; nothing done.' : sprintf('forecast periods closed: %d', $closed));

        return Command::SUCCESS;
    }
}
