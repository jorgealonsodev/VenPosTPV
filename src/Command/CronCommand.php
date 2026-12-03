<?php

declare(strict_types=1);

namespace VenPosTPV\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\Output;
use Symfony\Component\Console\Output\OutputInterface;
use VenPosTPV\Service\Cron\CronJob;
use VenPosTPV\Service\Cron\CronJobOutcome;
use VenPosTPV\Service\Cron\CronRunner;
use VenPosTPV\Service\Maintenance\MaintenanceMode;

/**
 * The single scheduled task: the hosting panel runs it every minute and it
 * launches the existing commands that are due (uploads and stock every run, the
 * full catalog, customers and the backup once a night).
 *
 * Each failed job is one line on STDERR (what panels set to mail only errors
 * send) and the exit code is 1. A minute job failing for a transient reason (the
 * database or the shop briefly unreachable) is not reported until it has lasted
 * 5 minutes (CronRunner): meanwhile it writes nothing to STDERR, keeps exit code 0
 * and, in verbose mode, prints a "Tolerated" line on stdout.
 *
 * While maintenance mode is on (tpv:maintenance) it runs only the jobs that stay in
 * the TPV (CronRunner::RUNS_DURING_MAINTENANCE: the fiscal journal and the backup)
 * and skips the ones that talk to the shop: one line on stdout says so, and
 * maintenance itself writes nothing on STDERR (a local job that fails is still reported).
 */
#[AsCommand(name: 'tpv:cron', description: 'Run the scheduled jobs that are due (schedule it every minute)')]
final class CronCommand extends Command
{
    public function __construct(
        private readonly CronRunner $runner,
        private readonly ?MaintenanceMode $maintenance = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (\function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $maintenance = (bool) $this->maintenance?->isOn();
        if ($maintenance) {
            $shopJobs = array_values(array_filter(
                array_map(static fn (CronJob $job): string => $job->id, CronRunner::jobs()),
                static fn (string $id): bool => !\in_array($id, CronRunner::RUNS_DURING_MAINTENANCE, true),
            ));
            $output->writeln('Maintenance mode is on: the shop jobs (' . implode(', ', $shopJobs) . ') are skipped.');
        }

        $report = $this->runner->run(fn (CronJob $job): CronJobOutcome => $this->launch($job, $output), maintenance: $maintenance);

        if ($output->isVerbose()) {
            $waiting = $report->skipped() !== [] ? $this->heldBackByTheFiscalJournal() : [];
            foreach ($report->skipped() as $id) {
                // A job held back by the fiscal journal guard (CronRunner::RUNS_WHILE_JOURNAL_BLOCKED) says why.
                $output->writeln(isset($waiting[$id])
                    ? "Skipped {$id}: " . CronRunner::BLOCKED_BY_FISCAL_JOURNAL
                    : "Skipped {$id}: still running from an earlier run (or another nightly job is).");
            }
            foreach ($report->tolerated() as $id) {
                $output->writeln("Tolerated {$id}: transient failure, reported if it lasts 5 minutes: " . ($report->errors()[$id] ?? ''), OutputInterface::OUTPUT_RAW);
            }
        }

        // Panels set to mail only errors send what goes to STDERR: one line per failed job.
        if ($report->failed()) {
            $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $jobs = [];
            foreach (CronRunner::jobs() as $job) {
                $jobs[$job->id] = $job;
            }
            foreach ($report->failures() as $id) {
                $commandLine = isset($jobs[$id]) ? $jobs[$id]->commandLine() : $id;
                $errorOutput->writeln("tpv:cron: {$id} ({$commandLine}) failed: " . ($report->errors()[$id] ?? ''), OutputInterface::OUTPUT_RAW);
            }
        }

        return $report->failed() ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * The jobs whose stored state says they wait for the fiscal journal guard: the
     * runner writes that state when it holds a job back, and replaces it when the job runs.
     *
     * @return array<string, true>
     */
    private function heldBackByTheFiscalJournal(): array
    {
        try {
            $jobs = $this->runner->status()['jobs'];
        } catch (\Throwable) {
            return [];
        }
        $waiting = [];
        foreach ($jobs as $job) {
            if ($job['last_error'] === CronRunner::BLOCKED_BY_FISCAL_JOURNAL) {
                $waiting[$job['id']] = true;
            }
        }

        return $waiting;
    }

    private function launch(CronJob $job, OutputInterface $output): CronJobOutcome
    {
        $jobInput = new ArrayInput($job->arguments);
        $jobInput->setInteractive(false);
        $tee = new class($output) extends Output {
            public string $buffer = '';

            public function __construct(private readonly OutputInterface $inner)
            {
                parent::__construct($inner->getVerbosity(), false);
            }

            protected function doWrite(string $message, bool $newline): void
            {
                $this->buffer .= $message . ($newline ? \PHP_EOL : '');
                $this->inner->write($message, $newline, OutputInterface::OUTPUT_RAW);
            }
        };

        try {
            $command = $this->getApplication()?->find($job->command)
                ?? throw new \LogicException("The command {$job->command} is not available.");
            $exitCode = $command->run($jobInput, $tee);
        } catch (\Throwable $e) {
            // The runner records it as the job's error; the panel's log shows it too.
            $output->writeln("<error>{$job->command}: {$e->getMessage()}</error>");

            throw $e;
        }

        return new CronJobOutcome($exitCode, $tee->buffer);
    }
}
