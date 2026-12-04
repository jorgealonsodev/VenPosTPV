<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\Controller\Api;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use VenPosTPV\Controller\Api\SyncStatusController;
use VenPosTPV\Service\Catalog\CatalogSyncService;
use VenPosTPV\Service\Sync\OutboxSync;
use VenPosTPV\Service\Sync\StockPushService;
use VenPosTPV\Service\Sync\SyncStatusDTO;
use VenPosTPV\Service\Sync\SyncStatusService;

class SyncStatusControllerTest extends TestCase
{
    private function createController(SyncStatusService $syncStatusService): SyncStatusController
    {
        return new SyncStatusController(
            $syncStatusService,
            $this->createMock(CatalogSyncService::class),
            $this->createMock(StockPushService::class),
        );
    }

    public function testReturnsSyncStatusJson(): void
    {
        $syncStatusService = $this->createMock(SyncStatusService::class);
        $syncStatusService->expects($this->once())->method('getStatus')->willReturn(new SyncStatusDTO(
            state: 'ok', psOnline: true, latencyMs: 120,
            lastSyncs: ['catalog' => '2026-05-05T12:00:00+00:00', 'stock' => null, 'prices' => null],
            freshness: ['catalog' => true, 'stock' => false, 'prices' => false], pendingOps: 2, queuedMessages: 1,
        ));

        $response = $this->createController($syncStatusService)->index($this->requestWithUser(5));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('ok', $data['state']);
        $this->assertTrue($data['ps_online']);
        $this->assertSame(120, $data['latency_ms']);
        $this->assertArrayHasKey('last_syncs', $data);
        $this->assertArrayHasKey('freshness', $data);
        $this->assertSame(2, $data['pending_ops']);
        $this->assertSame(1, $data['queued_messages']);
    }

    public function testReturnsOfflineStateCorrectly(): void
    {
        $syncStatusService = $this->createMock(SyncStatusService::class);
        $syncStatusService->expects($this->once())->method('getStatus')->willReturn(new SyncStatusDTO(
            state: 'offline', psOnline: false, latencyMs: null, lastSyncs: [],
            freshness: ['catalog' => false, 'stock' => false, 'prices' => false], pendingOps: 0, queuedMessages: 0,
        ));

        $response = $this->createController($syncStatusService)->index($this->requestWithUser(5));

        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('offline', $data['state']);
        $this->assertFalse($data['ps_online']);
        $this->assertNull($data['latency_ms']);
    }

