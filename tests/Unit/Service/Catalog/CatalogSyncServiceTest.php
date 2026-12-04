<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\Service\Catalog;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use VenPosTPV\Service\Catalog\CatalogSyncService;
use VenPosTPV\Service\Catalog\Exception\CatalogSyncException;
use VenPosTPV\Service\PrestaShop\Exception\PsApiException;
use VenPosTPV\Service\PrestaShop\PrestaShopApiClient;
use VenPosTPV\Service\Sync\SyncLogEntry;
use VenPosTPV\Service\Sync\SyncLogRepository;

final class CatalogSyncServiceTest extends TestCase
{
    /** @var array<int, array{sql: string, params: array<int, mixed>}> */
    private array $capturedStatements = [];

    private function createMockConnection(): Connection
    {
        $conn = $this->createMock(Connection::class);
        $conn->method('executeStatement')->willReturn(1);
        $conn->method('isTransactionActive')->willReturn(true);
        $conn->method('fetchOne')->willReturnCallback(self::lockAnswer());

        return $conn;
    }

    /**
     * fetchOne of a connection whose catalog write lock (CatalogWriteLock) is free,
     * and with these generic free-item products set up.
     *
     * @param list<string> $events gets 'lock' and 'unlock'
     */
    private static function lockAnswer(?string $genericProducts = null, ?array &$events = null): \Closure
    {
        return static function (string $sql, array $params = []) use ($genericProducts, &$events): mixed {
            if (str_contains($sql, 'GET_LOCK')) {
                $events[] = 'lock';

                return 1;
            }
            if (str_contains($sql, 'RELEASE_LOCK')) {
                $events[] = 'unlock';

                return 1;
            }

            return $params === ['free_item.ps_products'] && $genericProducts !== null ? $genericProducts : false;
        };
    }

    private function createMockApiClient(): PrestaShopApiClient
    {
        return $this->createMock(PrestaShopApiClient::class);
    }

    private function createMockSyncLogRepo(): SyncLogRepository
    {
        return $this->createMock(SyncLogRepository::class);
    }

    public function testSyncAllPopulatesAllTables(): void
    {
        $conn = $this->createMockConnection();
        $apiClient = $this->createMockApiClient();
        $syncLogRepo = $this->createMockSyncLogRepo();

        $conn->expects($this->once())->method('beginTransaction');
        $conn->expects($this->once())->method('commit');
        $conn->expects($this->never())->method('rollBack');

        $apiClient->method('getCategories')->willReturn([
            ['id' => 1, 'name' => 'Root', 'id_parent' => 0, 'active' => 1],
        ]);
        $apiClient->method('getProducts')->willReturn([
            ['id' => 1, 'name' => 'Product 1', 'reference' => 'REF001', 'ean13' => '1234567890123', 'price' => 19.99, 'id_category_default' => 1, 'active' => 1],
        ]);
        $apiClient->method('getCombinations')->willReturn([
            ['id' => 10, 'id_product' => 1, 'reference' => 'COMB001', 'ean13' => '', 'price' => 2.50],
        ]);
        $apiClient->method('getStockAvailables')->willReturn([
            ['id_product' => 1, 'id_product_attribute' => 0, 'quantity' => 15, 'id_shop' => 1],
        ]);

        $service = new CatalogSyncService($apiClient, $conn, $syncLogRepo);
        $result = $service->syncAll();

        $this->assertSame(1, $result['categories']);
        $this->assertSame(1, $result['products']);
        $this->assertSame(1, $result['combinations']);
        $this->assertSame(1, $result['stock']);
    }

