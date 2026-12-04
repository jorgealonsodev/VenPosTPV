<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Catalog;

use Closure;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use VenPosTPV\Service\Checkout\FreeItemSettingsStore;
use VenPosTPV\Service\Catalog\Exception\CatalogSyncException;
use VenPosTPV\Service\Catalog\Exception\CatalogWriteBusyException;
use VenPosTPV\Service\PrestaShop\PrestaShopApiClient;
use VenPosTPV\Service\Stock\PendingUploadStock;
use VenPosTPV\Service\Sync\SyncLogRepository;

class CatalogSyncService
{
    /** Reference of the module's generic free item products (TPV-LIBRE-21, TPV-LIBRE-21-1…). */
    public const FREE_ITEM_REFERENCE_PREFIX = 'TPV-LIBRE-';

    /** Products one manual sync imports at most (importMissingProducts). */
    public const MISSING_PRODUCTS_PER_SYNC = 50;

    /**
     * Price requests one manual sync makes at most: one per product and per
     * combination, about a tenth of a second each, so the click stays well within
     * the hosting's 35 s limit.
     */
    public const MISSING_PRODUCT_PRICE_REQUESTS_PER_SYNC = 150;

    /**
     * Seconds of PrestaShop reads one manual sync may spend importing: no further
     * read starts once they are spent. The click also uploads the outbox and may
     * refresh the stock, within the hosting's 35 s.
     */
    public const MISSING_PRODUCTS_SECONDS_PER_SYNC = 15;

    /** Reads of the product data one click makes at most to fill its batch (importMissingProducts). */
    public const PRODUCT_READS_PER_SYNC = 3;

    /** How long a click waits for CatalogWriteLock before giving up (it says so). */
    public const IMPORT_LOCK_WAIT_SECONDS = 3;

    /** How long the full sync (cron) waits for CatalogWriteLock. */
    public const SYNC_LOCK_WAIT_SECONDS = 120;

    /** How long the stock sync (cron, the POS timer) waits for CatalogWriteLock. */
    public const STOCK_LOCK_WAIT_SECONDS = 10;

    public function __construct(
        private readonly PrestaShopApiClient $apiClient,
        private readonly Connection $connection,
        private readonly SyncLogRepository $syncLogRepo,
        private readonly string $psShopUrl = '',
    ) {
    }