    /** @param array<string, mixed>|null $body */
    private function requestWithUser(?int $userId, ?array $body = null): Request
    {
        $request = $body === null
            ? new Request()
            : new Request([], [], [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
        $session = new Session(new MockArraySessionStorage());
        if ($userId !== null) {
            $session->set('user_id', $userId);
        }
        $request->setSession($session);

        return $request;
    }

    /** Pentest 2026-12-04 #2: the sync telemetry is not for anonymous callers. */
    public function testTheStatusRefusesRequestsWithoutSession(): void
    {
        $syncStatusService = $this->createMock(SyncStatusService::class);
        $syncStatusService->expects($this->never())->method('getStatus');

        $response = $this->createController($syncStatusService)->index($this->requestWithUser(null));

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertSame(['error' => 'Unauthorized'], json_decode((string) $response->getContent(), true));
    }

    public function testSyncNowRejectsRequestsWithoutSession(): void
    {
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->expects($this->never())->method('syncAll');
        $controller = new SyncStatusController(
            $this->createMock(SyncStatusService::class),
            $catalog,
            $this->createMock(StockPushService::class),
        );

        $response = $controller->syncNow($this->requestWithUser(null));

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * The POS calls this every minute. A full catalog sync asks PrestaShop for the
     * price of every product and combination: minutes on a real catalog, so every
     * PHP worker ended up busy and the TPV hung. The browser only refreshes stock;
     * the full catalog is the nightly task (tpv:catalog:sync --full).
     */
    public function testSyncNowRefreshesStockAndNeverTheFullCatalog(): void
    {
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->expects($this->never())->method('syncAll');
        $catalog->expects($this->never())->method('importMissingProducts');
        $catalog->expects($this->once())->method('syncStockUnlessRunning')->willReturn(['stock' => 7]);
        $controller = new SyncStatusController(
            $this->createMock(SyncStatusService::class),
            $catalog,
            $this->createMock(StockPushService::class),
        );

        $response = $controller->syncNow($this->requestWithUser(5));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($data['data']['queued']);
        $this->assertSame(['stock' => 7], $data['data']['counts']);
    }

    public function testSyncNowReleasesTheSessionBeforeCallingPrestaShop(): void
    {
        // Other requests of the same till wait on a held session; free it first.
        $request = $this->requestWithUser(5);
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->expects($this->once())->method('syncStockUnlessRunning')->willReturnCallback(function () use ($request): array {
            $this->assertFalse($request->getSession()->isStarted(), 'the session must be saved and closed before the slow work');

            return ['stock' => 1];
        });
        $controller = new SyncStatusController($this->createMock(SyncStatusService::class), $catalog, $this->createMock(StockPushService::class));

        $controller->syncNow($request);
    }

    public function testManualSyncUploadsPendingOperationsNowEvenWhenTheCatalogFails(): void
    {
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->expects($this->never())->method('syncAll');
        $catalog->method('syncStock')->willThrowException(new \RuntimeException('PrestaShop down'));
        $outbox = $this->createMock(OutboxSync::class);
        $outbox->expects($this->once())->method('makePendingDue')->willReturn(2);
        $outbox->expects($this->once())->method('run')->willReturn(['uploaded' => 2, 'retried' => 0, 'incidents' => 0, 'recovered' => 0]);
        $controller = new SyncStatusController(
            $this->createMock(SyncStatusService::class),
            $catalog,
            $this->createMock(StockPushService::class),
            $outbox,
        );

        $response = $controller->syncNow($this->requestWithUser(5, ['manual' => true]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(2, $data['data']['outbox']['uploaded']);
        $this->assertSame('PrestaShop down', $data['data']['catalog_error']);
    }

    /**
     * T8 bug 2: the POS timer calls /api/sync/now every minute. It must not make every
     * pending row due, or the growing wait between retries (PRD S4) never applies.
     *
     * @return iterable<string, array{0: array<string, mixed>|null}>
     */
    public static function timerBodies(): iterable
    {
        yield 'no body' => [null];
        yield 'empty body' => [[]];
        yield 'manual false' => [['manual' => false]];
        yield 'manual not a boolean' => [['manual' => 'yes']];
    }

    /** @param array<string, mixed>|null $body */
    #[\PHPUnit\Framework\Attributes\DataProvider('timerBodies')]
    public function testTimerSyncUploadsOnlyDueRowsAndStillSyncsTheStock(?array $body): void
    {
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->expects($this->never())->method('syncAll');
        $catalog->expects($this->never())->method('importMissingProducts');
        // Only one timer read at a time across every till (2026-12-04 hang).
        $catalog->expects($this->never())->method('syncStock');
        $catalog->expects($this->once())->method('syncStockUnlessRunning')->willReturn(['stock' => 1]);
        $outbox = $this->createMock(OutboxSync::class);
        $outbox->expects($this->never())->method('makePendingDue');
        $outbox->expects($this->once())->method('run')->willReturn(['uploaded' => 1, 'retried' => 0, 'incidents' => 0, 'recovered' => 0]);
        $controller = new SyncStatusController($this->createMock(SyncStatusService::class), $catalog, $this->createMock(StockPushService::class), $outbox);

        $response = $controller->syncNow($this->requestWithUser(5, $body));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $data['data']['outbox']['uploaded']);
        $this->assertSame(1, $data['data']['counts']['stock']);
        $this->assertNull($data['data']['catalog_error']);
    }

    public function testTheTimerDoesNotReadTheStockAgainWhenTheCronJustDidIt(): void
    {
        // Every open till calls this every minute and the cron reads the stock every
        // minute too: reading it again only loads the shop.
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->expects($this->once())->method('stockSyncedWithin')->with(SyncStatusController::TIMER_STOCK_FRESH_SECONDS)->willReturn(true);
        $catalog->expects($this->never())->method('syncStock');
        $outbox = $this->createMock(OutboxSync::class);
        $outbox->expects($this->once())->method('run')->willReturn(['uploaded' => 0, 'retried' => 0, 'incidents' => 0, 'recovered' => 0]);
        $controller = new SyncStatusController($this->createMock(SyncStatusService::class), $catalog, $this->createMock(StockPushService::class), $outbox);

        $response = $controller->syncNow($this->requestWithUser(5, null));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNull($data['data']['counts']);
        $this->assertNull($data['data']['catalog_error']);
        $this->assertTrue($data['data']['stock_fresh']);
    }

    public function testATimerCallWhileAnotherReadsTheStockSkipsTheRead(): void
    {
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->method('stockSyncedWithin')->willReturn(false);
        $catalog->expects($this->never())->method('syncStock');
        $catalog->expects($this->once())->method('syncStockUnlessRunning')->willReturn(null);
        $outbox = $this->createMock(OutboxSync::class);
        $outbox->method('run')->willReturn(['uploaded' => 0, 'retried' => 0, 'incidents' => 0, 'recovered' => 0]);
        $controller = new SyncStatusController($this->createMock(SyncStatusService::class), $catalog, $this->createMock(StockPushService::class), $outbox);

        $response = $controller->syncNow($this->requestWithUser(5, null));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNull($data['data']['counts']);
        $this->assertNull($data['data']['catalog_error']);
        $this->assertTrue($data['data']['stock_busy']);
    }

    public function testTheButtonAlwaysReadsTheStockEvenWhenTheCronJustDidIt(): void
    {
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->method('stockSyncedWithin')->willReturn(true);
        $catalog->expects($this->once())->method('syncStock')->willReturn(['stock' => 4]);
        $controller = new SyncStatusController($this->createMock(SyncStatusService::class), $catalog, $this->createMock(StockPushService::class), $this->createMock(OutboxSync::class));

        $response = $controller->syncNow($this->requestWithUser(5, ['manual' => true]));

        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(4, $data['data']['counts']['stock']);
    }

    public function testManualSyncMakesPendingRowsDueBeforeUploading(): void
    {
        $calls = [];
        $outbox = $this->createMock(OutboxSync::class);
        $outbox->expects($this->once())->method('makePendingDue')->willReturnCallback(function () use (&$calls): int {
            $calls[] = 'makePendingDue';

            return 3;
        });
        $outbox->expects($this->once())->method('run')->willReturnCallback(function () use (&$calls): array {
            $calls[] = 'run';

            return ['uploaded' => 3, 'retried' => 0, 'incidents' => 0, 'recovered' => 0];
        });
        $controller = new SyncStatusController($this->createMock(SyncStatusService::class), $this->createMock(CatalogSyncService::class), $this->createMock(StockPushService::class), $outbox);

        $controller->syncNow($this->requestWithUser(5, ['manual' => true]));

        $this->assertSame(['makePendingDue', 'run'], $calls);
    }

    private function outbox(int $uploaded = 0): OutboxSync
    {
        $outbox = $this->createMock(OutboxSync::class);
        $outbox->method('run')->willReturn(['uploaded' => $uploaded, 'retried' => 0, 'incidents' => 0, 'recovered' => 0]);

        return $outbox;
    }

    /**
     * «Sincronizar ahora» brings the products created in PrestaShop that the till
     * does not have yet, a bounded batch per click; never the full catalog.
     */
    public function testManualSyncImportsTheMissingProductsAndReportsHowManyRemain(): void
    {
        $calls = [];
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->expects($this->never())->method('syncAll');
        $catalog->expects($this->once())->method('importMissingProducts')->willReturnCallback(static function () use (&$calls): array {
            $calls[] = 'import';

            return ['imported' => 3, 'remaining' => 12];
        });
        $catalog->expects($this->once())->method('syncStock')->willReturnCallback(static function () use (&$calls): array {
            $calls[] = 'stock';

            return ['stock' => 9];
        });
        $controller = new SyncStatusController($this->createMock(SyncStatusService::class), $catalog, $this->createMock(StockPushService::class), $this->outbox(1));

        $response = $controller->syncNow($this->requestWithUser(5, ['manual' => true]));

        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];
        $this->assertSame(['imported' => 3, 'remaining' => 12], $data['new_products']);
        $this->assertNull($data['new_products_error']);
        $this->assertSame(['stock' => 9], $data['counts']);
        $this->assertSame(1, $data['outbox']['uploaded']);
        $this->assertSame(['import', 'stock'], $calls, 'the new products first, so the stock refresh covers them');
    }

    public function testManualSyncStillUploadsAndRefreshesTheStockWhenImportingTheNewProductsFails(): void
    {
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->method('importMissingProducts')->willThrowException(new \RuntimeException('SQLSTATE[HY000] secret host 10.0.0.5 timeout'));
        $catalog->expects($this->once())->method('syncStock')->willReturn(['stock' => 4]);
        $outbox = $this->createMock(OutboxSync::class);
        $outbox->expects($this->once())->method('makePendingDue');
        $outbox->expects($this->once())->method('run')->willReturn(['uploaded' => 2, 'retried' => 0, 'incidents' => 0, 'recovered' => 0]);
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->anything(), $this->callback(static fn (array $context): bool => ($context['exception'] ?? null) instanceof \RuntimeException));
        $controller = new SyncStatusController($this->createMock(SyncStatusService::class), $catalog, $this->createMock(StockPushService::class), $outbox, $logger);

        $response = $controller->syncNow($this->requestWithUser(5, ['manual' => true]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];
        $this->assertSame(2, $data['outbox']['uploaded']);
        $this->assertSame(['stock' => 4], $data['counts']);
        $this->assertNull($data['catalog_error']);
        $this->assertNull($data['new_products']);
        // The raw error stays in the server log: the till gets a fixed message and a code.
        $this->assertSame('No se pudieron traer los productos nuevos de PrestaShop', $data['new_products_error']);
        $this->assertSame('import_failed', $data['new_products_error_code']);
        $this->assertStringNotContainsString('10.0.0.5', (string) json_encode($data));
    }

    public function testManualSyncReleasesTheSessionBeforeAskingPrestaShopForNewProducts(): void
    {
        $request = $this->requestWithUser(5, ['manual' => true]);
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->expects($this->once())->method('importMissingProducts')->willReturnCallback(function () use ($request): array {
            $this->assertFalse($request->getSession()->isStarted(), 'the session must be saved and closed before the slow work');

            return ['imported' => 0, 'remaining' => 0];
        });
        $catalog->method('syncStock')->willReturn(['stock' => 1]);
        $controller = new SyncStatusController($this->createMock(SyncStatusService::class), $catalog, $this->createMock(StockPushService::class), $this->outbox());

        $controller->syncNow($request);
    }

    public function testTheTimerResponseCarriesNoNewProductsReport(): void
    {
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->expects($this->never())->method('importMissingProducts');
        $catalog->method('syncStock')->willReturn(['stock' => 1]);
        $controller = new SyncStatusController($this->createMock(SyncStatusService::class), $catalog, $this->createMock(StockPushService::class), $this->outbox());

        $data = json_decode((string) $controller->syncNow($this->requestWithUser(5, []))->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];

        $this->assertArrayNotHasKey('new_products', $data);
    }

    /**
     * Incident 23c4f4d: the POS timer calls /api/sync/now every minute from every
     * open till. With the real service, the timer call asks PrestaShop for no
     * product at all: only the stock.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('timerBodies')]
    public function testTheTimerCallAsksPrestaShopForNoProduct(?array $body): void
    {
        $api = $this->createMock(\VenPosTPV\Service\PrestaShop\PrestaShopApiClient::class);
        foreach (['getProductReferences', 'getProductsByIds', 'getProducts', 'getCombinationsByProductIds', 'getCombinations', 'getAuthoritativePrices', 'getCategories', 'getCategoriesByIds'] as $method) {
            $api->expects($this->never())->method($method);
        }
        $api->expects($this->once())->method('getStockAvailables')->willReturn([]);
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->method('fetchOne')->willReturn(1);
        $catalog = new CatalogSyncService($api, $connection, $this->createMock(\VenPosTPV\Service\Sync\SyncLogRepository::class));
        $controller = new SyncStatusController($this->createMock(SyncStatusService::class), $catalog, $this->createMock(StockPushService::class), $this->outbox());

        $response = $controller->syncNow($this->requestWithUser(5, $body));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    /**
     * The full sync (a fresh install's first load) is writing the catalog: the click
     * does not fail, it says to press again in a few minutes.
     */
    public function testWhileTheCatalogIsBeingWrittenTheClickSaysToPressAgainLater(): void
    {
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->method('importMissingProducts')->willThrowException(\VenPosTPV\Service\Catalog\Exception\CatalogWriteBusyException::after(3));
        // The full sync holds the catalog lock: the stock refresh would only wait and fail.
        $catalog->expects($this->never())->method('syncStock');
        $controller = new SyncStatusController($this->createMock(SyncStatusService::class), $catalog, $this->createMock(StockPushService::class), $this->outbox(1));

        $data = json_decode((string) $controller->syncNow($this->requestWithUser(5, ['manual' => true]))->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];

        $this->assertNull($data['new_products']);
        $this->assertSame('Se está cargando el catálogo: vuelve a pulsar en unos minutos', $data['new_products_error']);
        $this->assertTrue($data['new_products_busy']);
        $this->assertSame('catalog_busy', $data['new_products_error_code']);
        $this->assertSame(1, $data['outbox']['uploaded']);
        $this->assertNull($data['counts']);
        $this->assertTrue($data['stock_skipped']);
        $this->assertSame('catalog_busy', $data['stock_skipped_reason']);
        $this->assertNull($data['catalog_error'], 'a skipped refresh is not an error');
    }

    /**
     * A click that already spent its time (slow shop, many new products) leaves the
     * stock to the cron's minute job instead of reading every stock row now, so the
     * request stays within the hosting's 35 s.
     */
    public function testAClickThatSpentItsTimeLeavesTheStockRefreshToTheCron(): void
    {
        $clock = 1000.0;
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->method('importMissingProducts')->willReturnCallback(static function () use (&$clock): array {
            $clock += SyncStatusController::STOCK_REFRESH_DEADLINE_SECONDS + 1;

            return ['imported' => 50, 'remaining' => 3];
        });
        $catalog->expects($this->never())->method('syncStock');
        $controller = new class($this->createMock(SyncStatusService::class), $catalog, $this->createMock(StockPushService::class), $this->outbox(), $clock) extends SyncStatusController {
            public function __construct(SyncStatusService $status, CatalogSyncService $catalog, StockPushService $push, OutboxSync $outbox, private float &$clock)
            {
                parent::__construct($status, $catalog, $push, $outbox);
            }

            protected function now(): float
            {
                return $this->clock;
            }
        };

        $data = json_decode((string) $controller->syncNow($this->requestWithUser(5, ['manual' => true]))->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];

        $this->assertSame(['imported' => 50, 'remaining' => 3], $data['new_products']);
        $this->assertNull($data['counts']);
        $this->assertTrue($data['stock_skipped']);
        $this->assertSame('click_deadline', $data['stock_skipped_reason']);
        $this->assertNull($data['catalog_error']);
    }

    private function controllerAtClock(CatalogSyncService $catalog, OutboxSync $outbox, float &$clock): SyncStatusController
    {
        return new class($this->createMock(SyncStatusService::class), $catalog, $this->createMock(StockPushService::class), $outbox, $clock) extends SyncStatusController {
            public function __construct(SyncStatusService $status, CatalogSyncService $catalog, StockPushService $push, OutboxSync $outbox, private float &$clock)
            {
                parent::__construct($status, $catalog, $push, $outbox);
            }

            protected function now(): float
            {
                return $this->clock;
            }
        };
    }

    /**
     * One deadline for the whole click, from the request's start: a slow outbox
     * upload leaves the import less time, never more, and the stock refresh waits
     * for the catalog lock only briefly.
     */
    public function testTheImportGetsTheClickDeadlineCountedFromTheRequestStart(): void
    {
        $clock = 1000.0;
        $outbox = $this->createMock(OutboxSync::class);
        $outbox->method('run')->willReturnCallback(static function () use (&$clock): array {
            $clock += 6; // a slow upload

            return ['uploaded' => 1, 'retried' => 0, 'incidents' => 0, 'recovered' => 0];
        });
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->expects($this->once())->method('importMissingProducts')
            ->with(1000.0 + SyncStatusController::IMPORT_DEADLINE_SECONDS)
            ->willReturn(['imported' => 1, 'remaining' => 0, 'deferred' => 0]);
        $catalog->expects($this->once())->method('syncStock')->with(SyncStatusController::CLICK_STOCK_LOCK_WAIT_SECONDS)->willReturn(['stock' => 2]);

        $data = json_decode((string) $this->controllerAtClock($catalog, $outbox, $clock)->syncNow($this->requestWithUser(5, ['manual' => true]))->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];

        $this->assertSame(['stock' => 2], $data['counts']);
        $this->assertFalse($data['stock_skipped']);
        $this->assertLessThanOrEqual(35, SyncStatusController::IMPORT_DEADLINE_SECONDS + \VenPosTPV\Service\Catalog\CatalogSyncService::IMPORT_LOCK_WAIT_SECONDS + 10, 'room for the lock wait and the write');
    }

    public function testAnUploadThatUsedTheWholeClickLeavesTheStockToTheCron(): void
    {
        $clock = 1000.0;
        $outbox = $this->createMock(OutboxSync::class);
        $outbox->method('run')->willReturnCallback(static function () use (&$clock): array {
            $clock += SyncStatusController::STOCK_REFRESH_DEADLINE_SECONDS + 1;

            return ['uploaded' => 9, 'retried' => 0, 'incidents' => 0, 'recovered' => 0];
        });
        $catalog = $this->createMock(CatalogSyncService::class);
        $catalog->method('importMissingProducts')->willReturn(['imported' => 0, 'remaining' => 4, 'deferred' => 0]);
        $catalog->expects($this->never())->method('syncStock');

        $data = json_decode((string) $this->controllerAtClock($catalog, $outbox, $clock)->syncNow($this->requestWithUser(5, ['manual' => true]))->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];

        $this->assertTrue($data['stock_skipped']);
        $this->assertSame('click_deadline', $data['stock_skipped_reason']);
    }
}
