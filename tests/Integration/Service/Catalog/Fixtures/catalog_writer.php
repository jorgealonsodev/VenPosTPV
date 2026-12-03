<?php

/*
 * One catalog writer in its own process and MySQL session, for
 * CatalogWriteOverlapMySqlIntegrationTest: php catalog_writer.php <sync|stock|import>
 * <pause-before-sql-prefix> <pause-seconds>. The connection settings come as JSON in
 * CATALOG_WRITER_DB. Writes "paused" to STDERR when it reaches the statement, and its
 * outcome as one JSON line to STDOUT.
 */

declare(strict_types=1);

require dirname(__DIR__, 5) . '/vendor/autoload.php';

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\HttpClient\MockHttpClient;
use VenPosTPV\Service\Catalog\CatalogSyncService;
use VenPosTPV\Service\PrestaShop\PrestaShopApiClient;
use VenPosTPV\Service\Sync\SyncLogRepository;

[, $role, $pausePrefix, $pauseSeconds] = $argv;

final class PausingConnection extends Connection
{
    public static string $prefix = '';
    public static float $seconds = 0.0;
    private static bool $paused = false;

    public function executeStatement($sql, array $params = [], array $types = []): int|string
    {
        if (!self::$paused && self::$prefix !== '' && str_starts_with($sql, self::$prefix)) {
            self::$paused = true;
            fwrite(\STDERR, "paused\n");
            usleep((int) (self::$seconds * 1_000_000));
        }

        return parent::executeStatement($sql, $params, $types);
    }
}

/** The shop: two products, one with a size, and their stock. */
final class FixedShop extends PrestaShopApiClient
{
    private const PRODUCTS = [
        ['id' => 1, 'name' => 'Gafas', 'reference' => 'G1', 'ean13' => '', 'price' => 10, 'id_category_default' => 2, 'active' => 1],
        ['id' => 2, 'name' => 'Gorro', 'reference' => 'G2', 'ean13' => '', 'price' => 10, 'id_category_default' => 2, 'active' => 1],
    ];
    private const COMBINATIONS = [
        ['id' => 20, 'id_product' => 2, 'reference' => 'G2-M', 'ean13' => '', 'price' => 0, 'associations' => ['product_option_values' => [['id' => 11]]]],
    ];
    private const STOCK = [
        ['id' => 100, 'id_product' => 1, 'id_product_attribute' => 0, 'quantity' => 5],
        ['id' => 101, 'id_product' => 2, 'id_product_attribute' => 20, 'quantity' => 3],
    ];

    public function __construct()
    {
        parent::__construct('http://shop.invalid', 'key', new MockHttpClient());
    }

    public function getCategories(): array { return [['id' => 2, 'name' => 'Ropa', 'id_parent' => 1, 'active' => 1]]; }
    public function getCategoriesByIds(array $ids): array { return \in_array(2, $ids, true) ? $this->getCategories() : []; }
    public function getProducts(): array { return self::PRODUCTS; }
    public function getProductReferences(): array { return array_map(static fn (array $p): array => ['id' => $p['id'], 'reference' => $p['reference']], self::PRODUCTS); }
    public function getProductsByIds(array $ids): array { return array_values(array_filter(self::PRODUCTS, static fn (array $p): bool => \in_array($p['id'], $ids, true))); }
    public function getCombinations(): array { return self::COMBINATIONS; }
    public function getCombinationsByProductIds(array $ids): array { return array_values(array_filter(self::COMBINATIONS, static fn (array $c): bool => \in_array($c['id_product'], $ids, true))); }
    public function getProductOptions(): array { return [['id' => 1, 'name' => 'Talla']]; }
    public function getProductOptionValues(): array { return [['id' => 11, 'id_attribute_group' => 1, 'name' => 'M']]; }
    public function getStockAvailables(): array { return self::STOCK; }
    public function getStockAvailablesByProductIds(array $ids): array { return array_values(array_filter(self::STOCK, static fn (array $s): bool => \in_array($s['id_product'], $ids, true))); }
    public function getAuthoritativePrices(int $productId, int $combinationId = 0): ?array { return ['ttc' => 12.1, 'net' => 10.0]; }
}

PausingConnection::$prefix = $pausePrefix === '-' ? '' : $pausePrefix;
PausingConnection::$seconds = (float) $pauseSeconds;
$settings = json_decode((string) getenv('CATALOG_WRITER_DB'), true, 512, \JSON_THROW_ON_ERROR);
$connection = DriverManager::getConnection([
    'driver' => 'pdo_mysql',
    'host' => $settings['host'],
    'port' => $settings['port'],
    'user' => $settings['user'],
    'password' => $settings['password'],
    'dbname' => $settings['name'],
    'charset' => 'utf8mb4',
    'wrapperClass' => PausingConnection::class,
]);
$service = new CatalogSyncService(new FixedShop(), $connection, new SyncLogRepository($connection));

try {
    $result = match ($role) {
        'sync' => $service->syncAll(),
        'stock' => $service->syncStock(),
        'import' => $service->importMissingProducts(),
    };
    echo json_encode(['ok' => true, 'result' => $result]), "\n";
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'class' => $e::class, 'error' => $e->getMessage(), 'previous' => $e->getPrevious()?->getMessage()]), "\n";
}
