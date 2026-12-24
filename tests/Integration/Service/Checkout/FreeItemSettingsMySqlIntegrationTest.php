<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Integration\Service\Checkout;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use VenPosTPV\Service\Checkout\Exception\CheckoutException;
use VenPosTPV\Service\Checkout\FreeItemLine;
use VenPosTPV\Service\Checkout\FreeItemSettingsStore;
use VenPosTPV\Service\Checkout\FreeItemSetupService;
use VenPosTPV\Service\Checkout\PsOrderClient;
use VenPosTPV\Service\Provisioning\FreeItemProductsStep;
use VenPosTPV\Service\Provisioning\ProvisioningRunner;
use VenPosTPV\Service\Provisioning\ProvisioningStateStore;
use VenPosTPV\Service\Provisioning\StepStatus;
use VenPosTPV\Service\Sync\Outbox;
use VenPosTPV\Tests\Support\TestDatabase;

/**
 * Ajustes → Tienda → «Artículo libre» (docs/prd/articulo-libre.md, A7 and A8): what
 * the shop may change, and what happens to the generic PrestaShop products when a VAT
 * rate is added or removed.
 */
final class FreeItemSettingsMySqlIntegrationTest extends TestCase
{
    private const ORDER_ID = 9481001;
    private const VALID = ['enabled' => true, 'role' => 'all', 'max_price' => 1000, 'vat_rates' => [21, 10]];

    private ?Connection $connection = null;
    private FreeItemSettingsStore $store;

