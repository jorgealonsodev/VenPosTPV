<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\Command;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use VenPosTPV\Command\MaintenanceCommand;
use VenPosTPV\Service\Maintenance\MaintenanceMode;

/** tpv:maintenance on|off|status: one line each; anything else is a usage error. */
final class MaintenanceCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/venpos-maintenance-cmd-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    private function mode(string $now = '2026-12-03T10:00:00+01:00'): MaintenanceMode
    {
        return new MaintenanceMode($this->dir . '/maintenance.json', static fn (): \DateTimeImmutable => new \DateTimeImmutable($now));
    }

    /** @return array{int, string, string} exit code, stdout, stderr */
    private function runCommand(string $argument, ?MaintenanceMode $mode = null): array
    {
        $application = new Application();
        $application->add(new MaintenanceCommand($mode ?? $this->mode()));
        $tester = new CommandTester($application->find('tpv:maintenance'));
        $code = $tester->execute(['state' => $argument], ['capture_stderr_separately' => true]);

        return [$code, $tester->getDisplay(), $tester->getErrorOutput()];
    }

    public function testOnTurnsItOnAndSaysSince(): void
    {
        [$code, $out, $err] = $this->runCommand('on');

        self::assertSame(Command::SUCCESS, $code);
        self::assertSame("Maintenance mode is on since 2026-12-03T10:00:00+01:00: only administrators can use the TPV.\n", $out);
        self::assertSame('', $err);
        self::assertTrue($this->mode()->isOn());
        self::assertSame('console', $this->mode()->by());
    }

    public function testOnWhenAlreadyOnKeepsTheOriginalSince(): void
    {
        $this->runCommand('on', $this->mode('2026-12-03T10:00:00+01:00'));

        [$code, $out] = $this->runCommand('on', $this->mode('2026-12-03T12:00:00+01:00'));

        self::assertSame(Command::SUCCESS, $code);
        self::assertSame("Maintenance mode was already on since 2026-12-03T10:00:00+01:00.\n", $out);
        self::assertSame('2026-12-03T10:00:00+01:00', $this->mode()->since());
    }

    public function testOffTurnsItOff(): void
    {
        $this->runCommand('on');

        [$code, $out] = $this->runCommand('off');

        self::assertSame(Command::SUCCESS, $code);
        self::assertSame("Maintenance mode is off.\n", $out);
        self::assertFalse($this->mode()->isOn());
        self::assertSame("Maintenance mode was already off.\n", $this->runCommand('off')[1]);
    }

    public function testStatusSaysTheState(): void
    {
        self::assertSame([Command::SUCCESS, "Maintenance mode is off.\n", ''], $this->runCommand('status'));

        $this->runCommand('on');

        self::assertSame([Command::SUCCESS, "Maintenance mode is on since 2026-12-03T10:00:00+01:00 (by console).\n", ''], $this->runCommand('status'));
    }

    public function testAnInvalidArgumentIsAUsageError(): void
    {
        [$code, $out, $err] = $this->runCommand('maybe');

        self::assertSame(Command::INVALID, $code);
        self::assertSame('', $out);
        self::assertSame("Usage: tpv:maintenance on|off|status\n", $err);
        self::assertFalse($this->mode()->isOn());
    }
}
