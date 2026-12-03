<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Integration\Service\Catalog;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use VenPosTPV\Tests\Support\TestDatabase;

/**
 * «Sincronizar ahora» imports the missing products while the full sync (cron) or the
 * stock sync may be writing the same tables, on an empty catalog too (a fresh
 * install whose first load is still running). Each writer runs in its own process
 * and MySQL session (Fixtures/catalog_writer.php): the first pauses inside its
 * write, the second starts meanwhile. Neither may die of a deadlock, and the
 * catalog ends without duplicates or orphans.
 *
 * @group integration
 */
final class CatalogWriteOverlapMySqlIntegrationTest extends TestCase
{
    private const TABLES = ['catalog_stock', 'catalog_combination_attribute', 'catalog_combination', 'catalog_product', 'catalog_category', 'sync_log'];

    private ?Connection $connection = null;

    protected function setUp(): void
    {
        $this->connection = TestDatabase::connection();
        if ($this->connection === null) {
            $this->markTestSkipped('MySQL database not available for integration testing');
        }
        $this->emptyCatalog();
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            $this->emptyCatalog();
            $this->connection->close();
        }
        $this->connection = null;
    }

    private function emptyCatalog(): void
    {
        foreach (self::TABLES as $table) {
            $this->connection?->executeStatement("DELETE FROM `{$table}`");
        }
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> */
    public static function overlaps(): iterable
    {
        yield 'the full sync writes first, the button meanwhile' => ['sync', 'DELETE FROM `catalog_product`', 'import'];
        yield 'the button writes first, the full sync meanwhile' => ['import', 'INSERT IGNORE INTO `catalog_product`', 'sync'];
        yield 'two clicks at once' => ['import', 'INSERT IGNORE INTO `catalog_product`', 'import'];
        yield 'the stock sync writes first, the button meanwhile' => ['stock', 'DELETE FROM `catalog_stock`', 'import'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('overlaps')]
    public function testOverlappingWritersOnAnEmptyCatalogNeitherDeadlockNorDuplicate(string $first, string $pauseAt, string $second): void
    {
        $a = $this->start($first, $pauseAt, 1.5);
        $this->waitForPause($a);
        $b = $this->start($second, '-', 0);

        $resultA = $this->finish($a);
        $resultB = $this->finish($b);

        foreach ([$first => $resultA, $second => $resultB] as $role => $result) {
            $this->assertStringNotContainsStringIgnoringCase('deadlock', json_encode($result, \JSON_THROW_ON_ERROR), $role);
        }
        $this->assertTrue($resultA['ok'], json_encode($resultA, \JSON_THROW_ON_ERROR));
        $this->assertTrue($resultB['ok'], json_encode($resultB, \JSON_THROW_ON_ERROR));

        $count = fn (string $sql): int => (int) $this->connection?->fetchOne($sql);
        if ($first !== 'stock') {
            $this->assertSame(2, $count('SELECT COUNT(*) FROM catalog_product'));
            $this->assertSame(1, $count('SELECT COUNT(*) FROM catalog_combination'));
            $this->assertSame(1, $count('SELECT COUNT(*) FROM catalog_combination_attribute'), 'no size written twice');
            $this->assertSame(2, $count('SELECT COUNT(*) FROM catalog_stock'));
            $this->assertSame(1, $count('SELECT COUNT(*) FROM catalog_category'));
        }
        $this->assertSame(0, $count('SELECT COUNT(*) FROM catalog_combination c LEFT JOIN catalog_product p ON p.id = c.id_product WHERE p.id IS NULL'));
        $this->assertSame(0, $count('SELECT COUNT(*) FROM catalog_combination_attribute a LEFT JOIN catalog_combination c ON c.id = a.combination_id WHERE c.id IS NULL'));
    }

    /** @return array{process: resource, pipes: array<int, resource>} */
    private function start(string $role, string $pauseAt, float $pauseSeconds): array
    {
        $script = __DIR__ . '/Fixtures/catalog_writer.php';
        $env = getenv();
        $env['CATALOG_WRITER_DB'] = json_encode(TestDatabase::settings(), \JSON_THROW_ON_ERROR);
        $process = proc_open([\PHP_BINARY, $script, $role, $pauseAt, (string) $pauseSeconds], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertIsResource($process);

        return ['process' => $process, 'pipes' => $pipes];
    }

    /** @param array{process: resource, pipes: array<int, resource>} $writer */
    private function waitForPause(array $writer): void
    {
        $read = [$writer['pipes'][2]];
        $write = null;
        $except = null;
        $this->assertSame(1, stream_select($read, $write, $except, 20), 'the first writer reaches its pause');
        $this->assertSame("paused\n", fgets($writer['pipes'][2]));
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>} $writer
     *
     * @return array<string, mixed>
     */
    private function finish(array $writer): array
    {
        $out = stream_get_contents($writer['pipes'][1]);
        $err = stream_get_contents($writer['pipes'][2]);
        fclose($writer['pipes'][1]);
        fclose($writer['pipes'][2]);
        proc_close($writer['process']);
        $result = json_decode(trim((string) $out), true);
        $this->assertIsArray($result, 'writer output: ' . $out . $err);

        return $result;
    }
}