    /**
     * The remote reads take minutes with the connection idle: the server may have
     * closed it ("MySQL server has gone away"), so the write starts on a new one.
     */
    public function testSyncAllReconnectsAfterTheRemoteReadsAndBeforeWriting(): void
    {
        $calls = [];
        $conn = $this->createMock(Connection::class);
        $conn->method('executeStatement')->willReturn(1);
        $conn->method('isTransactionActive')->willReturnCallback(static fn (): bool => \in_array('begin', $calls, true));
        $conn->method('fetchOne')->willReturnCallback(self::lockAnswer(null, $calls));
        $conn->method('close')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'close';
        });
        $conn->method('beginTransaction')->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'begin';

            return true;
        });

        $apiClient = $this->createMockApiClient();
        $apiClient->method('getCategories')->willReturn([]);
        $apiClient->method('getProducts')->willReturn([]);
        $apiClient->method('getCombinations')->willReturn([]);
        $apiClient->method('getStockAvailables')->willReturnCallback(static function () use (&$calls): array {
            $calls[] = 'remote';

            return [];
        });

        (new CatalogSyncService($apiClient, $conn, $this->createMockSyncLogRepo()))->syncAll();

        $this->assertSame(['remote', 'close', 'lock', 'begin'], \array_slice($calls, 0, 4), 'the write lock is taken on the new connection');
    }

    public function testSyncAllKeepsTheConnectionOfACallerThatIsInsideATransaction(): void
    {
        $conn = $this->createMockConnection(); // isTransactionActive: true
        $conn->expects($this->never())->method('close');

        $apiClient = $this->createMockApiClient();
        $apiClient->method('getCategories')->willReturn([]);
        $apiClient->method('getProducts')->willReturn([]);
        $apiClient->method('getCombinations')->willReturn([]);
        $apiClient->method('getStockAvailables')->willReturn([]);

        (new CatalogSyncService($apiClient, $conn, $this->createMockSyncLogRepo()))->syncAll();
    }

    public function testSyncStockOnlyModifiesStockTable(): void
    {
        $conn = $this->createMockConnection();
        $apiClient = $this->createMockApiClient();
        $syncLogRepo = $this->createMockSyncLogRepo();

        $conn->expects($this->once())->method('beginTransaction');
        $conn->expects($this->once())->method('commit');
        $conn->expects($this->never())->method('rollBack');

        $apiClient->method('getStockAvailables')->willReturn([
            ['id_product' => 1, 'id_product_attribute' => 0, 'quantity' => 99, 'id_shop' => 1],
        ]);

        $service = new CatalogSyncService($apiClient, $conn, $syncLogRepo);
        $result = $service->syncStock();

        $this->assertSame(1, $result['stock']);
    }

    public function testSyncAllWithEmptyCatalogTruncatesTables(): void
    {
        $conn = $this->createMockConnection();
        $apiClient = $this->createMockApiClient();
        $syncLogRepo = $this->createMockSyncLogRepo();

        $apiClient->method('getCategories')->willReturn([]);
        $apiClient->method('getProducts')->willReturn([]);
        $apiClient->method('getCombinations')->willReturn([]);
        $apiClient->method('getStockAvailables')->willReturn([]);

        $service = new CatalogSyncService($apiClient, $conn, $syncLogRepo);
        $result = $service->syncAll();

        $this->assertSame(0, $result['products']);
        $this->assertSame(0, $result['combinations']);
        $this->assertSame(0, $result['stock']);
        $this->assertSame(0, $result['categories']);
    }

    public function testSyncAllLeavesTheDatabaseUntouchedWhenARemoteReadFails(): void
    {
        $conn = $this->createCapturingConnection();
        $apiClient = $this->createMockApiClient();
        $syncLogRepo = $this->createMockSyncLogRepo();

        // Remote reads now happen before the write transaction, so a failed read
        // cannot leave a half-written catalog behind: nothing is opened at all.
        $conn->expects($this->never())->method('beginTransaction');
        $conn->expects($this->never())->method('rollBack');
        $conn->expects($this->never())->method('commit');

        $apiClient->method('getCategories')->willReturn([
            ['id' => 1, 'name' => 'Root', 'id_parent' => 0, 'active' => 1],
        ]);
        $apiClient->method('getProducts')->willReturn([
            ['id' => 2, 'name' => 'Product 2', 'reference' => 'REF002', 'ean13' => '', 'price' => 10.00, 'id_category_default' => 1, 'active' => 1],
        ]);
        $apiClient->method('getCombinations')->willThrowException(new \RuntimeException('API error'));

        $service = new CatalogSyncService($apiClient, $conn, $syncLogRepo);

        $this->expectException(CatalogSyncException::class);

        try {
            $service->syncAll();
        } finally {
            $this->assertSame([], $this->capturedStatements, 'no statement may run when a remote read fails');
        }
    }

    public function testSyncAllReplacesStaleData(): void
    {
        $conn = $this->createMockConnection();
        $apiClient = $this->createMockApiClient();
        $syncLogRepo = $this->createMockSyncLogRepo();

        $apiClient->method('getCategories')->willReturn([
            ['id' => 2, 'name' => 'New Cat', 'id_parent' => 0, 'active' => 1],
        ]);
        $apiClient->method('getProducts')->willReturn([
            ['id' => 2, 'name' => 'New Product', 'reference' => 'NEW001', 'ean13' => '', 'price' => 29.99, 'id_category_default' => 2, 'active' => 1],
        ]);
        $apiClient->method('getCombinations')->willReturn([]);
        $apiClient->method('getStockAvailables')->willReturn([]);

        $service = new CatalogSyncService($apiClient, $conn, $syncLogRepo);
        $result = $service->syncAll();

        $this->assertSame(1, $result['categories']);
        $this->assertSame(1, $result['products']);
    }

    public function testSyncAllLogsEachInboundSourceWithRowCounts(): void
    {
        $conn = $this->createMockConnection();
        $apiClient = $this->createMockApiClient();
        $syncLogRepo = $this->createMockSyncLogRepo();

        $apiClient->method('getCategories')->willReturn([]);
        $apiClient->method('getProducts')->willReturn([]);
        $apiClient->method('getCombinations')->willReturn([]);
        $apiClient->method('getStockAvailables')->willReturn([]);

        $expectedUpserts = [
            ['catalog', 'inbound', 0],
            ['stock', 'inbound', 0],
            ['prices', 'inbound', 0],
        ];
        $upsertIndex = 0;
        $syncLogRepo->expects($this->exactly(3))
            ->method('upsert')
            ->willReturnCallback(function (string $source, string $direction, \DateTimeInterface $timestamp, int $rowCount) use (&$expectedUpserts, &$upsertIndex): void {
                self::assertSame($expectedUpserts[$upsertIndex][0], $source);
                self::assertSame($expectedUpserts[$upsertIndex][1], $direction);
                self::assertInstanceOf(\DateTimeImmutable::class, $timestamp);
                self::assertSame($expectedUpserts[$upsertIndex][2], $rowCount);
                ++$upsertIndex;
            });

        $service = new CatalogSyncService($apiClient, $conn, $syncLogRepo);
        $service->syncAll();

        self::assertSame(3, $upsertIndex);
    }

    public function testSyncStockLogsStockSyncTimestamp(): void
    {
        $conn = $this->createMockConnection();
        $apiClient = $this->createMockApiClient();
        $syncLogRepo = $this->createMockSyncLogRepo();

        $apiClient->method('getStockAvailables')->willReturn([
            ['id_product' => 1, 'id_product_attribute' => 0, 'quantity' => 99, 'id_shop' => 1],
        ]);

        $syncLogRepo->expects($this->once())
            ->method('upsert')
            ->with(
                'stock',
                'inbound',
                $this->isInstanceOf(\DateTimeInterface::class),
                $this->anything()
            );

        $service = new CatalogSyncService($apiClient, $conn, $syncLogRepo);
        $service->syncStock();
    }

    /**
     * Records every statement so a test can assert which column values are written.
     */
    private function createCapturingConnection(?string $genericProducts = null): Connection
    {
        $this->capturedStatements = [];
        $conn = $this->createMock(Connection::class);
        $conn->method('isTransactionActive')->willReturn(true);
        $conn->method('fetchOne')->willReturnCallback(self::lockAnswer($genericProducts));
        $conn->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params = []): int {
                $this->capturedStatements[] = ['sql' => $sql, 'params' => $params];

                return 1;
            });

        return $conn;
    }

    /**
     * @return array<int, mixed>
     */
    private function capturedParamsForTable(string $table): array
    {
        $params = [];
        foreach ($this->capturedStatements as $statement) {
            if (str_contains($statement['sql'], "INSERT INTO `{$table}`")) {
                $params = array_merge($params, $statement['params']);
            }
        }

        return $params;
    }

    public function testSyncAllStoresTheTaxIncludedPriceForProductsAndCombinations(): void
    {
        $conn = $this->createCapturingConnection();
        $apiClient = $this->createMockApiClient();
        $syncLogRepo = $this->createMockSyncLogRepo();

        $apiClient->method('getProducts')->willReturn([
            ['id' => 1, 'name' => 'Product 1', 'reference' => 'REF001', 'ean13' => '', 'price' => 23.90, 'active' => 1],
        ]);
        $apiClient->method('getCombinations')->willReturn([
            ['id' => 10, 'id_product' => 1, 'reference' => 'COMB010', 'ean13' => '', 'price' => 0.0],
        ]);
        $apiClient->method('getStockAvailables')->willReturn([]);
        $apiClient->method('getAuthoritativePrices')
            ->willReturnCallback(static fn (int $productId, int $combinationId = 0): array => $combinationId > 0
                ? ['ttc' => 25.96, 'net' => 21.45]
                : ['ttc' => 23.14, 'net' => 19.12]);

        $service = new CatalogSyncService($apiClient, $conn, $syncLogRepo);
        $result = $service->syncAll();

        $productParams = $this->capturedParamsForTable('catalog_product');
        $this->assertContains(23.90, $productParams, 'the base price must keep being stored');
        $this->assertContains(23.14, $productParams, 'the authoritative tax-included price must be stored');

        $combinationParams = $this->capturedParamsForTable('catalog_combination');
        $this->assertContains(25.96, $combinationParams, 'the combination keeps its absolute tax-included price');

        $this->assertSame(2, $result['ttc_prices'], 'products and combinations with a resolved price are counted');
    }

    public function testProductImageUrlsArePublicAndNeverCarryTheApiKey(): void
    {
        // The catalog goes to every till browser: the webservice key must not.
        $conn = $this->createCapturingConnection();
        $apiClient = $this->createMockApiClient();
        $apiClient->method('getProducts')->willReturn([
            ['id' => 1, 'name' => 'Product 1', 'reference' => 'REF001', 'ean13' => '', 'price' => 10.0, 'active' => 1, 'id_default_image' => 123],
            ['id' => 2, 'name' => 'Product 2', 'reference' => 'REF002', 'ean13' => '', 'price' => 10.0, 'active' => 1, 'id_default_image' => 0],
        ]);
        $apiClient->method('getCombinations')->willReturn([]);
        $apiClient->method('getStockAvailables')->willReturn([]);

        (new CatalogSyncService($apiClient, $conn, $this->createMockSyncLogRepo(), 'https://shop.example.com/'))->syncAll();

        $params = $this->capturedParamsForTable('catalog_product');
        $this->assertContains('https://shop.example.com/img/p/1/2/3/123-home_default.jpg', $params);
        foreach ($params as $value) {
            $this->assertStringNotContainsString('ws_key', (string) $value);
        }
    }

    public function testSyncAllStoresTheTaxExcludedPriceWithReductionsApplied(): void
    {
        $conn = $this->createCapturingConnection();
        $apiClient = $this->createMockApiClient();
        $syncLogRepo = $this->createMockSyncLogRepo();

        $apiClient->method('getProducts')->willReturn([
            ['id' => 1, 'name' => 'Product 1', 'reference' => 'REF001', 'ean13' => '', 'price' => 23.90, 'active' => 1],
        ]);
        $apiClient->method('getCombinations')->willReturn([]);
        $apiClient->method('getStockAvailables')->willReturn([]);
        $apiClient->method('getAuthoritativePrices')
            ->willReturn(['ttc' => 23.14, 'net' => 19.12]);

        $service = new CatalogSyncService($apiClient, $conn, $syncLogRepo);
        $service->syncAll();

        $productParams = $this->capturedParamsForTable('catalog_product');
        $this->assertContains(23.14, $productParams, 'the tax-included price is stored');
        $this->assertContains(19.12, $productParams, 'the tax-excluded price with reductions is stored, so VAT is price_ttc - price_net');
        $this->assertContains(23.90, $productParams, 'the raw Web Service base price is still stored');
    }

    public function testSyncAllStoresNullTaxIncludedPriceAndStillCompletesWhenTheLookupFails(): void
    {
        $conn = $this->createCapturingConnection();
        $apiClient = $this->createMockApiClient();
        $syncLogRepo = $this->createMockSyncLogRepo();

        $apiClient->method('getProducts')->willReturn([
            ['id' => 1, 'name' => 'Product 1', 'reference' => 'REF001', 'ean13' => '', 'price' => 23.90, 'active' => 1],
        ]);
        $apiClient->method('getCombinations')->willReturn([]);
        $apiClient->method('getStockAvailables')->willReturn([]);
        $apiClient->method('getAuthoritativePrices')->willThrowException(new PsApiException('PS API down'));

        $service = new CatalogSyncService($apiClient, $conn, $syncLogRepo);
        $result = $service->syncAll();

        $productParams = $this->capturedParamsForTable('catalog_product');
        $this->assertContains(23.90, $productParams, 'the base price is still stored so the catalog stays usable');
        $this->assertContains(null, $productParams, 'the missing tax-included price is stored as NULL');
        $this->assertSame(1, $result['products'], 'a failed price lookup must not abort the sync');
        $this->assertSame(0, $result['ttc_prices']);
    }

    public function testSyncAllResolvesTaxIncludedPricesBeforeOpeningTheWriteTransaction(): void
    {
        $events = [];
        $conn = $this->createMock(Connection::class);
        $conn->method('isTransactionActive')->willReturn(true);
        $conn->method('executeStatement')->willReturn(1);
        $conn->method('fetchOne')->willReturnCallback(self::lockAnswer());
        $conn->method('beginTransaction')->willReturnCallback(function () use (&$events): void {
            $events[] = 'begin';
        });
        $conn->method('commit')->willReturnCallback(function () use (&$events): void {
            $events[] = 'commit';
        });

        $apiClient = $this->createMockApiClient();
        $syncLogRepo = $this->createMockSyncLogRepo();
        $apiClient->method('getProducts')->willReturn([
            ['id' => 1, 'name' => 'Product 1', 'reference' => 'REF001', 'ean13' => '', 'price' => 23.90, 'active' => 1],
        ]);
        $apiClient->method('getCombinations')->willReturn([]);
        $apiClient->method('getStockAvailables')->willReturn([]);
        $apiClient->method('getAuthoritativePrices')->willReturnCallback(function () use (&$events): array {
            $events[] = 'ttc';

            return ['ttc' => 23.14, 'net' => 19.12];
        });

        $service = new CatalogSyncService($apiClient, $conn, $syncLogRepo);
        $service->syncAll();

        $this->assertSame(['ttc', 'begin', 'commit'], $events, 'no HTTP price request may run inside the write transaction');
    }

    /** A shop where the free item setup created 22 (21 %) and 23 (10 %, reference only). */
    private function createConnectionWithGenericProducts(): Connection
    {
        return $this->createCapturingConnection(json_encode(['21.00' => ['id_product' => 22, 'slots' => ['1' => 2201, '2' => 2202]]], \JSON_THROW_ON_ERROR));
    }

    /** docs/prd/articulo-libre.md, A5.2 and criterion 11: never in catalog_product nor the search. */
    public function testSyncAllLeavesTheGenericFreeItemProductsOut(): void
    {
        $conn = $this->createConnectionWithGenericProducts();
        $apiClient = $this->createMockApiClient();
        $apiClient->method('getProducts')->willReturn([
            ['id' => 1, 'name' => 'Camiseta', 'reference' => 'REF001', 'price' => 10.0, 'active' => 1],
            ['id' => 22, 'name' => 'Artículo libre TPV 21 %', 'reference' => 'renamed by someone', 'price' => 99999.0, 'active' => 1],
            ['id' => 23, 'name' => 'Artículo libre TPV 10 %', 'reference' => 'TPV-LIBRE-10', 'price' => 99999.0, 'active' => 1],
        ]);
        $apiClient->method('getCombinations')->willReturn([
            ['id' => 10, 'id_product' => 1, 'reference' => 'COMB010', 'price' => 0.0],
            ['id' => 2201, 'id_product' => 22, 'reference' => 'TPV-LIBRE-21-1', 'price' => 0.0],
            ['id' => 2301, 'id_product' => 23, 'reference' => 'TPV-LIBRE-10-1', 'price' => 0.0],
        ]);
        $apiClient->method('getStockAvailables')->willReturn([
            ['id' => 1, 'id_product' => 1, 'id_product_attribute' => 10, 'quantity' => 4],
            ['id' => 2, 'id_product' => 22, 'id_product_attribute' => 2201, 'quantity' => -3],
            ['id' => 3, 'id_product' => 23, 'id_product_attribute' => 0, 'quantity' => 0],
        ]);
        $priced = [];
        $apiClient->method('getAuthoritativePrices')->willReturnCallback(static function (int $productId, int $combinationId = 0) use (&$priced): array {
            $priced[] = $productId;

            return ['ttc' => 12.1, 'net' => 10.0];
        });

        $result = (new CatalogSyncService($apiClient, $conn, $this->createMockSyncLogRepo()))->syncAll();

        $this->assertSame(1, $result['products']);
        $this->assertSame(1, $result['combinations']);
        $this->assertSame(1, $result['stock']);
        $this->assertSame([1, 1], $priced, 'no price is asked for the generic products');
        foreach (['catalog_product', 'catalog_combination', 'catalog_stock'] as $table) {
            $params = $this->capturedParamsForTable($table);
            $this->assertNotContains(22, $params, $table);
            $this->assertNotContains(23, $params, $table);
        }
    }

    public function testSyncStockLeavesTheGenericFreeItemProductsOut(): void
    {
        $conn = $this->createConnectionWithGenericProducts();
        $apiClient = $this->createMockApiClient();
        $apiClient->method('getStockAvailables')->willReturn([
            ['id' => 1, 'id_product' => 1, 'id_product_attribute' => 0, 'quantity' => 4],
            ['id' => 2, 'id_product' => 22, 'id_product_attribute' => 2201, 'quantity' => -3],
        ]);

        $result = (new CatalogSyncService($apiClient, $conn, $this->createMockSyncLogRepo()))->syncStock();

        $this->assertSame(1, $result['stock']);
        $this->assertNotContains(22, $this->capturedParamsForTable('catalog_stock'));
    }

    /**
     * «Modo edición»: the EAN and reference edited at the till live in
     * catalog_override, which neither the full sync nor the stock sync may empty
     * or rewrite (they replace only the synced catalog tables).
     */
    public function testNeitherSyncTouchesTheLocalOverrides(): void
    {
        $conn = $this->createCapturingConnection();
        $apiClient = $this->createMockApiClient();
        $apiClient->method('getCategories')->willReturn([['id' => 2, 'name' => 'Cat', 'id_parent' => 0, 'active' => 1]]);
        $apiClient->method('getProducts')->willReturn([['id' => 2, 'name' => 'P', 'reference' => 'R', 'ean13' => '4006381333931', 'price' => 10, 'id_category_default' => 2, 'active' => 1]]);
        $apiClient->method('getCombinations')->willReturn([]);
        $apiClient->method('getStockAvailables')->willReturn([['id' => 9, 'id_product' => 2, 'id_product_attribute' => 0, 'quantity' => 4]]);

        $service = new CatalogSyncService($apiClient, $conn, $this->createMockSyncLogRepo());
        $service->syncAll();
        $service->syncStock();

        $deleted = [];
        foreach ($this->capturedStatements as $statement) {
            $this->assertStringNotContainsString('catalog_override', $statement['sql']);
            if (preg_match('/^DELETE FROM `(\w+)`/', $statement['sql'], $m) === 1) {
                $deleted[] = $m[1];
            }
        }
        $this->assertSame(['catalog_stock', 'catalog_combination_attribute', 'catalog_combination', 'catalog_product', 'catalog_category', 'catalog_stock'], $deleted);
    }

    /**
     * PrestaShop 9 returns every multilingual field as a list of language entries.
     * The language 1 value must be stored, and no array may reach the database:
     * PDO turns it into the literal "Array" with an "Array to string conversion" warning.
     */
    public function testSyncAllStoresTheLanguageOneNameOfTheMultilingualListShape(): void
    {
        $names = $this->syncNamesFrom(
            [['id' => '1', 'value' => 'Inicio'], ['id' => '2', 'value' => 'Home']],
            [['id' => '1', 'value' => 'Camiseta'], ['id' => '2', 'value' => 'T-shirt']],
            [['id' => '1', 'value' => 'Talla'], ['id' => '2', 'value' => 'Size']],
            [['id' => '1', 'value' => 'Pequeña'], ['id' => '2', 'value' => 'Small']],
        );

        $this->assertSame(['Inicio', 'Camiseta', 'Talla', 'Pequeña'], $names);
    }

    /** The plain-string shape some PrestaShop versions return keeps giving the same names. */
    public function testSyncAllStoresPlainStringNamesAsBefore(): void
    {
        $names = $this->syncNamesFrom('Inicio', 'Camiseta', 'Talla', 'Pequeña');

        $this->assertSame(['Inicio', 'Camiseta', 'Talla', 'Pequeña'], $names);
    }

    /**
     * Runs a full sync of one category, product, option group and option value with
     * the given name fields, turning any PHP warning into a failure.
     *
     * @return array{0: mixed, 1: mixed, 2: mixed, 3: mixed} category, product, group and attribute names as stored
     */
    private function syncNamesFrom(mixed $category, mixed $product, mixed $group, mixed $value): array
    {
        $conn = $this->createCapturingConnection();
        $apiClient = $this->createMockApiClient();
        $apiClient->method('getCategories')->willReturn([['id' => 2, 'name' => $category, 'id_parent' => 1, 'active' => 1]]);
        $apiClient->method('getProducts')->willReturn([['id' => 1, 'name' => $product, 'reference' => 'REF001', 'ean13' => '', 'price' => 10.0, 'id_category_default' => 2, 'active' => 1]]);
        $apiClient->method('getCombinations')->willReturn([
            ['id' => 10, 'id_product' => 1, 'reference' => 'C10', 'ean13' => '', 'price' => 0.0, 'associations' => ['product_option_values' => [['id' => 5]]]],
        ]);
        $apiClient->method('getProductOptions')->willReturn([['id' => 3, 'name' => $group]]);
        $apiClient->method('getProductOptionValues')->willReturn([['id' => 5, 'id_attribute_group' => 3, 'name' => $value, 'color' => '']]);
        $apiClient->method('getStockAvailables')->willReturn([]);

        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            (new CatalogSyncService($apiClient, $conn, $this->createMockSyncLogRepo()))->syncAll();
        } finally {
            restore_error_handler();
        }

        foreach ($this->capturedStatements as $statement) {
            foreach ($statement['params'] as $param) {
                $this->assertTrue($param === null || \is_scalar($param), 'no array may be bound to a statement: ' . $statement['sql']);
            }
        }

        $category = $this->capturedParamsForTable('catalog_category');
        $productRow = $this->capturedParamsForTable('catalog_product');
        $attribute = $this->capturedParamsForTable('catalog_combination_attribute');

        // Columns: category (id, name, …); product (id, name, …); attribute (combination_id, group_name, attribute_name, color).
        return [$category[1] ?? null, $productRow[1] ?? null, $attribute[1] ?? null, $attribute[2] ?? null];
    }

    /**
     * The full, the stock sync and the import of missing products share one write
     * lock (CatalogWriteLock): row locks cannot order them on an empty catalog.
     * The syncs hold it only while writing and always give it back.
     */
    public function testBothSyncsWriteInsideTheCatalogLockAndReleaseIt(): void
    {
        foreach (['syncAll', 'syncStock'] as $method) {
            $events = [];
            $conn = $this->createMock(Connection::class);
            $conn->method('isTransactionActive')->willReturnCallback(static fn (): bool => \in_array('begin', $events, true) && !\in_array('commit', $events, true));
            $conn->method('fetchOne')->willReturnCallback(self::lockAnswer(null, $events));
            $conn->method('beginTransaction')->willReturnCallback(static function () use (&$events): bool {
                $events[] = 'begin';

                return true;
            });
            $conn->method('commit')->willReturnCallback(static function () use (&$events): bool {
                $events[] = 'commit';

                return true;
            });
            $conn->method('executeStatement')->willReturn(1);
            $apiClient = $this->createMockApiClient();
            $apiClient->method('getStockAvailables')->willReturnCallback(static function () use (&$events): array {
                $events[] = 'remote';

                return [];
            });

            (new CatalogSyncService($apiClient, $conn, $this->createMockSyncLogRepo()))->{$method}();

            $this->assertSame(['remote', 'lock', 'begin', 'commit', 'unlock'], $events, $method . ': PrestaShop is read before the lock');
        }
    }

    public function testASyncThatCannotTakeTheCatalogLockWritesNothing(): void
    {
        foreach (['syncAll', 'syncStock'] as $method) {
            $conn = $this->createMock(Connection::class);
            $conn->method('fetchOne')->willReturnCallback(static fn (string $sql): mixed => str_contains($sql, 'GET_LOCK') ? 0 : false);
            $conn->expects($this->never())->method('beginTransaction');
            $conn->expects($this->never())->method('executeStatement');
            $apiClient = $this->createMockApiClient();
            $apiClient->method('getStockAvailables')->willReturn([]);

            try {
                (new CatalogSyncService($apiClient, $conn, $this->createMockSyncLogRepo()))->{$method}();
                $this->fail($method . ' must fail while the lock is busy');
            } catch (CatalogSyncException $e) {
                $this->assertInstanceOf(\VenPosTPV\Service\Catalog\Exception\CatalogWriteBusyException::class, $e->getPrevious());
            }
        }
    }

    public function testAFailedWriteStillReleasesTheCatalogLock(): void
    {
        $events = [];
        $conn = $this->createMock(Connection::class);
        $conn->method('isTransactionActive')->willReturn(true);
        $conn->method('fetchOne')->willReturnCallback(self::lockAnswer(null, $events));
        $conn->method('executeStatement')->willThrowException(new \RuntimeException('disk full'));
        $apiClient = $this->createMockApiClient();
        $apiClient->method('getStockAvailables')->willReturn([]);

        try {
            (new CatalogSyncService($apiClient, $conn, $this->createMockSyncLogRepo()))->syncStock();
            $this->fail('the write fails');
        } catch (CatalogSyncException) {
        }

        $this->assertSame(['lock', 'unlock'], $events);
    }

    public function testTheTimerReadSkipsWithoutAskingPrestaShopWhileAnotherTimerReadRuns(): void
    {
        $sqls = [];
        $conn = $this->createMock(Connection::class);
        $conn->method('fetchOne')->willReturnCallback(static function (string $sql, array $params = []) use (&$sqls): mixed {
            $sqls[] = [$sql, $params];

            return str_contains($sql, 'tpv_stock_read_') && str_contains($sql, 'GET_LOCK') ? 0 : 1;
        });
        $apiClient = $this->createMockApiClient();
        $apiClient->expects($this->never())->method('getStockAvailables');

        $result = (new CatalogSyncService($apiClient, $conn, $this->createMockSyncLogRepo()))->syncStockUnlessRunning();

        $this->assertNull($result);
        $this->assertSame([0], $sqls[0][1], 'it does not wait for the lock');
        $this->assertCount(1, $sqls, 'nothing else ran');
    }

    public function testTheTimerReadReadsTheStockAndFreesItsLock(): void
    {
        $sqls = [];
        $conn = $this->createMock(Connection::class);
        $conn->method('isTransactionActive')->willReturn(true);
        $conn->method('executeStatement')->willReturn(1);
        $conn->method('fetchOne')->willReturnCallback(static function (string $sql) use (&$sqls): mixed {
            $sqls[] = $sql;

            return 1;
        });
        $apiClient = $this->createMockApiClient();
        $apiClient->expects($this->once())->method('getStockAvailables')->willReturn([]);

        $result = (new CatalogSyncService($apiClient, $conn, $this->createMockSyncLogRepo()))->syncStockUnlessRunning();

        $this->assertSame(['stock' => 0], $result);
        $this->assertStringContainsString('RELEASE_LOCK', end($sqls));
        $this->assertStringContainsString('tpv_stock_read_', end($sqls));
    }

    /** The manual click passes a short wait; the cron and the timer keep the default. */
    public function testTheStockSyncWaitsForTheCatalogLockAsLongAsItIsTold(): void
    {
        $waits = [];
        $conn = $this->createMock(Connection::class);
        $conn->method('isTransactionActive')->willReturn(true);
        $conn->method('executeStatement')->willReturn(1);
        $conn->method('fetchOne')->willReturnCallback(static function (string $sql, array $params = []) use (&$waits): mixed {
            if (str_contains($sql, 'GET_LOCK')) {
                $waits[] = $params[0];
            }

            return 1;
        });
        $apiClient = $this->createMockApiClient();
        $apiClient->method('getStockAvailables')->willReturn([]);
        $service = new CatalogSyncService($apiClient, $conn, $this->createMockSyncLogRepo());

        $service->syncStock();
        $service->syncStock(2);

        $this->assertSame([CatalogSyncService::STOCK_LOCK_WAIT_SECONDS, 2], $waits);
    }

    /** @param array<string, SyncLogEntry> $lastSyncs */
    private function serviceWithLastSyncs(array $lastSyncs): CatalogSyncService
    {
        $log = $this->createMock(SyncLogRepository::class);
        $log->method('getLastSyncsByDirection')->with('inbound')->willReturn($lastSyncs);

        return new CatalogSyncService($this->createMock(PrestaShopApiClient::class), $this->createMock(Connection::class), $log);
    }

    private static function entry(string $type, string $syncedAt): SyncLogEntry
    {
        return new SyncLogEntry(1, $type, 'inbound', new \DateTimeImmutable($syncedAt), 10, new \DateTimeImmutable($syncedAt));
    }

    public function testTheStockCountsAsFreshOnlyWhenItsLastSyncIsRecentEnough(): void
    {
        $this->assertTrue($this->serviceWithLastSyncs(['stock' => self::entry('stock', '-30 seconds')])->stockSyncedWithin(90));
        $this->assertFalse($this->serviceWithLastSyncs(['stock' => self::entry('stock', '-200 seconds')])->stockSyncedWithin(90));
        // Another kind synced just now says nothing about the stock.
        $this->assertFalse($this->serviceWithLastSyncs(['catalog' => self::entry('catalog', '-5 seconds')])->stockSyncedWithin(90));
        $this->assertFalse($this->serviceWithLastSyncs([])->stockSyncedWithin(90));
    }

    public function testAStockSyncDatedInTheFutureIsNotFresh(): void
    {
        // A clock that was ahead must not stop the stock from being refreshed for hours.
        $this->assertFalse($this->serviceWithLastSyncs(['stock' => self::entry('stock', '+1 hour')])->stockSyncedWithin(90));
    }

    public function testAnUnreadableSyncLogIsNotFresh(): void
    {
        $log = $this->createMock(SyncLogRepository::class);
        $log->method('getLastSyncsByDirection')->willThrowException(new \RuntimeException('db down'));
        $service = new CatalogSyncService($this->createMock(PrestaShopApiClient::class), $this->createMock(Connection::class), $log);

        $this->assertFalse($service->stockSyncedWithin(90));
    }
}
