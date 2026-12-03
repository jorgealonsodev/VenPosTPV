<?php

declare(strict_types=1);

namespace VenPosTPV\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use VenPosTPV\Service\Maintenance\MaintenanceMode;

/**
 * Turns maintenance mode on or off (MaintenanceMode): while it is on only
 * administrators use the TPV, cashiers and print agents get 503 and tpv:cron
 * skips its jobs.
 */
#[AsCommand(name: 'tpv:maintenance', description: 'Turn maintenance mode on or off (only administrators can use the TPV while it is on)')]
final class MaintenanceCommand extends Command
{
    private const USAGE = 'Usage: tpv:maintenance on|off|status';

    public function __construct(private readonly MaintenanceMode $maintenance)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('state', InputArgument::REQUIRED, 'on, off or status');
        $this->setHelp(<<<'HELP'
            on      only administrators (the .env account or an SSO/PIN administrator) can use
                    the TPV; cashiers and print agents get 503 and tpv:cron skips its jobs.
                    When it is already on it keeps the original time.
            off     everyone can use the TPV again.
            status  says whether it is on and since when.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        switch ($input->getArgument('state')) {
            case 'on':
                $output->writeln($this->maintenance->enable('console')
                    ? sprintf('Maintenance mode is on since %s: only administrators can use the TPV.', $this->maintenance->since() ?? '?')
                    : sprintf('Maintenance mode was already on since %s.', $this->maintenance->since() ?? '?'));

                return Command::SUCCESS;
            case 'off':
                $output->writeln($this->maintenance->disable() ? 'Maintenance mode is off.' : 'Maintenance mode was already off.');

                return Command::SUCCESS;
            case 'status':
                $output->writeln($this->maintenance->isOn()
                    ? sprintf('Maintenance mode is on since %s (by %s).', $this->maintenance->since() ?? '?', $this->maintenance->by() ?? '?')
                    : 'Maintenance mode is off.');

                return Command::SUCCESS;
            default:
                $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
                $errorOutput->writeln(self::USAGE);

                return Command::INVALID;
        }
    }
}
