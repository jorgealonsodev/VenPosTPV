<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\Service\Maintenance;

use PHPUnit\Framework\TestCase;
use VenPosTPV\Service\Maintenance\MaintenanceMode;

/** Maintenance mode: a file under var/, absent = off, readable without the database. */
final class MaintenanceModeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/venpos-maintenance-' . bin2hex(random_bytes(6));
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

    public function testWithoutTheFileItIsOff(): void
    {
        $mode = $this->mode();

        self::assertFalse($mode->isOn());
        self::assertNull($mode->since());
        self::assertNull($mode->by());
    }

    public function testEnablingWritesTheFileWithSinceAndBy(): void
    {
        self::assertTrue($this->mode()->enable('Admin'));

        $mode = $this->mode();
        self::assertTrue($mode->isOn());
        self::assertSame('2026-12-03T10:00:00+01:00', $mode->since());
        self::assertSame('Admin', $mode->by());
        self::assertSame(['since' => '2026-12-03T10:00:00+01:00', 'by' => 'Admin'], json_decode((string) file_get_contents($this->dir . '/maintenance.json'), true));
        self::assertSame([$this->dir . '/maintenance.json'], glob($this->dir . '/*'), 'no temporary file left');
    }

    public function testEnablingTwiceKeepsTheOriginalSince(): void
    {
        $this->mode('2026-12-03T10:00:00+01:00')->enable('Admin');

        self::assertFalse($this->mode('2026-12-03T11:30:00+01:00')->enable('Otro'));
        self::assertSame('2026-12-03T10:00:00+01:00', $this->mode()->since());
        self::assertSame('Admin', $this->mode()->by());
    }

    public function testDisablingRemovesTheFile(): void
    {
        $this->mode()->enable(null);

        self::assertTrue($this->mode()->disable());
        self::assertFalse($this->mode()->isOn());
        self::assertFileDoesNotExist($this->dir . '/maintenance.json');
        self::assertFalse($this->mode()->disable(), 'already off');
    }

    public function testAnUnreadableFileStillMeansOn(): void
    {
        file_put_contents($this->dir . '/maintenance.json', 'not json');

        $mode = $this->mode();
        self::assertTrue($mode->isOn(), 'the file is the switch: whatever is in it, the TPV stays closed');
        self::assertNull($mode->since());
    }

    public function testEnablingFailsLoudlyWhenTheFolderIsMissing(): void
    {
        $mode = new MaintenanceMode($this->dir . '/missing/maintenance.json');

        $this->expectException(\RuntimeException::class);
        $mode->enable('Admin');
    }
}
