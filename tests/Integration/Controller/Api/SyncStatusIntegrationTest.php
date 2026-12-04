<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Integration\Controller\Api;

use Doctrine\DBAL\Platforms\MySQLPlatform;
use PHPUnit\Framework\TestCase;
use VenPosTPV\Controller\Api\SyncStatusController;
use VenPosTPV\Service\Catalog\CatalogSyncService;
use VenPosTPV\Service\PrestaShop\PrestaShopApiClient;
use VenPosTPV\Service\Sync\StockPushService;
use VenPosTPV\Service\Sync\SyncLogRepository;
use VenPosTPV\Service\Sync\SyncStatusService;
use VenPosTPV\Tests\Support\TestDatabase;

/**
 * @group integration
 */
class SyncStatusIntegrationTest extends TestCase
{
    private ?\Doctrine\DBAL\Connection $connection = null;

    protected function setUp(): void
    {
        // The isolated test database: this test empties sync_log, which must never
        // happen on the development database.
        $this->connection = TestDatabase::connection();
    }

    private function clearSyncLog(): void
    {
        if ($this->connection === null) {
            return;
        }
        $this->connection->executeStatement('DELETE FROM sync_log');
    }

    private function createController(array $pingResult = ['online' => true, 'latency_ms' => 100]): SyncStatusController
    {
        $apiClient = $this->createMock(PrestaShopApiClient::class);
        $apiClient->method('ping')->willReturn($pingResult);

        $syncLogRepo = new SyncLogRepository($this->connection);
        $syncStatusService = new SyncStatusService($apiClient, $syncLogRepo, $this->connection);

        return new SyncStatusController(
            $syncStatusService,
            $this->createMock(CatalogSyncService::class),
            $this->createMock(StockPushService::class),
        );
    }

    public function testResponseShapeMatchesDtoSchema(): void
    {
        if ($this->connection === null || !$this->connection->getDatabasePlatform() instanceof MySQLPlatform) {
            $this->markTestSkipped('MySQL database not available for integration testing');
        }

        $this->clearSyncLog();

        $controller = $this->createController();
        $response = $controller->index(self::signedIn());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));

        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('state', $data);
        $this->assertArrayHasKey('ps_online', $data);
        $this->assertArrayHasKey('latency_ms', $data);
        $this->assertArrayHasKey('last_syncs', $data);
        $this->assertArrayHasKey('freshness', $data);
        $this->assertArrayHasKey('pending_ops', $data);
        $this->assertArrayHasKey('queued_messages', $data);

        $this->assertIsString($data['state']);
        $this->assertIsBool($data['ps_online']);
        $this->assertIsInt($data['pending_ops']);
        $this->assertIsInt($data['queued_messages']);
        $this->assertIsArray($data['last_syncs']);
        $this->assertIsArray($data['freshness']);

        // Cold start: no sync_log rows → all types stale, state delayed
        $this->assertSame('delayed', $data['state']);
        $this->assertFalse($data['freshness']['catalog']);
        $this->assertFalse($data['freshness']['stock']);
        $this->assertFalse($data['freshness']['prices']);
    }

    public function testSyncStatusWithFreshDataReturnsOk(): void
    {
        if ($this->connection === null || !$this->connection->getDatabasePlatform() instanceof MySQLPlatform) {
            $this->markTestSkipped('MySQL database not available for integration testing');
        }

        $this->clearSyncLog();

        $now = new \DateTimeImmutable();
        $this->connection->executeStatement(
            "INSERT INTO sync_log (type, direction, synced_at, row_count, created_at) VALUES (?, ?, ?, ?, ?)",
            ['catalog', 'inbound', $now->format('Y-m-d H:i:s'), 10, $now->format('Y-m-d H:i:s')]
        );
        $this->connection->executeStatement(
            "INSERT INTO sync_log (type, direction, synced_at, row_count, created_at) VALUES (?, ?, ?, ?, ?)",
            ['stock', 'inbound', $now->format('Y-m-d H:i:s'), 50, $now->format('Y-m-d H:i:s')]
        );

        $controller = $this->createController();
        $response = $controller->index(self::signedIn());

        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('ok', $data['state']);
        $this->assertTrue($data['freshness']['catalog']);
        $this->assertTrue($data['freshness']['stock']);
        $this->assertNotNull($data['last_syncs']['catalog']);
        $this->assertNotNull($data['last_syncs']['stock']);
    }

    public function testSyncStatusReturnsOfflineWhenPsUnreachable(): void
    {
        if ($this->connection === null || !$this->connection->getDatabasePlatform() instanceof MySQLPlatform) {
            $this->markTestSkipped('MySQL database not available for integration testing');
        }

        $this->clearSyncLog();

        $controller = $this->createController(['online' => false, 'latency_ms' => null]);
        $response = $controller->index(self::signedIn());

        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('offline', $data['state']);
        $this->assertFalse($data['ps_online']);
        $this->assertNull($data['latency_ms']);
    }

    /** The status is for the till's users (pentest 2026-12-04 #2). */
    private static function signedIn(): \Symfony\Component\HttpFoundation\Request
    {
        $request = new \Symfony\Component\HttpFoundation\Request();
        $session = new \Symfony\Component\HttpFoundation\Session\Session(new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage());
        $session->set('user_id', 1);
        $request->setSession($session);

        return $request;
    }
}
