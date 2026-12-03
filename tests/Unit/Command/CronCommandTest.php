<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\Command;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use VenPosTPV\Command\CronCommand;
use VenPosTPV\Service\Cron\CronLock;
use VenPosTPV\Service\Cron\CronRunner;
use VenPosTPV\Service\Cron\CronStateStore;
use VenPosTPV\Service\Fiscal\Journal\FiscalJournalGuardCache;
use VenPosTPV\Service\Maintenance\MaintenanceMode;

/** tpv:cron runs the existing commands that are due (odd/tasks/single-cron-task.md). */
final class CronCommandTest extends TestCase
{
    private string $lockDir;

    /** @var list<string> command name and its options, per run */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->lockDir = sys_get_temp_dir() . '/venpos-cron-cmd-' . bin2hex(random_bytes(6));
        mkdir($this->lockDir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->lockDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->lockDir);
    }

    /**
     * @param array<string, int> $exitCodes per command name; 0 when absent
     * @param list<string>       $missing   commands the application does not have
     * @param array<string, string> $failureLines the last line a failing command prints, per command name
     */
    private function tester(array $exitCodes = [], array $missing = [], ?FiscalJournalGuardCache $journalGuard = null, array $failureLines = [], ?MaintenanceMode $maintenance = null): CommandTester
    {
        // A file, not ':memory:': the runner closes the connection between jobs.
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->lockDir . '/state-' . bin2hex(random_bytes(4)) . '.sqlite']);
        $connection->executeStatement('CREATE TABLE app_setting (name VARCHAR(64) PRIMARY KEY, value TEXT)');
        $runner = new CronRunner(new CronStateStore($connection), new CronLock($this->lockDir), 'Europe/Madrid', journalGuard: $journalGuard);

        $application = new Application();
        foreach (['tpv:fiscal:journal', 'tpv:sync:outbox', 'tpv:catalog:sync', 'tpv:customers:sync', 'tpv:backup:database'] as $name) {
            if (!\in_array($name, $missing, true)) {
                $application->add($this->fakeCommand($name, $exitCodes[$name] ?? 0, $failureLines[$name] ?? "{$name} failed: shop unreachable"));
            }
        }
        $application->add(new CronCommand($runner, $maintenance));

        return new CommandTester($application->find('tpv:cron'));
    }

    private function fakeCommand(string $name, int $exitCode, string $failureLine): Command
    {
        $command = new Command($name);
        $command->addOption('full', null, InputOption::VALUE_NONE);
        $command->addOption('stock-only', null, InputOption::VALUE_NONE);
        $command->setCode(function (InputInterface $input, OutputInterface $output) use ($name, $exitCode, $failureLine): int {
            $options = array_keys(array_filter(['--full' => $input->getOption('full'), '--stock-only' => $input->getOption('stock-only')]));
            $this->calls[] = trim($name . ' ' . implode(' ', $options));
            $output->writeln("{$name} says hello");
            if ($exitCode !== 0) {
                $output->writeln($failureLine);
            }

            return $exitCode;
        });

        return $command;
    }

    public function testAFirstRunLaunchesEveryCommandWithItsOptionsAndShowsTheirOutput(): void
    {
        $tester = $this->tester();

        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame([
            'tpv:fiscal:journal',
            'tpv:sync:outbox',
            'tpv:catalog:sync --stock-only',
            'tpv:catalog:sync --full',
            'tpv:customers:sync',
            'tpv:backup:database',
        ], $this->calls);
        $display = $tester->getDisplay();
        foreach (['tpv:fiscal:journal', 'tpv:sync:outbox', 'tpv:catalog:sync', 'tpv:customers:sync', 'tpv:backup:database'] as $name) {
            self::assertStringContainsString("{$name} says hello", $display);
        }
    }

    public function testAFailingJobGivesExitCodeOneAndTheOthersStillRun(): void
    {
        $tester = $this->tester(['tpv:sync:outbox' => 1]);

        $tester->execute([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertCount(6, $this->calls);
        self::assertStringContainsString('tpv:sync:outbox failed: shop unreachable', $tester->getDisplay());
    }

    public function testASkippedJobIsReportedOnlyInVerboseMode(): void
    {
        $held = fopen($this->lockDir . '/cron-stock.lock', 'c');
        self::assertTrue(flock($held, LOCK_EX | LOCK_NB));

        try {
            $quiet = $this->tester();
            $quiet->execute([]);
            self::assertStringNotContainsString('Skipped', $quiet->getDisplay());

            $verbose = $this->tester();
            $verbose->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
            self::assertSame(Command::SUCCESS, $verbose->getStatusCode());
            self::assertStringContainsString('Skipped stock', $verbose->getDisplay());
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
        self::assertNotContains('tpv:catalog:sync --stock-only', $this->calls);
    }

    public function testAJobHeldBackByTheFiscalJournalGuardSaysSoInVerboseModeNotThatItIsStillRunning(): void
    {
        $guard = $this->createMock(FiscalJournalGuardCache::class);
        $guard->method('blocks')->willReturn(true);
        $tester = $this->tester([], [], $guard);

        $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        $display = $tester->getDisplay();
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Skipped customers: ' . CronRunner::BLOCKED_BY_FISCAL_JOURNAL, $display);
        self::assertStringNotContainsString('Skipped customers: still running', $display);
        self::assertNotContains('tpv:customers:sync', $this->calls);
        self::assertContains('tpv:sync:outbox', $this->calls, 'the jobs that are safe while blocked still run');
    }

    public function testEachFailedJobIsWrittenToTheErrorOutputForThePanelsErrorMail(): void
    {
        $tester = $this->tester(['tpv:sync:outbox' => 1, 'tpv:catalog:sync' => 1]);

        $tester->execute([], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(
            "tpv:cron: outbox (tpv:sync:outbox) failed: tpv:sync:outbox failed: shop unreachable\n"
            . "tpv:cron: stock (tpv:catalog:sync --stock-only) failed: tpv:catalog:sync failed: shop unreachable\n"
            . "tpv:cron: catalog (tpv:catalog:sync --full) failed: tpv:catalog:sync failed: shop unreachable\n",
            str_replace(\PHP_EOL, "\n", $tester->getErrorOutput())
        );
        self::assertStringContainsString('tpv:sync:outbox failed: shop unreachable', $tester->getDisplay(), 'the command\'s own output still shows');
    }

    public function testWhenNothingFailsNothingIsWrittenToTheErrorOutput(): void
    {
        $tester = $this->tester();

        $tester->execute([], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame('', $tester->getErrorOutput());
    }

    public function testAMissingCommandIsThatJobsFailureAndTheOthersStillRun(): void
    {
        $tester = $this->tester([], ['tpv:customers:sync']);

        $tester->execute([], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(['tpv:fiscal:journal', 'tpv:sync:outbox', 'tpv:catalog:sync --stock-only', 'tpv:catalog:sync --full', 'tpv:backup:database'], $this->calls);
        self::assertStringContainsString('tpv:cron: customers (tpv:customers:sync) failed: ', $tester->getErrorOutput());
        self::assertStringContainsString('tpv:customers:sync', $tester->getDisplay());
    }

    public function testABriefTransientFailureIsNotWrittenToTheErrorOutputAndOnlyShownInVerboseMode(): void
    {
        $error = 'Outbox sync failed: An exception occurred in the driver: SQLSTATE[HY000] [2002] No such file or directory';

        $quiet = $this->tester(['tpv:sync:outbox' => 1], [], null, ['tpv:sync:outbox' => $error]);
        $quiet->execute([], ['capture_stderr_separately' => true]);
        self::assertSame(Command::SUCCESS, $quiet->getStatusCode());
        self::assertSame('', $quiet->getErrorOutput());
        self::assertStringNotContainsString('Tolerated', $quiet->getDisplay());

        // The second run is still within the five minutes of the streak the first one started.
        $verbose = $this->tester(['tpv:sync:outbox' => 1], [], null, ['tpv:sync:outbox' => $error]);
        $verbose->execute([], ['capture_stderr_separately' => true, 'verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        self::assertSame(Command::SUCCESS, $verbose->getStatusCode());
        self::assertSame('', $verbose->getErrorOutput());
        self::assertStringContainsString("Tolerated outbox: transient failure, reported if it lasts 5 minutes: {$error}", $verbose->getDisplay());
    }

    private function maintenance(bool $on): MaintenanceMode
    {
        $mode = new MaintenanceMode($this->lockDir . '/maintenance.json');
        if ($on) {
            $mode->enable('Admin');
        }

        return $mode;
    }

    public function testWhileMaintenanceIsOnOnlyTheLocalJobsRunAndNothingIsWrittenToTheErrorOutput(): void
    {
        $tester = $this->tester([], [], null, [], $this->maintenance(true));

        $tester->execute([], ['capture_stderr_separately' => true, 'verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(['tpv:fiscal:journal', 'tpv:backup:database'], $this->calls, 'the fiscal journal and the backup only touch the TPV');
        $display = $tester->getDisplay();
        self::assertStringStartsWith("Maintenance mode is on: the shop jobs (outbox, stock, catalog, customers) are skipped.\n", $display);
        self::assertSame(1, substr_count($display, 'Maintenance'));
        self::assertStringNotContainsString('Skipped', $display);
        self::assertSame('', $tester->getErrorOutput());
    }

    public function testAFailingLocalJobDuringMaintenanceIsStillReported(): void
    {
        $tester = $this->tester(['tpv:backup:database' => 1], [], null, [], $this->maintenance(true));

        $tester->execute([], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("tpv:cron: backup (tpv:backup:database) failed: tpv:backup:database failed: shop unreachable\n", str_replace(\PHP_EOL, "\n", $tester->getErrorOutput()));
    }

    public function testWithMaintenanceOffTheJobsRunAsBefore(): void
    {
        $tester = $this->tester([], [], null, [], $this->maintenance(false));

        $tester->execute([], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(['tpv:fiscal:journal', 'tpv:sync:outbox', 'tpv:catalog:sync --stock-only', 'tpv:catalog:sync --full', 'tpv:customers:sync', 'tpv:backup:database'], $this->calls);
        self::assertStringNotContainsString('Maintenance', $tester->getDisplay());
        self::assertSame('', $tester->getErrorOutput());
    }
}