    /**
     * @return array{products: int, combinations: int, combination_attributes: int, stock: int, categories: int, ttc_prices: int}
     */
    public function syncAll(): array
    {
        // Remote reads happen before the write transaction: the request sequence is
        // long and holding a transaction open across HTTP calls blocks the catalog,
        // and a failed read then leaves the stored catalog untouched.
        try {
            $categories = $this->apiClient->getCategories();
            $products = $this->apiClient->getProducts();
            $combinations = $this->apiClient->getCombinations();
            $options = $this->apiClient->getProductOptions();
            $optionValues = $this->apiClient->getProductOptionValues();
            $stockAvailables = $this->apiClient->getStockAvailables();
            [$products, $combinations, $stockAvailables] = $this->withoutGenericFreeItemProducts($products, $combinations, $stockAvailables);
            $authoritativePrices = $this->fetchAuthoritativePrices($products, $combinations);
        } catch (CatalogSyncException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw CatalogSyncException::fromPrevious($e);
        }

        $taxIncludedPriceCount = 0;
        foreach (['products', 'combinations'] as $kind) {
            foreach ($authoritativePrices[$kind] as $prices) {
                if ($prices['ttc'] !== null) {
                    ++$taxIncludedPriceCount;
                }
            }
        }

        // The remote reads above take minutes on a real shop and the connection sat
        // idle meanwhile: the server may have closed it ("MySQL server has gone
        // away"). Closing it makes the write start on a new one. A caller that is
        // inside a transaction keeps its connection.
        if (!$this->connection->isTransactionActive()) {
            $this->connection->close();
        }

        $lock = $this->acquireWriteLock(self::SYNC_LOCK_WAIT_SECONDS);
        $this->connection->beginTransaction();

        try {
            $this->truncateTable('catalog_stock');
            $this->truncateTable('catalog_combination_attribute');
            $this->truncateTable('catalog_combination');
            $this->truncateTable('catalog_product');
            $this->truncateTable('catalog_category');

            $categoryCount = $this->batchInsert('catalog_category', $categories, self::categoryRowMapper());
            $productCount = $this->batchInsert('catalog_product', $products, self::productRowMapper($this->psShopUrl, $authoritativePrices['products']));
            $combinationCount = $this->batchInsert('catalog_combination', $combinations, self::combinationRowMapper($this->psShopUrl, $authoritativePrices['combinations']));

            $valueMap = self::optionValueMap($options, $optionValues);
            $combinationAttributeCount = 0;
            foreach ($combinations as $comb) {
                $combinationAttributeCount += $this->executeBatchInsert('catalog_combination_attribute', self::combinationAttributeRows($comb, $valueMap));
            }

            // Read after catalog_stock is locked by the DELETE above, in the same
            // transaction, so a checkout either committed before (its sale is counted
            // here) or waits and decrements the new rows afterwards.
            $owed = (new PendingUploadStock($this->connection))->owedByPendingUploads();
            $stockCount = $this->batchInsert(
                'catalog_stock',
                $stockAvailables,
                self::stockRowMapper($owed)
            );

            $this->connection->commit();

            $this->syncLogRepo->upsert('catalog', 'inbound', new \DateTimeImmutable(), $productCount);
            $this->syncLogRepo->upsert('stock', 'inbound', new \DateTimeImmutable(), $stockCount);
            // The row count reports how many products and combinations got an
            // authoritative tax-included price, so a partial price lookup is visible.
            $this->syncLogRepo->upsert('prices', 'inbound', new \DateTimeImmutable(), $taxIncludedPriceCount);

            return [
                'products' => $productCount,
                'combinations' => $combinationCount,
                'combination_attributes' => $combinationAttributeCount,
                'stock' => $stockCount,
                'categories' => $categoryCount,
                'ttc_prices' => $taxIncludedPriceCount,
            ];
        } catch (CatalogSyncException $e) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw CatalogSyncException::fromPrevious($e);
        } finally {
            $lock->release();
        }
    }

    /**
     * @throws CatalogSyncException wrapping CatalogWriteBusyException when another
     *                              catalog write still holds the lock
     */
    private function acquireWriteLock(int $seconds): CatalogWriteLock
    {
        $lock = new CatalogWriteLock($this->connection);
        try {
            $acquired = $lock->acquire($seconds);
        } catch (\Throwable $e) {
            throw CatalogSyncException::fromPrevious($e);
        }
        if (!$acquired) {
            throw CatalogSyncException::fromPrevious(CatalogWriteBusyException::after($seconds));
        }

        return $lock;
    }

    /**
     * Brings the products PrestaShop has and the till lacks (created since the last
     * full sync), with their combinations, sizes and colours, stock, category and
     * authoritative prices. «Sincronizar ahora» runs it, whatever the full sync did
     * or is doing: it is insert-only, so it never rewrites what the till has.
     *
     * Bounded per call, so the web request stays well within the hosting's time
     * limit: at most MISSING_PRODUCTS_PER_SYNC products,
     * MISSING_PRODUCT_PRICE_REQUESTS_PER_SYNC price requests (one per product and
     * per combination), and no PrestaShop request starts after $deadline (default:
     * MISSING_PRODUCTS_SECONDS_PER_SYNC from now; the controller passes its click
     * deadline). The rest come with the next call. A product whose prices do not
     * fit before the deadline is not imported in this call; one with more
     * combinations than MISSING_PRODUCT_PRICE_REQUESTS_PER_SYNC never fits a click
     * and is left to the nightly full load ("deferred"). The POS timer never calls
     * it (SyncStatusController: only the button's {"manual": true}).
     *
     * @param float|null $deadline absolute time (as now()) after which no read starts
     *
     * @return array{imported: int, remaining: int, deferred: int}
     *
     * @throws CatalogSyncException       when PrestaShop cannot be read or the write fails;
     *                                    nothing is written then
     * @throws CatalogWriteBusyException when another catalog write keeps CatalogWriteLock
     *                                    longer than IMPORT_LOCK_WAIT_SECONDS
     */
    public function importMissingProducts(?float $deadline = null): array
    {
        $deadline ??= $this->now() + self::MISSING_PRODUCTS_SECONDS_PER_SYNC;
        try {
            $remote = $this->withoutGenericFreeItemProducts($this->apiClient->getProductReferences(), [], [])[0];
            $local = array_fill_keys(array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM catalog_product')), true);
            $missing = [];
            foreach ($remote as $product) {
                $id = (int) ($product['id'] ?? 0);
                if ($id > 0 && !isset($local[$id])) {
                    $missing[$id] = $id;
                }
            }
            if ($missing === []) {
                return ['imported' => 0, 'remaining' => 0, 'deferred' => 0];
            }
            sort($missing);

            // Up to the cap, in id order. An id the full read does not return
            // (deactivated meanwhile) is neither counted as remaining nor allowed to
            // hold a place: the next missing ids fill it.
            $products = [];
            $unreturned = 0;
            $offset = 0;
            for ($read = 0; $read < self::PRODUCT_READS_PER_SYNC && \count($products) < self::MISSING_PRODUCTS_PER_SYNC && $offset < \count($missing); ++$read) {
                if ($read > 0 && $this->pastDeadline($deadline)) {
                    break;
                }
                $ids = \array_slice($missing, $offset, self::MISSING_PRODUCTS_PER_SYNC - \count($products));
                $offset += \count($ids);
                $returned = $this->withoutGenericFreeItemProducts($this->apiClient->getProductsByIds($ids), [], [])[0];
                $returned = array_values(array_filter($returned, static fn (array $p): bool => \in_array((int) ($p['id'] ?? 0), $ids, true)));
                $unreturned += \count($ids) - \count($returned);
                array_push($products, ...$returned);
            }

            // Every read starts only before the deadline; once it passes the click
            // stops before writing and reports the products as remaining.
            $nothingYet = ['imported' => 0, 'remaining' => \count($missing) - $unreturned, 'deferred' => 0];
            if ($products === [] || $this->pastDeadline($deadline)) {
                return $nothingYet;
            }
            $combinations = $this->apiClient->getCombinationsByProductIds(array_map(static fn (array $p): int => (int) $p['id'], $products));
            [$products, $combinations] = $this->withoutGenericFreeItemProducts($products, $combinations, []);

            // A product with more combinations than one click can price never fits:
            // the nightly full load brings it (until prices are read in batches).
            $perProduct = [];
            foreach ($combinations as $comb) {
                $perProduct[(int) ($comb['id_product'] ?? 0)] = ($perProduct[(int) ($comb['id_product'] ?? 0)] ?? 0) + 1;
            }
            $fits = static fn (array $p): bool => 1 + ($perProduct[(int) $p['id']] ?? 0) <= self::MISSING_PRODUCT_PRICE_REQUESTS_PER_SYNC;
            $deferred = \count($products);
            $products = array_values(array_filter($products, $fits));
            $deferred -= \count($products);
            $productIds = array_map(static fn (array $p): int => (int) $p['id'], $products);
            $combinations = array_values(array_filter($combinations, static fn (array $c): bool => \in_array((int) ($c['id_product'] ?? 0), $productIds, true)));
            $nothingYet = ['imported' => 0, 'remaining' => $nothingYet['remaining'] - $deferred, 'deferred' => $deferred];
            if ($products === [] || $this->pastDeadline($deadline)) {
                return $nothingYet;
            }

            $stockAvailables = $this->withoutGenericFreeItemProducts([], [], $this->apiClient->getStockAvailablesByProductIds($productIds))[2];

            $valueMap = [];
            if ($combinations !== []) {
                if ($this->pastDeadline($deadline)) {
                    return $nothingYet;
                }
                $options = $this->apiClient->getProductOptions();
                if ($this->pastDeadline($deadline)) {
                    return $nothingYet;
                }
                $valueMap = self::optionValueMap($options, $this->apiClient->getProductOptionValues());
            }

            $categoryIds = array_values(array_unique(array_filter(array_map(static fn (array $p): int => (int) ($p['id_category_default'] ?? 0), $products))));
            $knownCategories = $categoryIds === [] ? [] : array_map('intval', $this->connection->fetchFirstColumn(
                'SELECT id FROM catalog_category WHERE id IN (?)',
                [$categoryIds],
                [ArrayParameterType::INTEGER],
            ));
            $newCategoryIds = array_values(array_diff($categoryIds, $knownCategories));
            sort($newCategoryIds);
            if ($newCategoryIds !== [] && $this->pastDeadline($deadline)) {
                return $nothingYet;
            }
            $categories = $newCategoryIds === [] ? [] : $this->apiClient->getCategoriesByIds($newCategoryIds);

            // The prices last: only the products fully priced before the deadline
            // and within the request cap are kept, the first one included.
            [$products, $combinations, $prices] = $this->priceWithinBudget($products, $combinations, $deadline);
            if ($products === []) {
                return $nothingYet;
            }
            $productIds = array_map(static fn (array $p): int => (int) $p['id'], $products);
            $stockAvailables = array_values(array_filter($stockAvailables, static fn (array $s): bool => \in_array((int) ($s['id_product'] ?? 0), $productIds, true)));
        } catch (CatalogSyncException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw CatalogSyncException::fromPrevious($e);
        }

        $remaining = $nothingYet['remaining'] - \count($products);

        if (!$this->connection->isTransactionActive()) {
            $this->connection->close();
        }

        // The same lock as the full and the stock sync, so the writes never
        // interleave (they deadlocked on an empty catalog). A click waits only a
        // few seconds: while the full sync writes, it imports nothing and says so.
        $lock = new CatalogWriteLock($this->connection);
        try {
            $acquired = $lock->acquire(self::IMPORT_LOCK_WAIT_SECONDS);
        } catch (\Throwable $e) {
            throw CatalogSyncException::fromPrevious($e);
        }
        if (!$acquired) {
            throw CatalogWriteBusyException::after(self::IMPORT_LOCK_WAIT_SECONDS);
        }
        $this->connection->beginTransaction();

        try {
            $this->batchInsert('catalog_category', $categories, self::categoryRowMapper(), true);

            // A product is written only by whoever inserts its row: another click or
            // a sync that wrote it meanwhile keeps its combinations and stock too.
            $productRow = self::productRowMapper($this->psShopUrl, $prices['products']);
            $imported = [];
            foreach ($products as $product) {
                if ($this->executeBatchInsert('catalog_product', [$productRow($product)], true) === 1) {
                    $imported[(int) $product['id']] = true;
                }
            }
            $isImported = static fn (string $key): \Closure => static fn (array $row): bool => isset($imported[(int) ($row[$key] ?? 0)]);

            $combinations = array_values(array_filter($combinations, $isImported('id_product')));
            $this->batchInsert('catalog_combination', $combinations, self::combinationRowMapper($this->psShopUrl, $prices['combinations']), true);
            foreach ($combinations as $comb) {
                $this->executeBatchInsert('catalog_combination_attribute', self::combinationAttributeRows($comb, $valueMap));
            }

            $owed = (new PendingUploadStock($this->connection))->owedByPendingUploads();
            $this->batchInsert('catalog_stock', array_values(array_filter($stockAvailables, $isImported('id_product'))), self::stockRowMapper($owed), true);

            $this->connection->commit();
        } catch (\Throwable $e) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $e instanceof CatalogSyncException ? $e : CatalogSyncException::fromPrevious($e);
        } finally {
            $lock->release();
        }

        return ['imported' => \count($imported), 'remaining' => $remaining, 'deferred' => $deferred];
    }

    /**
     * Prices the products in id order with their combinations (one request each),
     * stopping once MISSING_PRODUCT_PRICE_REQUESTS_PER_SYNC requests would be
     * exceeded or $deadline passes, the first product included. Only the products
     * whose prices were all asked are kept.
     *
     * @param list<array<string, mixed>> $products
     * @param list<array<string, mixed>> $combinations
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: array{products: array<int, array{ttc: float|null, net: float|null}>, combinations: array<int, array{ttc: float|null, net: float|null}>}}
     */
    private function priceWithinBudget(array $products, array $combinations, float $deadline): array
    {
        usort($products, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
        $byProduct = [];
        foreach ($combinations as $comb) {
            $byProduct[(int) ($comb['id_product'] ?? 0)][] = $comb;
        }

        $kept = [];
        $keptCombinations = [];
        $prices = ['products' => [], 'combinations' => []];
        $requests = 0;
        foreach ($products as $product) {
            $productId = (int) $product['id'];
            $productCombinations = $byProduct[$productId] ?? [];
            $cost = 1 + \count($productCombinations);
            if ($requests + $cost > self::MISSING_PRODUCT_PRICE_REQUESTS_PER_SYNC) {
                break;
            }

            // Each request starts only before the deadline: a product whose prices
            // do not all fit is dropped from this click, never written half priced.
            $productPrices = ['products' => [], 'combinations' => []];
            foreach ([0, ...array_map(static fn (array $c): int => (int) ($c['id'] ?? 0), $productCombinations)] as $combinationId) {
                if ($this->pastDeadline($deadline)) {
                    break 2;
                }
                if ($combinationId === 0) {
                    $productPrices['products'] += $this->fetchAuthoritativePrices([$product], [])['products'];
                } elseif ($combinationId > 0) {
                    $combinationPrices = $this->fetchAuthoritativePrice($productId, $combinationId);
                    if ($combinationPrices !== null) {
                        $productPrices['combinations'][$combinationId] = $combinationPrices;
                    }
                }
            }
            $prices['products'] += $productPrices['products'];
            $prices['combinations'] += $productPrices['combinations'];
            $kept[] = $product;
            array_push($keptCombinations, ...$productCombinations);
            $requests += $cost;
        }

        return [$kept, $keptCombinations, $prices];
    }

    /** @phpstan-impure the clock moves between calls */
    private function pastDeadline(float $deadline): bool
    {
        return $this->now() > $deadline;
    }

    /**
     * Seconds, for the time budget of importMissingProducts; tests override it.
     *
     * @phpstan-impure
     */
    protected function now(): float
    {
        return microtime(true);
    }

    /** @return Closure(array<string, mixed>): array<string, mixed> */
    private static function categoryRowMapper(): Closure
    {
        return static fn (array $cat): array => [
            'id' => (int) $cat['id'],
            'name' => PrestaShopApiClient::extractTranslations($cat['name'] ?? '', '1') ?? '',
            'id_parent' => (int) ($cat['id_parent'] ?? 0),
            'active' => (int) ($cat['active'] ?? 1),
        ];
    }

    /**
     * @param array<int, array{ttc: float|null, net: float|null}> $productPrices
     *
     * @return Closure(array<string, mixed>): array<string, mixed>
     */
    private static function productRowMapper(string $psShopUrl, array $productPrices): Closure
    {
        return static function (array $prod) use ($psShopUrl, $productPrices): array {
            $name = PrestaShopApiClient::extractTranslations($prod['name'] ?? '', '1');
            $imageId = (int) ($prod['id_default_image'] ?? 0);
            $imageUrl = null;
            if ($imageId > 0 && $psShopUrl !== '') {
                $imageUrl = self::publicImageUrl($psShopUrl, $imageId);
            }

            return [
                'id' => (int) $prod['id'],
                'name' => \is_string($name) ? $name : '',
                'reference' => isset($prod['reference']) && \is_string($prod['reference']) ? $prod['reference'] : null,
                'ean13' => isset($prod['ean13']) && \is_string($prod['ean13']) ? $prod['ean13'] : null,
                'price' => (float) ($prod['price'] ?? 0),
                'price_ttc' => $productPrices[(int) $prod['id']]['ttc'] ?? null,
                'price_net' => $productPrices[(int) $prod['id']]['net'] ?? null,
                'id_category_default' => isset($prod['id_category_default']) ? (int) $prod['id_category_default'] : null,
                'active' => (int) ($prod['active'] ?? 1),
                'image_url' => $imageUrl,
            ];
        };
    }

    /**
     * @param array<int, array{ttc: float|null, net: float|null}> $combinationPrices
     *
     * @return Closure(array<string, mixed>): array<string, mixed>
     */
    private static function combinationRowMapper(string $psShopUrl, array $combinationPrices): Closure
    {
        return static function (array $comb) use ($combinationPrices, $psShopUrl): array {
            // The first photo PrestaShop associates with this size or colour.
            $images = $comb['associations']['images'] ?? [];
            if (\is_array($images) && isset($images['id'])) {
                $images = [$images];
            }
            $imageId = \is_array($images) && \is_array($images[0] ?? null) ? (int) ($images[0]['id'] ?? 0) : 0;

            return [
                'id' => (int) $comb['id'],
                'image_url' => $imageId > 0 && $psShopUrl !== '' ? self::publicImageUrl($psShopUrl, $imageId) : null,
                'id_product' => (int) ($comb['id_product'] ?? 0),
                'reference' => isset($comb['reference']) && \is_string($comb['reference']) ? $comb['reference'] : null,
                'ean13' => isset($comb['ean13']) && \is_string($comb['ean13']) ? $comb['ean13'] : null,
                'price_impact' => (float) ($comb['price'] ?? 0),
                'price_ttc' => $combinationPrices[(int) $comb['id']]['ttc'] ?? null,
                'price_net' => $combinationPrices[(int) $comb['id']]['net'] ?? null,
            ];
        };
    }

    /**
     * Option value id → its group name, value name and colour.
     *
     * @param array<int, array<string, mixed>> $options
     * @param array<int, array<string, mixed>> $optionValues
     *
     * @return array<int, array{group_name: string, attribute_name: string, color: string|null}>
     */
    private static function optionValueMap(array $options, array $optionValues): array
    {
        $optionMap = [];
        foreach ($options as $opt) {
            $name = PrestaShopApiClient::extractTranslations($opt['name'] ?? $opt['public_name'] ?? '');
            $optionMap[(int) $opt['id']] = \is_string($name) ? $name : 'Attribute';
        }

        $valueMap = [];
        foreach ($optionValues as $val) {
            $groupId = (int) ($val['id_attribute_group'] ?? 0);
            $attrName = PrestaShopApiClient::extractTranslations($val['name'] ?? '');
            $color = isset($val['color']) && \is_string($val['color']) ? trim($val['color']) : '';
            $valueMap[(int) $val['id']] = [
                'group_name' => $optionMap[$groupId] ?? 'Attribute',
                'attribute_name' => \is_string($attrName) ? $attrName : '',
                // Only colour values carry one; anything but a hex colour is dropped.
                'color' => preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $color) === 1 ? $color : null,
            ];
        }

        return $valueMap;
    }

    /**
     * The catalog_combination_attribute rows of one combination.
     *
     * @param array<string, mixed>                                                            $comb
     * @param array<int, array{group_name: string, attribute_name: string, color: string|null}> $valueMap
     *
     * @return list<array<string, mixed>>
     */
    private static function combinationAttributeRows(array $comb, array $valueMap): array
    {
        $povAssoc = $comb['associations']['product_option_values'] ?? [];
        if (!\is_array($povAssoc) || $povAssoc === []) {
            return [];
        }

        // PS may return a single item (not wrapped in array of arrays)
        if (isset($povAssoc['id'])) {
            $povAssoc = [$povAssoc];
        }

        $rows = [];
        foreach ($povAssoc as $pov) {
            $valueId = (int) ($pov['id'] ?? 0);
            if ($valueId === 0 || !isset($valueMap[$valueId])) {
                continue;
            }
            $rows[] = [
                'combination_id' => (int) $comb['id'],
                'group_name' => $valueMap[$valueId]['group_name'],
                'attribute_name' => $valueMap[$valueId]['attribute_name'],
                'color' => $valueMap[$valueId]['color'],
            ];
        }

        return $rows;
    }

    /**
     * Resolves both authoritative prices PrestaShop would charge for every product
     * and combination: the tax-included price the shop books and the tax-excluded
     * price with reductions applied, whose difference is the VAT actually charged.
     *
     * It runs before the write transaction and never fails the sync: a product
     * without resolved prices keeps NULL, so the checkout falls back to the base
     * price instead of blocking a sale.
     *
     * @param array<int, array<string, mixed>> $products
     * @param array<int, array<string, mixed>> $combinations
     *
     * @return array{products: array<int, array{ttc: float|null, net: float|null}>, combinations: array<int, array{ttc: float|null, net: float|null}>}
     */
    private function fetchAuthoritativePrices(array $products, array $combinations): array
    {
        $productPrices = [];
        foreach ($products as $product) {
            $productId = (int) ($product['id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }

            $prices = $this->fetchAuthoritativePrice($productId);
            if ($prices !== null) {
                $productPrices[$productId] = $prices;
            }
        }

        $combinationPrices = [];
        foreach ($combinations as $combination) {
            $combinationId = (int) ($combination['id'] ?? 0);
            $productId = (int) ($combination['id_product'] ?? 0);
            if ($combinationId <= 0 || $productId <= 0) {
                continue;
            }

            $prices = $this->fetchAuthoritativePrice($productId, $combinationId);
            if ($prices !== null) {
                $combinationPrices[$combinationId] = $prices;
            }
        }

        return ['products' => $productPrices, 'combinations' => $combinationPrices];
    }

    /**
     * @return array{ttc: float|null, net: float|null}|null
     */
    private function fetchAuthoritativePrice(int $productId, int $combinationId = 0): ?array
    {
        try {
            return $this->apiClient->getAuthoritativePrices($productId, $combinationId);
        } catch (\Throwable) {
            // Best effort: the base price keeps the sale possible and the checkout
            // records which basis it used.
            return null;
        }
    }

    /**
     * @param int $lockWaitSeconds how long to wait for CatalogWriteLock (a manual
     *                             click passes less than the cron's default)
     *
     * @return array{stock: int}
     */
    public function syncStock(int $lockWaitSeconds = self::STOCK_LOCK_WAIT_SECONDS): array
    {
        // Read before the write lock and transaction, like the full sync: the lock is
        // held only while writing.
        try {
            $stockAvailables = $this->withoutGenericFreeItemProducts([], [], $this->apiClient->getStockAvailables())[2];
        } catch (\Throwable $e) {
            throw CatalogSyncException::fromPrevious($e);
        }

        $lock = $this->acquireWriteLock($lockWaitSeconds);
        $this->connection->beginTransaction();

        try {
            $this->truncateTable('catalog_stock');

            // Read after catalog_stock is locked by the DELETE above, in the same
            // transaction, so a checkout either committed before (its sale is counted
            // here) or waits and decrements the new rows afterwards.
            $owed = (new PendingUploadStock($this->connection))->owedByPendingUploads();
            $stockCount = $this->batchInsert(
                'catalog_stock',
                $stockAvailables,
                self::stockRowMapper($owed)
            );

            $this->connection->commit();

            $this->syncLogRepo->upsert('stock', 'inbound', new \DateTimeImmutable(), $stockCount);

            return ['stock' => $stockCount];
        } catch (CatalogSyncException $e) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw CatalogSyncException::fromPrevious($e);
        } finally {
            $lock->release();
        }
    }

    /**
     * The stock read of the POS timer: at most one at a time across every till. While
     * another timer read runs it returns null at once, without asking PrestaShop. On
     * 2026-12-04 overlapping reads of every open POS, each taking minutes, filled all
     * the PHP workers of the hosting and hung the TPV.
     *
     * @return array{stock: int}|null null when another timer read is running
     */
    public function syncStockUnlessRunning(): ?array
    {
        $name = "CONCAT('tpv_stock_read_', MD5(DATABASE()))";
        if ((int) $this->connection->fetchOne("SELECT GET_LOCK($name, ?)", [0]) !== 1) {
            return null;
        }
        try {
            return $this->syncStock();
        } finally {
            try {
                $this->connection->fetchOne("SELECT RELEASE_LOCK($name)");
            } catch (\Throwable) {
                // A lost session already freed it.
            }
        }
    }

    /**
     * Whether the stock was read from PrestaShop less than $seconds ago (by the cron's
     * minute job or anyone else). A date in the future (a clock that was ahead) or a
     * log that cannot be read counts as not fresh, so the stock is read again.
     */
    public function stockSyncedWithin(int $seconds): bool
    {
        try {
            $last = $this->syncLogRepo->getLastSyncsByDirection('inbound')['stock'] ?? null;
        } catch (\Throwable) {
            return false;
        }
        if ($last === null) {
            return false;
        }
        $age = time() - $last->syncedAt->getTimestamp();

        return $age >= 0 && $age < $seconds;
    }

    /**
     * Drops the hidden generic products of free items (docs/prd/articulo-libre.md,
     * A5.2) with their combinations and stock, so they never reach catalog_product
     * nor the search: the ids the setup stored, and any product whose reference
     * starts with TPV-LIBRE- (created before this till stored the ids).
     *
     * @param array<int, array<string, mixed>> $products
     * @param array<int, array<string, mixed>> $combinations
     * @param array<int, array<string, mixed>> $stock
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>}
     */
    private function withoutGenericFreeItemProducts(array $products, array $combinations, array $stock): array
    {
        $excluded = array_fill_keys((new FreeItemSettingsStore($this->connection))->genericProductIds(), true);
        foreach ($products as $product) {
            if (\is_string($product['reference'] ?? null) && str_starts_with($product['reference'], self::FREE_ITEM_REFERENCE_PREFIX)) {
                $excluded[(int) $product['id']] = true;
            }
        }
        if ($excluded === []) {
            return [array_values($products), array_values($combinations), array_values($stock)];
        }
        $keep = static fn (string $key): \Closure => static fn (array $row): bool => !isset($excluded[(int) ($row[$key] ?? 0)]);

        return [
            array_values(array_filter($products, $keep('id'))),
            array_values(array_filter($combinations, $keep('id_product'))),
            array_values(array_filter($stock, $keep('id_product'))),
        ];
    }

    /**
     * Maps a PrestaShop stock_available to a catalog_stock row. The local quantity is
     * PrestaShop's minus what the operations still in the outbox will take off it (a
     * pending sale) plus what they will put back (a pending restock): the local copy
     * already counts them, and they reach PrestaShop only when uploaded (T8).
     *
     * @param array<string, int> $owed PendingUploadStock::owedByPendingUploads()
     *
     * @return Closure(array<string, mixed>): array<string, mixed>
     */
    private static function stockRowMapper(array $owed): Closure
    {
        return static function (array $stock) use ($owed): array {
            $productId = (int) ($stock['id_product'] ?? 0);
            $attributeId = (int) ($stock['id_product_attribute'] ?? 0);

            return [
                'id_product' => $productId,
                'id_product_attribute' => $attributeId,
                'quantity' => (int) ($stock['quantity'] ?? 0) - ($owed[PendingUploadStock::key($productId, $attributeId)] ?? 0),
                'ps_stock_id' => (int) ($stock['id'] ?? 0) ?: null,
            ];
        };
    }

    private function truncateTable(string $table): void
    {
        $this->connection->executeStatement("DELETE FROM `{$table}`");
    }

    /**
     * The shop's public thumbnail (img/p/1/2/3/123-home_default.jpg). The webservice
     * URL needs ?ws_key=, and the catalog reaches every till browser.
     */
    private static function publicImageUrl(string $shopUrl, int $imageId): string
    {
        return rtrim($shopUrl, '/') . '/img/p/' . implode('/', str_split((string) $imageId)) . '/' . $imageId . '-home_default.jpg';
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param Closure(array<string, mixed>): array<string, mixed> $rowToParams
     */
    private function batchInsert(string $table, array $rows, Closure $rowToParams, bool $ignoreExisting = false): int
    {
        if ($rows === []) {
            return 0;
        }

        $count = 0;
        $batchSize = 100;
        $batch = [];

        foreach ($rows as $row) {
            $batch[] = $rowToParams($row);

            if (\count($batch) >= $batchSize) {
                $count += $this->executeBatchInsert($table, $batch, $ignoreExisting);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $count += $this->executeBatchInsert($table, $batch, $ignoreExisting);
        }

        return $count;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param bool $ignoreExisting INSERT IGNORE: a row whose key is already there is skipped
     */
    private function executeBatchInsert(string $table, array $rows, bool $ignoreExisting = false): int
    {
        if ($rows === []) {
            return 0;
        }

        $columns = array_keys($rows[0]);
        $columnList = implode(', ', array_map(static fn (string $col): string => "`{$col}`", $columns));
        $placeholders = '(' . implode(', ', array_fill(0, \count($columns), '?')) . ')';

        $allValues = [];
        $allParams = [];

        foreach ($rows as $row) {
            $allValues[] = $placeholders;
            foreach ($columns as $col) {
                $allParams[] = $row[$col];
            }
        }

        $sql = sprintf(
            'INSERT%s INTO `%s` (%s) VALUES %s',
            $ignoreExisting ? ' IGNORE' : '',
            $table,
            $columnList,
            implode(', ', $allValues)
        );

        return $this->connection->executeStatement($sql, $allParams);
    }
}
