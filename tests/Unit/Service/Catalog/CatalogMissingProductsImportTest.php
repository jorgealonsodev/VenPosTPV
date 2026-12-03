<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\Service\Catalog;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use VenPosTPV\Service\Catalog\CatalogSyncService;
use VenPosTPV\Service\Catalog\Exception\CatalogSyncException;
use VenPosTPV\Service\PrestaShop\Exception\PsApiException;
use VenPosTPV\Service\PrestaShop\PrestaShopApiClient;
use VenPosTPV\Service\Sync\SyncLogRepository;

/**
 * «Sincronizar ahora» brings the products created in PrestaShop since the last
 * full sync, without rewriting anything the till already has.
 */
final class CatalogMissingProductsImportTest extends TestCase
{
    /** @var list<array{sql: string, params: array<int, mixed>}> */
    private array $statements = [];

    /** @var list<string> */
    private array $events = [];

    /**
     * @param list<int> $localProductIds   ids already in catalog_product
     * @param list<int> $localCategoryIds  ids already in catalog_category
     * @param list<int> $insertedMeanwhile product ids another sync writes first (INSERT IGNORE affects 0 rows)
     * @param array<string, mixed>|null $genericProducts free_item.ps_products setting
     */
    private function connection(array $localProductIds, array $localCategoryIds = [], array $insertedMeanwhile = [], ?array $genericProducts = null, bool $lockFree = true): Connection&MockObject
    {
        $this->statements = [];
        $this->events = [];
        $conn = $this->createMock(Connection::class);
        $conn->method('isTransactionActive')->willReturnCallback(fn (): bool => \in_array('begin', $this->events, true) && !\in_array('commit', $this->events, true));
        $conn->method('beginTransaction')->willReturnCallback(function (): bool {
            $this->events[] = 'begin';

            return true;
        });
        $conn->method('commit')->willReturnCallback(function (): bool {
            $this->events[] = 'commit';

            return true;
        });
        $conn->method('rollBack')->willReturnCallback(function (): bool {
            $this->events[] = 'rollback';

            return true;
        });
        $conn->method('fetchFirstColumn')->willReturnCallback(static function (string $sql) use ($localProductIds, $localCategoryIds): array {
            if (str_contains($sql, 'FROM catalog_product')) {
                return $localProductIds;
            }
            if (str_contains($sql, 'FROM catalog_category')) {
                return $localCategoryIds;
            }

            return [];
        });
        $conn->method('fetchOne')->willReturnCallback(function (string $sql, array $params = []) use ($genericProducts, $lockFree): mixed {
            if (str_contains($sql, 'GET_LOCK')) {
                $this->events[] = 'lock';
                $this->statements[] = ['sql' => $sql, 'params' => $params];

                return $lockFree ? 1 : 0;
            }
            if (str_contains($sql, 'RELEASE_LOCK')) {
                $this->events[] = 'unlock';

                return 1;
            }

            return $params === ['free_item.ps_products'] && $genericProducts !== null ? json_encode($genericProducts) : false;
        });
        $conn->method('fetchAllKeyValue')->willReturn([]);
        $conn->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []) use ($insertedMeanwhile): int {
            $this->events[] = 'write';
            $this->statements[] = ['sql' => $sql, 'params' => $params];
            if (str_contains($sql, '`catalog_product`') && \in_array($params[0] ?? null, $insertedMeanwhile, true)) {
                return 0;
            }

            return max(1, substr_count($sql, '(?'));
        });

        return $conn;
    }

    /** @return list<mixed> every parameter written to the table */
    private function written(string $table): array
    {
        $params = [];
        foreach ($this->statements as $statement) {
            if (str_contains($statement['sql'], "INTO `{$table}`")) {
                $params = array_merge($params, $statement['params']);
            }
        }

        return $params;
    }

    /** @return list<mixed> the first column of every row written to the table */
    private function writtenIds(string $table): array
    {
        $ids = [];
        foreach ($this->statements as $statement) {
            if (str_contains($statement['sql'], "INTO `{$table}`")) {
                $width = substr_count($statement['sql'], '?') / max(1, substr_count($statement['sql'], '(?'));
                foreach (array_chunk($statement['params'], (int) $width) as $row) {
                    $ids[] = $row[0];
                }
            }
        }

        return $ids;
    }

    private function service(PrestaShopApiClient $api, Connection $conn, ?SyncLogRepository $log = null): CatalogSyncService
    {
        return new CatalogSyncService($api, $conn, $log ?? $this->createMock(SyncLogRepository::class), 'https://shop.example');
    }

    /** @return list<array<string, mixed>> */
    private static function products(int ...$ids): array
    {
        return array_map(static fn (int $id): array => ['id' => $id, 'name' => 'Producto ' . $id, 'reference' => 'REF' . $id, 'ean13' => '', 'price' => '10.000000', 'id_category_default' => 6, 'active' => 1], $ids);
    }

    public function testOnlyTheProductsTheTillLacksAreImportedWithTheirCombinationsStockCategoryAndPrices(): void
    {
        $conn = $this->connection(localProductIds: [1, 3], localCategoryIds: []);
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->expects($this->never())->method('getProducts');
        $api->expects($this->never())->method('getCombinations');
        $api->expects($this->never())->method('getStockAvailables');
        $api->expects($this->never())->method('getCategories');
        $api->method('getProductReferences')->willReturn([['id' => 1, 'reference' => 'REF1'], ['id' => 2, 'reference' => 'REF2'], ['id' => 3, 'reference' => 'REF3']]);
        $api->expects($this->once())->method('getProductsByIds')->with([2])->willReturn(self::products(2));
        $api->expects($this->once())->method('getCombinationsByProductIds')->with([2])->willReturn([
            ['id' => 20, 'id_product' => 2, 'reference' => 'REF2-M', 'ean13' => '8400000000201', 'price' => '1.000000', 'associations' => ['product_option_values' => [['id' => 5]]]],
        ]);
        $api->method('getProductOptions')->willReturn([['id' => 1, 'name' => 'Talla']]);
        $api->method('getProductOptionValues')->willReturn([['id' => 5, 'id_attribute_group' => 1, 'name' => 'M', 'color' => '']]);
        $api->expects($this->once())->method('getStockAvailablesByProductIds')->with([2])->willReturn([
            ['id' => 80, 'id_product' => 2, 'id_product_attribute' => 20, 'quantity' => 4],
        ]);
        $api->expects($this->once())->method('getCategoriesByIds')->with([6])->willReturn([['id' => 6, 'name' => 'Ropa', 'id_parent' => 2, 'active' => 1]]);
        $priced = [];
        $api->method('getAuthoritativePrices')->willReturnCallback(static function (int $productId, int $combinationId = 0) use (&$priced): array {
            $priced[] = [$productId, $combinationId];

            return ['ttc' => 12.1, 'net' => 10.0];
        });

        $result = $this->service($api, $conn)->importMissingProducts();

        $this->assertSame(1, $result['imported']);
        $this->assertSame(0, $result['remaining']);
        $this->assertSame([[2, 0], [2, 20]], $priced);

        $product = $this->written('catalog_product');
        $this->assertSame(2, $product[0]);
        $this->assertContains('Producto 2', $product);
        $this->assertContains(12.1, $product, 'authoritative tax-included price');
        $this->assertSame([2], $this->writtenIds('catalog_product'), 'products 1 and 3 are already in the till');
        $this->assertContains(20, $this->written('catalog_combination'));
        $this->assertContains('Talla', $this->written('catalog_combination_attribute'));
        $this->assertContains('M', $this->written('catalog_combination_attribute'));
        $this->assertSame([2, 20, 4, 80], $this->written('catalog_stock'));
        $this->assertContains('Ropa', $this->written('catalog_category'));

        foreach ($this->statements as $statement) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(DELETE|UPDATE|TRUNCATE)\b/i', $statement['sql'], 'insert-only: nothing the till has is rewritten');
            // catalog_combination_attribute has no natural key: its rows are written
            // only for the combinations of a product this import inserted.
            if (str_starts_with($statement['sql'], 'INSERT') && !str_contains($statement['sql'], '`catalog_combination_attribute`')) {
                $this->assertStringStartsWith('INSERT IGNORE', $statement['sql']);
            }
        }
        $this->assertSame(['lock', 'begin'], \array_slice($this->events, 0, 2), 'the write starts by taking the catalog lock');
        $this->assertSame(['commit', 'unlock'], \array_slice($this->events, -2));
        $this->assertSame([CatalogSyncService::IMPORT_LOCK_WAIT_SECONDS], $this->statements[0]['params'], 'a click waits only a few seconds');
    }

    public function testAnExistingCategoryIsNotAskedForAgain(): void
    {
        $conn = $this->connection(localProductIds: [], localCategoryIds: [6]);
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([['id' => 2, 'reference' => 'REF2']]);
        $api->method('getProductsByIds')->willReturn(self::products(2));
        $api->method('getCombinationsByProductIds')->willReturn([]);
        $api->method('getStockAvailablesByProductIds')->willReturn([]);
        $api->expects($this->never())->method('getCategoriesByIds');
        $api->expects($this->never())->method('getProductOptions');
        $api->expects($this->never())->method('getProductOptionValues');

        $this->assertSame(1, $this->service($api, $conn)->importMissingProducts()['imported']);
        $this->assertSame([], $this->written('catalog_category'));
    }

    public function testTheGenericFreeItemProductsAreNeverImported(): void
    {
        $conn = $this->connection(localProductIds: [], localCategoryIds: [6], genericProducts: ['21.00' => ['id_product' => 22, 'slots' => ['1' => 2201]]]);
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([
            ['id' => 2, 'reference' => 'REF2'],
            ['id' => 22, 'reference' => 'renamed by someone'],
            ['id' => 23, 'reference' => 'TPV-LIBRE-10'],
        ]);
        $api->expects($this->once())->method('getProductsByIds')->with([2])->willReturn(self::products(2));
        $api->method('getCombinationsByProductIds')->willReturn([]);
        $api->method('getStockAvailablesByProductIds')->willReturn([]);

        $result = $this->service($api, $conn)->importMissingProducts();

        $this->assertSame(['imported' => 1, 'remaining' => 0, 'deferred' => 0], $result);
    }

    public function testNothingMissingAsksPrestaShopForTheIdsOnlyAndWritesNothing(): void
    {
        $conn = $this->connection(localProductIds: [1, 2]);
        $conn->expects($this->never())->method('beginTransaction');
        $conn->expects($this->never())->method('executeStatement');
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([['id' => 1, 'reference' => 'A'], ['id' => 2, 'reference' => 'B']]);
        $api->expects($this->never())->method('getProductsByIds');
        $api->expects($this->never())->method('getAuthoritativePrices');

        $this->assertSame(['imported' => 0, 'remaining' => 0, 'deferred' => 0], $this->service($api, $conn)->importMissingProducts());
    }

    public function testOneClickImportsAtMostTheCapAndReportsHowManyRemain(): void
    {
        $missing = range(101, 100 + CatalogSyncService::MISSING_PRODUCTS_PER_SYNC + 7);
        $conn = $this->connection(localProductIds: [1], localCategoryIds: [6]);
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn(array_map(static fn (int $id): array => ['id' => $id, 'reference' => 'R' . $id], [1, ...array_reverse($missing)]));
        $expected = \array_slice($missing, 0, CatalogSyncService::MISSING_PRODUCTS_PER_SYNC);
        $api->expects($this->once())->method('getProductsByIds')->with($expected)->willReturn(self::products(...$expected));
        $api->method('getCombinationsByProductIds')->willReturn([]);
        $api->method('getStockAvailablesByProductIds')->willReturn([]);

        $result = $this->service($api, $conn)->importMissingProducts();

        $this->assertSame(['imported' => CatalogSyncService::MISSING_PRODUCTS_PER_SYNC, 'remaining' => 7, 'deferred' => 0], $result);
    }

    /**
     * Each product and combination costs one price request: a product with many
     * sizes and colours must not push the click past the hosting's time limit.
     */
    public function testThePriceRequestsOfOneClickAreBounded(): void
    {
        $budget = CatalogSyncService::MISSING_PRODUCT_PRICE_REQUESTS_PER_SYNC;
        $conn = $this->connection(localProductIds: [], localCategoryIds: [6]);
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([['id' => 2, 'reference' => 'A'], ['id' => 3, 'reference' => 'B'], ['id' => 4, 'reference' => 'C']]);
        $api->method('getProductsByIds')->willReturn(self::products(2, 3, 4));
        // Product 2 alone uses the whole budget (itself + budget-1 combinations).
        $combinations = array_map(static fn (int $i): array => ['id' => 1000 + $i, 'id_product' => 2, 'price' => '0'], range(1, $budget - 1));
        $combinations[] = ['id' => 3001, 'id_product' => 3, 'price' => '0'];
        $api->method('getCombinationsByProductIds')->willReturn($combinations);
        $api->method('getStockAvailablesByProductIds')->willReturn([
            ['id' => 1, 'id_product' => 2, 'id_product_attribute' => 0, 'quantity' => 1],
            ['id' => 2, 'id_product' => 3, 'id_product_attribute' => 3001, 'quantity' => 1],
        ]);
        $requests = 0;
        $api->method('getAuthoritativePrices')->willReturnCallback(static function () use (&$requests): array {
            ++$requests;

            return ['ttc' => 1.21, 'net' => 1.0];
        });

        $result = $this->service($api, $conn)->importMissingProducts();

        $this->assertSame(['imported' => 1, 'remaining' => 2, 'deferred' => 0], $result);
        $this->assertSame($budget, $requests);
        $this->assertSame([2], $this->writtenIds('catalog_product'));
        $this->assertNotContains(3001, $this->writtenIds('catalog_combination'));
        $this->assertSame([2], $this->writtenIds('catalog_stock'));
    }

    /**
     * Two clicks at once, or the nightly sync writing meanwhile: the product row is
     * already there, so neither it nor its combinations, sizes or stock are written
     * twice.
     */
    public function testAProductAnotherSyncWroteMeanwhileIsLeftAlone(): void
    {
        $conn = $this->connection(localProductIds: [], localCategoryIds: [6], insertedMeanwhile: [2]);
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([['id' => 2, 'reference' => 'A'], ['id' => 3, 'reference' => 'B']]);
        $api->method('getProductsByIds')->willReturn(self::products(2, 3));
        $api->method('getCombinationsByProductIds')->willReturn([
            ['id' => 20, 'id_product' => 2, 'price' => '0', 'associations' => ['product_option_values' => [['id' => 5]]]],
            ['id' => 30, 'id_product' => 3, 'price' => '0', 'associations' => ['product_option_values' => [['id' => 5]]]],
        ]);
        $api->method('getProductOptions')->willReturn([['id' => 1, 'name' => 'Talla']]);
        $api->method('getProductOptionValues')->willReturn([['id' => 5, 'id_attribute_group' => 1, 'name' => 'M']]);
        $api->method('getStockAvailablesByProductIds')->willReturn([
            ['id' => 1, 'id_product' => 2, 'id_product_attribute' => 20, 'quantity' => 1],
            ['id' => 2, 'id_product' => 3, 'id_product_attribute' => 30, 'quantity' => 1],
        ]);

        $result = $this->service($api, $conn)->importMissingProducts();

        $this->assertSame(['imported' => 1, 'remaining' => 0, 'deferred' => 0], $result);
        $this->assertNotContains(20, $this->written('catalog_combination'));
        $this->assertContains(30, $this->written('catalog_combination'));
        $this->assertSame([30, 'Talla', 'M', null], $this->written('catalog_combination_attribute'));
        $this->assertSame([3], $this->writtenIds('catalog_stock'));
    }

    /**
     * S7: a full sync that already ran today (or is scheduled) never stops the
     * button from bringing a product created after it.
     */
    public function testAFullSyncThatAlreadyRanTodayDoesNotStopTheImport(): void
    {
        $log = $this->createMock(SyncLogRepository::class);
        $log->expects($this->never())->method('getLastSyncByDirection');
        $log->expects($this->never())->method('getLastSyncsByDirection');
        $conn = $this->connection(localProductIds: [1], localCategoryIds: [6]);
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([['id' => 1, 'reference' => 'A'], ['id' => 2, 'reference' => 'B']]);
        $api->method('getProductsByIds')->willReturn(self::products(2));
        $api->method('getCombinationsByProductIds')->willReturn([]);
        $api->method('getStockAvailablesByProductIds')->willReturn([]);

        $this->assertSame(['imported' => 1, 'remaining' => 0, 'deferred' => 0], $this->service($api, $conn, $log)->importMissingProducts());
        $this->assertSame(2, $this->written('catalog_product')[0]);
    }

    public function testAFailedRemoteReadWritesNothing(): void
    {
        $conn = $this->connection(localProductIds: []);
        $conn->expects($this->never())->method('beginTransaction');
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([['id' => 2, 'reference' => 'A']]);
        $api->method('getProductsByIds')->willThrowException(new PsApiException('timeout'));

        $this->expectException(CatalogSyncException::class);
        $this->service($api, $conn)->importMissingProducts();
    }

    public function testAFailedWriteRollsBack(): void
    {
        $conn = $this->createMock(Connection::class);
        $active = false;
        $conn->method('fetchFirstColumn')->willReturnCallback(static fn (string $sql): array => str_contains($sql, 'catalog_category') ? [6] : []);
        $conn->method('beginTransaction')->willReturnCallback(static function () use (&$active): bool {
            $active = true;

            return true;
        });
        $conn->method('isTransactionActive')->willReturnCallback(static function () use (&$active): bool {
            return $active;
        });
        $conn->method('fetchOne')->willReturnCallback(static fn (string $sql): mixed => str_contains($sql, 'GET_LOCK') ? 1 : false);
        $conn->method('executeStatement')->willThrowException(new \RuntimeException('Lock wait timeout exceeded'));
        $conn->expects($this->once())->method('rollBack');
        $conn->expects($this->never())->method('commit');
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([['id' => 2, 'reference' => 'A']]);
        $api->method('getProductsByIds')->willReturn(self::products(2));
        $api->method('getCombinationsByProductIds')->willReturn([]);
        $api->method('getStockAvailablesByProductIds')->willReturn([]);

        $this->expectException(CatalogSyncException::class);
        $this->service($api, $conn)->importMissingProducts();
    }

    /**
     * A slow shop: once the time budget is spent the click stops before pricing
     * the next product and reports it as remaining, so the request never runs long.
     */
    public function testTheClickStopsPricingOnceItsTimeBudgetIsSpent(): void
    {
        $conn = $this->connection(localProductIds: [], localCategoryIds: [6]);
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([['id' => 2, 'reference' => 'A'], ['id' => 3, 'reference' => 'B'], ['id' => 4, 'reference' => 'C']]);
        $api->method('getProductsByIds')->willReturn(self::products(2, 3, 4));
        $api->method('getCombinationsByProductIds')->willReturn([]);
        $api->method('getStockAvailablesByProductIds')->willReturn([]);
        $clock = 1000.0;
        $api->method('getAuthoritativePrices')->willReturnCallback(static function () use (&$clock): array {
            $clock += CatalogSyncService::MISSING_PRODUCTS_SECONDS_PER_SYNC / 2 + 1; // every price takes over half the budget

            return ['ttc' => 1.21, 'net' => 1.0];
        });
        $service = new class($api, $conn, $this->createMock(SyncLogRepository::class), $clock) extends CatalogSyncService {
            /** @param float $clock */
            public function __construct(PrestaShopApiClient $api, Connection $conn, SyncLogRepository $log, private float &$clock)
            {
                parent::__construct($api, $conn, $log);
            }

            protected function now(): float
            {
                return $this->clock;
            }
        };

        $this->assertSame(['imported' => 2, 'remaining' => 1, 'deferred' => 0], $service->importMissingProducts());
        $this->assertSame([2, 3], $this->writtenIds('catalog_product'));
    }

    /**
     * The full sync (a fresh install's first load) or another click is writing: the
     * click does not wait long nor fail the sync; it imports nothing and says so.
     */
    public function testWhileAnotherCatalogWriteRunsTheClickImportsNothing(): void
    {
        $conn = $this->connection(localProductIds: [], localCategoryIds: [6], lockFree: false);
        $conn->expects($this->never())->method('beginTransaction');
        $conn->expects($this->never())->method('executeStatement');
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([['id' => 2, 'reference' => 'A']]);
        $api->method('getProductsByIds')->willReturn(self::products(2));
        $api->method('getCombinationsByProductIds')->willReturn([]);
        $api->method('getStockAvailablesByProductIds')->willReturn([]);

        $this->expectException(\VenPosTPV\Service\Catalog\Exception\CatalogWriteBusyException::class);
        $this->service($api, $conn)->importMissingProducts();
    }

    /**
     * The time budget covers every read of the click, not only the prices: once it
     * is spent no further read starts and the products are reported as remaining.
     */
    public function testNoReadStartsOnceTheClickSpentItsTimeBudget(): void
    {
        $conn = $this->connection(localProductIds: [], localCategoryIds: []);
        $conn->expects($this->never())->method('beginTransaction');
        $clock = 1000.0;
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([['id' => 2, 'reference' => 'A'], ['id' => 3, 'reference' => 'B']]);
        $api->method('getProductsByIds')->willReturn(self::products(2, 3));
        $api->method('getCombinationsByProductIds')->willReturnCallback(static function () use (&$clock): array {
            $clock += CatalogSyncService::MISSING_PRODUCTS_SECONDS_PER_SYNC + 1; // a very slow shop

            return [['id' => 20, 'id_product' => 2, 'price' => '0']];
        });
        foreach (['getStockAvailablesByProductIds', 'getProductOptions', 'getProductOptionValues', 'getCategoriesByIds', 'getAuthoritativePrices'] as $method) {
            $api->expects($this->never())->method($method);
        }
        $service = new class($api, $conn, $this->createMock(SyncLogRepository::class), $clock) extends CatalogSyncService {
            public function __construct(PrestaShopApiClient $api, Connection $conn, SyncLogRepository $log, private float &$clock)
            {
                parent::__construct($api, $conn, $log);
            }

            protected function now(): float
            {
                return $this->clock;
            }
        };

        $this->assertSame(['imported' => 0, 'remaining' => 2, 'deferred' => 0], $service->importMissingProducts());
    }

    /** A service whose clock is $clock (seconds), moved by the PrestaShop mocks. */
    private function serviceAtClock(PrestaShopApiClient $api, Connection $conn, float &$clock): CatalogSyncService
    {
        return new class($api, $conn, $this->createMock(SyncLogRepository::class), $clock) extends CatalogSyncService {
            public function __construct(PrestaShopApiClient $api, Connection $conn, SyncLogRepository $log, private float &$clock)
            {
                parent::__construct($api, $conn, $log);
            }

            protected function now(): float
            {
                return $this->clock;
            }
        };
    }

    /**
     * The deadline holds for the first product too: one whose prices do not fit in
     * the time left is not imported in this click (it stays remaining), and the
     * click writes nothing half priced.
     */
    public function testTheDeadlineAppliesToTheFirstProductToo(): void
    {
        $conn = $this->connection(localProductIds: [], localCategoryIds: [6]);
        $conn->expects($this->never())->method('beginTransaction');
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([['id' => 2, 'reference' => 'A']]);
        $api->method('getProductsByIds')->willReturn(self::products(2));
        $api->method('getCombinationsByProductIds')->willReturn(array_map(static fn (int $i): array => ['id' => 20 + $i, 'id_product' => 2, 'price' => '0'], range(1, 5)));
        $api->method('getProductOptions')->willReturn([]);
        $api->method('getProductOptionValues')->willReturn([]);
        $api->method('getStockAvailablesByProductIds')->willReturn([]);
        $clock = 1000.0;
        $requests = 0;
        $api->method('getAuthoritativePrices')->willReturnCallback(static function () use (&$clock, &$requests): array {
            ++$requests;
            $clock += 4; // a slow shop: 6 requests would take 24 s

            return ['ttc' => 1.21, 'net' => 1.0];
        });

        $result = $this->serviceAtClock($api, $conn, $clock)->importMissingProducts(1000.0 + 10);

        $this->assertSame(['imported' => 0, 'remaining' => 1, 'deferred' => 0], $result);
        $this->assertSame(3, $requests, 'it stops at the deadline, inside the product');
    }

    public function testTheGivenDeadlineIsTheOneThatCounts(): void
    {
        $conn = $this->connection(localProductIds: [], localCategoryIds: [6]);
        $conn->expects($this->never())->method('beginTransaction');
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([['id' => 2, 'reference' => 'A']]);
        $api->expects($this->once())->method('getProductsByIds')->willReturn(self::products(2));
        $api->expects($this->never())->method('getCombinationsByProductIds');
        $clock = 1000.0;

        // The controller's click deadline already passed (a slow outbox upload).
        $this->assertSame(['imported' => 0, 'remaining' => 1, 'deferred' => 0], $this->serviceAtClock($api, $conn, $clock)->importMissingProducts(999.0));
    }

    /**
     * A product with more sizes and colours than one click can price never fits:
     * it is left to the nightly full load (reported apart, not as remaining) and
     * the products after it are imported.
     */
    public function testAProductWithMoreCombinationsThanAClickCanPriceIsLeftToTheNightlyLoad(): void
    {
        $budget = CatalogSyncService::MISSING_PRODUCT_PRICE_REQUESTS_PER_SYNC;
        $conn = $this->connection(localProductIds: [], localCategoryIds: [6]);
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn([['id' => 2, 'reference' => 'A'], ['id' => 3, 'reference' => 'B']]);
        $api->method('getProductsByIds')->willReturn(self::products(2, 3));
        $combinations = array_map(static fn (int $i): array => ['id' => 1000 + $i, 'id_product' => 2, 'price' => '0'], range(1, $budget));
        $combinations[] = ['id' => 3001, 'id_product' => 3, 'price' => '0'];
        $api->method('getCombinationsByProductIds')->willReturn($combinations);
        $api->method('getProductOptions')->willReturn([]);
        $api->method('getProductOptionValues')->willReturn([]);
        $api->method('getStockAvailablesByProductIds')->willReturn([]);
        $priced = [];
        $api->method('getAuthoritativePrices')->willReturnCallback(static function (int $productId) use (&$priced): array {
            $priced[] = $productId;

            return ['ttc' => 1.21, 'net' => 1.0];
        });

        $result = $this->service($api, $conn)->importMissingProducts();

        $this->assertSame(['imported' => 1, 'remaining' => 0, 'deferred' => 1], $result);
        $this->assertSame([3, 3], $priced, 'not one request is spent on the product that cannot fit');
        $this->assertSame([3], $this->writtenIds('catalog_product'));
    }

    /**
     * An id the light read lists but the full read does not return (deactivated
     * meanwhile) is not reported as remaining forever, and the click moves past it
     * to the next missing ids.
     */
    public function testIdsPrestaShopDoesNotReturnAreSkippedAndTheNextOnesFillTheClick(): void
    {
        $cap = CatalogSyncService::MISSING_PRODUCTS_PER_SYNC;
        $missing = range(2, $cap + 3); // cap + 2 missing ids
        $conn = $this->connection(localProductIds: [], localCategoryIds: [6]);
        $api = $this->createMock(PrestaShopApiClient::class);
        $api->method('getProductReferences')->willReturn(array_map(static fn (int $id): array => ['id' => $id, 'reference' => 'R' . $id], $missing));
        $asked = [];
        $api->method('getProductsByIds')->willReturnCallback(static function (array $ids) use (&$asked): array {
            $asked[] = $ids;

            return self::products(...array_values(array_diff($ids, [2, 3])));
        });
        $api->method('getCombinationsByProductIds')->willReturn([]);
        $api->method('getStockAvailablesByProductIds')->willReturn([]);

        $result = $this->service($api, $conn)->importMissingProducts();

        $this->assertSame(['imported' => $cap, 'remaining' => 0, 'deferred' => 0], $result);
        $this->assertSame([$cap + 2, $cap + 3], $asked[1], 'the next ids fill the places of the unreturned ones');
    }
}