    protected function setUp(): void
    {
        $this->connection = TestDatabase::connection();
        if ($this->connection === null) {
            $this->markTestSkipped('MySQL test database unavailable');
        }
        $this->store = new FreeItemSettingsStore($this->connection);
        $this->clean();
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            $this->clean();
            $this->connection->close();
        }
        $this->connection = null;
    }

    private function clean(): void
    {
        $this->connection->executeStatement("DELETE FROM app_setting WHERE name LIKE 'free\\_item.%' OR name = 'provisioning.free-item-products'");
        $this->connection->executeStatement('DELETE FROM outbox WHERE order_id = ?', [self::ORDER_ID]);
        $this->connection->executeStatement('DELETE FROM sale_line WHERE order_id = ?', [self::ORDER_ID]);
    }

    /** @return array{id_product: int, slots: array<int, int>} */
    private static function entry(int $product): array
    {
        return ['id_product' => $product, 'slots' => array_combine(range(1, 20), range($product * 100 + 1, $product * 100 + 20))];
    }

    /**
     * The module: creates the products of the rates asked for and answers every one it has.
     *
     * @param array<string, int>      $products the products the shop has, by rate
     * @param list<list<int|float>>   $asked    the rates of each request
     * @param list<string>            $refused  rates without a tax rules group
     */
    private function setupService(array &$products, array &$asked, array $refused = []): FreeItemSetupService
    {
        $client = $this->createMock(PsOrderClient::class);
        $client->method('setupFreeItemProducts')->willReturnCallback(static function (array $rates) use (&$products, &$asked, $refused): array {
            $asked[] = $rates;
            foreach ($rates as $rate) {
                $key = FreeItemSettingsStore::rateKey((float) $rate);
                if (\in_array($key, $refused, true)) {
                    throw CheckoutException::psRejected(422, 'No active tax rules group with ' . $key);
                }
                $products[$key] ??= 100 + (int) $rate;
            }

            return ['products' => array_map(self::entry(...), $products)];
        });

        return new FreeItemSetupService($client, $this->store);
    }

    private function saleWaitingAt(float $rate): void
    {
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $this->connection->insert('sale_line', ['order_id' => self::ORDER_ID, 'line_index' => 0, 'sold_at' => '2026-12-01 10:00:00', 'terminal_id' => 1,
            'session_id' => 1, 'user_id' => 1, 'product_id' => null, 'name' => 'Arreglo', 'quantity' => 1, 'unit_price' => 5, 'gross_amount' => 5,
            'paid_amount' => 5, 'vat_rate' => $rate]);
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        $this->connection->insert('outbox', ['type' => Outbox::TYPE_SALE, 'order_id' => self::ORDER_ID, 'sequence' => 1, 'request_id' => 'free-settings-' . self::ORDER_ID, 'payload' => '{}']);
    }

    public function testNothingChangesUntilTheShopChoosesAndTheChoiceIsKept(): void
    {
        $this->assertSame(['enabled' => true, 'role' => 'all', 'max_price' => 1000.0, 'vat_rates' => [21.0, 10.0]], $this->store->load()->toArray());

        $this->store->save(['enabled' => false, 'role' => 'admin', 'max_price' => 49.95, 'vat_rates' => [4, 21]]);

        $this->assertSame(['enabled' => false, 'role' => 'admin', 'max_price' => 49.95, 'vat_rates' => [21.0, 4.0]], $this->store->load()->toArray());
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function invalidChoices(): iterable
    {
        $price = 'El precio máximo debe estar entre 0,01 € y 99999,99 €, con 2 decimales como mucho';
        yield 'not an object' => ['x', 'Indica si el artículo libre está activado'];
        yield 'enabled is not a boolean' => [['enabled' => '1'] + self::VALID, 'Indica si el artículo libre está activado'];
        yield 'unknown role' => [['role' => 'manager'] + self::VALID, 'Elige quién puede usar el artículo libre: todos o solo administradores'];
        yield 'zero price' => [['max_price' => 0] + self::VALID, $price];
        yield 'price above the limit' => [['max_price' => 100000] + self::VALID, $price];
        yield 'three decimals' => [['max_price' => 10.005] + self::VALID, $price];
        yield 'price is not a number' => [['max_price' => 'mucho'] + self::VALID, $price];
        yield 'no rate' => [['vat_rates' => []] + self::VALID, 'Deja al menos un tipo de IVA'];
        yield 'exempt' => [['vat_rates' => [21, 0]] + self::VALID, 'Tipo de IVA no disponible para el artículo libre: 0 %. Puedes elegir 21, 10 y 4 %'];
        yield 'not a Spanish rate' => [['vat_rates' => [7]] + self::VALID, 'Tipo de IVA no disponible para el artículo libre: 7 %. Puedes elegir 21, 10 y 4 %'];
    }

    #[DataProvider('invalidChoices')]
    public function testAnInvalidChoiceIsRefusedAndNothingChanges(mixed $choice, string $message): void
    {
        $this->store->save(['enabled' => true, 'role' => 'admin', 'max_price' => 50, 'vat_rates' => [10]]);
        $before = $this->store->load()->toArray();

        try {
            $this->store->save($choice);
            $this->fail('Must be refused');
        } catch (\DomainException $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertSame($before, $this->store->load()->toArray());
    }

    public function testARemovedRateKeepsItsProductButANewFreeItemAtItIsRefused(): void
    {
        $products = $asked = [];
        $setup = $this->setupService($products, $asked);
        $setup->run();

        $this->store->save(['vat_rates' => [21, 4]] + self::VALID);
        $this->assertFalse($setup->isComplete(), 'the added rate has no product yet');
        $this->assertSame([4.0], $setup->pendingRates());
        $setup->run();

        $this->assertTrue($setup->isComplete());
        $this->assertSame([[21, 10], [21, 4]], $asked);
        $stored = $this->store->loadPsProducts();
        $this->assertSame(110, $stored['10.00']['id_product'], 'a pending sale at 10 % is still uploaded');
        $this->assertSame(11020, $stored['10.00']['slots'][20]);
        $this->assertSame(104, $stored['4.00']['id_product']);
        $this->assertContains(110, $this->store->genericProductIds(), 'never imported as a catalog product');

        try {
            FreeItemLine::normalize(['free_item' => true, 'concept' => 'Arreglo', 'price' => 5, 'vat_rate' => 10], $this->store->load(), 'admin');
            $this->fail('Must be refused');
        } catch (CheckoutException $e) {
            $this->assertSame('El tipo de IVA 10 % no está configurado', $e->getMessage());
        }
    }

    public function testTheSetupKeepsTheRemovedRateEvenWhenTheModuleAnswersOnlyTheRatesAsked(): void
    {
        $this->store->savePsProducts(['21.00' => self::entry(22), '10.00' => self::entry(23)]);
        $this->store->savePsProducts(['21.00' => self::entry(31)]);

        $this->assertSame(['21.00' => 31, '10.00' => 23], array_map(static fn (array $e): int => $e['id_product'], $this->store->loadPsProducts()));
    }

    /** Sold at 4 %, then 4 % removed before the setup made its product (or after PrestaShop lost it). */
    public function testASaleWaitingAtARemovedRateStillGetsItsProduct(): void
    {
        $products = $asked = [];
        $setup = $this->setupService($products, $asked);
        $setup->run();
        $this->saleWaitingAt(4.0);

        $this->assertFalse($setup->isComplete());
        $setup->run();

        $this->assertTrue($setup->isComplete());
        $this->assertSame(104, $this->store->loadPsProducts()['4.00']['id_product']);

        $this->connection->executeStatement("UPDATE outbox SET status = 'done' WHERE order_id = ?", [self::ORDER_ID]);
        $this->store->forgetPsProducts();
        $products = ['21.00' => 121, '10.00' => 110];
        $asked = [];
        $setup->run();
        $this->assertSame([[21, 10]], $asked, 'once uploaded the removed rate is not needed');
        $this->assertTrue($setup->isComplete());
    }

    public function testAWaitingRateThatPrestaShopRefusesDoesNotHoldTheConfiguredOnes(): void
    {
        $products = $asked = [];
        $setup = $this->setupService($products, $asked, ['4.00']);
        $this->saleWaitingAt(4.0);

        try {
            $setup->run();
            $this->fail('The refusal must be reported');
        } catch (CheckoutException $e) {
            $this->assertStringContainsString('No active tax rules group with 4.00', $e->getMessage());
        }
        $this->assertSame(['21.00', '10.00'], array_keys($this->store->loadPsProducts()));
        $this->assertSame([], $setup->pendingRates());
    }

    private function runner(FreeItemSetupService $setup): ProvisioningRunner
    {
        return new ProvisioningRunner([new FreeItemProductsStep($setup, $this->store)], new ProvisioningStateStore($this->connection));
    }

    /** An install or upgrade that never opened Ajustes: one request, as before, and done. */
    public function testAnInstallWithTheDefaultRatesEndsDoneWithOneRequest(): void
    {
        $products = $asked = [];
        $runner = $this->runner($this->setupService($products, $asked));

        $this->assertSame(StepStatus::DONE, $runner->run()->steps[0]->status);
        $this->assertSame([[21, 10]], $asked);
        $this->assertSame(['21.00', '10.00'], array_keys($this->store->loadPsProducts()));

        $this->assertSame(StepStatus::DONE, $runner->run()->steps[0]->status);
        $this->assertCount(1, $asked, 'an upgrade with everything in place asks for nothing');
    }

    public function testARateThatPrestaShopCannotSetUpDoesNotHoldTheOthersAndTheReasonNamesIt(): void
    {
        $this->store->save(['vat_rates' => [21, 10, 4]] + self::VALID);
        $products = $asked = [];
        $setup = $this->setupService($products, $asked, ['4.00']);

        $status = $this->runner($setup)->run()->steps[0];

        $this->assertSame([[21, 10, 4], [21], [10], [4]], $asked);
        $this->assertSame(['21.00', '10.00'], array_keys($this->store->loadPsProducts()));
        $this->assertSame([4.0], $setup->pendingRates());
        $this->assertSame(StepStatus::FAILED, $status->status);
        $this->assertStringContainsString('IVA 4 %: ', (string) $status->reason);
        $this->assertStringContainsString('No active tax rules group with 4.00', (string) $status->reason);
        $this->assertStringNotContainsString('IVA 21 %', (string) $status->reason);

        // PrestaShop loses the products of the others: they come back all the same.
        $this->store->forgetPsProducts();
        $products = ['4.00' => 99];
        $this->runner($setup)->run();
        $this->assertSame(['21.00', '10.00'], array_keys($this->store->loadPsProducts()), 'a product the module could not check is not stored');
    }

    public function testAShopThatDoesNotAnswerIsAskedOnlyOnce(): void
    {
        $client = $this->createMock(PsOrderClient::class);
        $client->expects($this->once())->method('setupFreeItemProducts')
            ->willThrowException(CheckoutException::psUnavailable('Timeout', new TransportException('Timeout')));

        $status = $this->runner(new FreeItemSetupService($client, $this->store))->run()->steps[0];

        $this->assertSame(StepStatus::FAILED, $status->status);
    }

    public function testSwitchedOffItStillPreparesTheProductsOfTheSalesAlreadyMade(): void
    {
        $this->store->save(['enabled' => false] + self::VALID);
        $products = $asked = [];
        $runner = $this->runner($this->setupService($products, $asked));
        $this->assertSame(StepStatus::DONE, $runner->run()->steps[0]->status);
        $this->assertSame([], $asked, 'nothing sold, nothing to prepare');

        $this->saleWaitingAt(10.0);

        $this->assertSame(StepStatus::DONE, $runner->run()->steps[0]->status);
        $this->assertSame([[10]], $asked, 'only what the sale needs');
        $this->assertSame(110, $this->store->loadPsProducts()['10.00']['id_product']);
    }
}
