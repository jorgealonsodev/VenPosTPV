<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Integration\Service\Checkout;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use VenPosTPV\Service\Cart\CartService;
use VenPosTPV\Service\Cash\CashSessionService;
use VenPosTPV\Service\Cash\TerminalService;
use VenPosTPV\Service\Checkout\CheckoutService;
use VenPosTPV\Service\Checkout\Exception\CheckoutException;
use VenPosTPV\Service\Checkout\FreeItemSettingsStore;
use VenPosTPV\Service\Checkout\PsOrderClient;
use VenPosTPV\Service\Print\PrinterService;
use VenPosTPV\Service\Sale\TicketNumberer;
use VenPosTPV\Service\Sync\Outbox;
use VenPosTPV\Service\Sync\OutboxSyncTrigger;
use VenPosTPV\Tests\Support\TestDatabase;

/**
 * docs/prd/articulo-libre.md, A9: coupons on tickets with free items, against the
 * answers of TPV Connect 0.10.0 and of the versions before it.
 */
final class FreeItemCouponMySqlIntegrationTest extends TestCase
{
    private const TERMINAL_ID = 9481;
    private const SESSION_ID = 9481;
    private const PRODUCT = 948101;
    private const PS_ORDER = 948177;
    private const SECRET = 'free-item-coupon-secret-of-32-bytes';
    private const OLD_MODULE = '{"error":"Validation failed","details":{"coupon":"A coupon cannot be used with a free item"}}';

    private ?Connection $connection = null;

    /** @var list<array{endpoint: string, body: array<string, mixed>}> */
    private array $requests = [];

    /** The paid amounts the fake shop quotes per line. @var list<float> */
    private array $paid = [];

    /** @var list<string> answers given before the shop works normally */
    private array $refusals = [];
    private bool $quotesLines = true;
    private int $genericProduct = 30;

    protected function setUp(): void
    {
        $this->connection = TestDatabase::connection();
        if ($this->connection === null) {
            $this->markTestSkipped('MySQL test database unavailable');
        }
        $this->clean();
        $c = $this->connection;
        $c->insert('terminal', ['id' => self::TERMINAL_ID, 'ps_shop_id' => 1, 'name' => 'Free coupon', 'ticket_letter' => 'L']);
        $c->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $c->insert('session', ['id' => self::SESSION_ID, 'terminal_id' => self::TERMINAL_ID, 'user_id' => 1, 'opened_at' => '2026-12-24 09:00:00', 'opening_cash' => 100]);
        $c->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        $c->insert('catalog_product', ['id' => self::PRODUCT, 'name' => 'Camiseta', 'price' => 10.0, 'price_ttc' => 12.10, 'price_net' => 10.0]);
        $_SESSION = ['shop_id' => 1, 'cash_session_id' => self::SESSION_ID, 'user_id' => 1, 'terminal_id' => self::TERMINAL_ID, 'role' => 'cashier'];
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            $this->clean();
            $this->connection->close();
        }
        $this->connection = null;
        $_SESSION = [];
    }

    private function clean(): void
    {
        $c = $this->connection;
        $c->executeStatement('DELETE FROM fiscal_record WHERE terminal_id = ?', [self::TERMINAL_ID]);
        $c->executeStatement('DELETE FROM movement WHERE session_id = ?', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM order_meta WHERE session_id = ?', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM session WHERE id = ?', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM terminal WHERE id = ?', [self::TERMINAL_ID]);
        $c->executeStatement('DELETE FROM catalog_product WHERE id = ?', [self::PRODUCT]);
        $c->executeStatement("DELETE FROM app_setting WHERE name LIKE 'free\\_item.%'");
    }

    /** @return array<string, mixed> */
    private function genericProducts(): array
    {
        $slots = static fn (int $first): array => array_combine(range(1, 20), range($first, $first + 19));

        return ['21.00' => ['id_product' => $this->genericProduct, 'slots' => $slots($this->genericProduct * 10)], '10.00' => ['id_product' => $this->genericProduct + 1, 'slots' => $slots($this->genericProduct * 10 + 50)]];
    }

    private function setUpGenericProducts(): void
    {
        (new FreeItemSettingsStore($this->connection))->savePsProducts($this->genericProducts());
    }

    private function shop(string $method, string $url, array $options): MockResponse
    {
        $body = json_decode((string) $options['body'], true);
        $endpoint = basename($url);
        $this->requests[] = ['endpoint' => $endpoint, 'body' => $body];
        if ($endpoint === 'freeitem') {
            return new MockResponse((string) json_encode(['products' => $this->genericProducts()]));
        }
        if ($this->refusals !== []) {
            return new MockResponse(array_shift($this->refusals), ['http_code' => 422]);
        }
        if (($body['operation'] ?? '') !== 'coupon_preview') {
            return new MockResponse((string) json_encode(['order_id' => self::PS_ORDER, 'reference' => 'XFREECPN', 'total_paid' => $body['coupon']['expected_total_paid']]), ['http_code' => 201]);
        }

        $products = $lines = [];
        $gross = 0.0;
        foreach ($body['products'] as $index => $product) {
            $key = ['id_product' => $product['id_product'], 'id_product_attribute' => $product['id_product_attribute'], 'quantity' => $product['quantity']];
            $products[] = $key;
            $lines[] = $key + ['paid' => $this->paid[$index]];
            $gross += $product['price'] * $product['quantity'];
        }
        $total = round(array_sum($this->paid), 2);
        $amounts = ['before_discount_total' => round($gross, 2), 'discount_amount' => round($gross - $total, 2), 'total_paid' => $total];
        $encoded = rtrim(strtr(base64_encode((string) json_encode([
            'cart_id' => 17, 'customer_id' => 5, 'shop_id' => 1, 'currency_id' => 1, 'coupon_id' => 40, 'coupon_code' => 'VERANO',
            'coupon_expires_at' => '2027-06-30 23:59:59', 'products' => $products, 'expires_at' => time() + 300,
        ] + $amounts + ($this->quotesLines ? ['lines' => $lines] : []))), '+/', '-_'), '=');

        return new MockResponse((string) json_encode(['operation' => 'coupon_preview', 'cart_id' => 17, 'coupon' => ['code' => 'VERANO', 'expires_at' => '2027-06-30 23:59:59'], 'quote' => $encoded . '.' . hash_hmac('sha256', $encoded, self::SECRET)] + $amounts));
    }

    private function service(): CheckoutService
    {
        $c = $this->connection;
        $client = new PsOrderClient('https://shop.test', self::SECRET, new MockHttpClient($this->shop(...)));
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $m): Envelope => new Envelope($m));
        $cash = new CashSessionService($c, $this->createMock(TerminalService::class), new RequestStack());

        return new CheckoutService($this->createMock(CartService::class), $client, $c, $cash, $bus, $this->createMock(PrinterService::class), true, null, new TicketNumberer($c), new Outbox($c), new OutboxSyncTrigger());
    }

    /** @return array<string, mixed> */
    private static function free(float $price, int $rate = 21, string $concept = 'Arreglo', int $qty = 1): array
    {
        return ['free_item' => true, 'concept' => $concept, 'name' => $concept, 'product_id' => 0, 'price' => $price, 'vat_rate' => $rate, 'qty' => $qty, 'discount' => 0];
    }

    /** @return array<string, mixed> */
    private static function shirt(): array
    {
        return ['product_id' => self::PRODUCT, 'id_product_attribute' => 0, 'qty' => 1, 'price' => 12.10, 'name' => 'Camiseta', 'discount' => 0];
    }

    /** @param array<string, mixed> $cart @return array<string, mixed> */
    private function sell(array $cart): array
    {
        $service = $this->service();
        $preview = $service->previewCoupon(1, $cart, 'VERANO');

        return $service->createOrder(1, $cart + ['coupon' => ['code' => 'VERANO', 'preview_cart_id' => $preview['cart_id'], 'quote' => $preview['quote']]], 'card', 0.0);
    }

    private function refusal(callable $run): string
    {
        try {
            $run();
        } catch (CheckoutException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM order_meta WHERE session_id = ?', [self::SESSION_ID]));

            return $e->getMessage();
        }
        $this->fail('expected a 422');
    }

    public function testTheShopGetsTheFreeLineOnItsGenericProductInPreviewAndOrder(): void
    {
        $this->setUpGenericProducts();
        $this->paid = [18.0, 9.0];
        $this->sell(['lines' => [self::free(10.0, 21, 'Arreglo', 2), self::free(10.0, 10, 'Cuota')], 'total' => 30.0]);

        $expected = [
            ['id_product' => 30, 'id_product_attribute' => 300, 'quantity' => 2, 'price' => 10, 'free_item' => true, 'concept' => 'Arreglo', 'vat_rate' => 21, 'slot' => 1],
            ['id_product' => 31, 'id_product_attribute' => 350, 'quantity' => 1, 'price' => 10, 'free_item' => true, 'concept' => 'Cuota', 'vat_rate' => 10, 'slot' => 1],
        ];
        $this->assertSame(['orders', 'orders'], array_column($this->requests, 'endpoint'));
        $this->assertEquals($expected, $this->requests[0]['body']['products']);
        $this->assertEquals($expected, $this->requests[1]['body']['products']);
    }

    public function testEachLineIsBookedWithWhatTheShopSaysItPaidAndItsVat(): void
    {
        $this->setUpGenericProducts();
        // A 50 % coupon only for the T-shirt: the free items pay their whole price.
        $this->paid = [20.0, 6.05, 10.0];
        $sale = $this->sell(['lines' => [self::free(20.0), self::shirt(), self::free(10.0, 10, 'Cuota')], 'total' => 42.10]);

        $this->assertSame(36.05, $sale['total']);
        $breakdown = json_decode((string) $this->connection->fetchOne('SELECT payment_breakdown FROM order_meta WHERE id = ?', [$sale['order_id']]), true);
        $this->assertEquals([20.0, 6.05, 10.0], array_column($breakdown['lines'], 'paid_total'));
        $this->assertEquals(5.43, $breakdown['tax'], '26.05 € at 21 % (4.52) and 10 € at 10 % (0.91)');
        $this->assertEquals(['36.05', '5.43'], array_values($this->connection->fetchAssociative("SELECT total, tax_total FROM fiscal_record WHERE number = ?", [$sale['reference']])));
        $rows = $this->connection->fetchAllAssociative('SELECT paid_amount, vat_rate, vat_amount FROM sale_line WHERE order_id = ? ORDER BY id', [$sale['order_id']]);
        $this->assertEquals([['20.00', '21.00', '3.47'], ['6.05', '21.00', '1.05'], ['10.00', '10.00', '0.91']], array_map('array_values', $rows));
    }

    public function testAModuleBefore0100KeepsRefusingAndNothingIsStored(): void
    {
        $this->setUpGenericProducts();
        $this->refusals = [self::OLD_MODULE];
        $message = $this->refusal(fn () => $this->service()->previewCoupon(1, ['lines' => [self::free(10.0), self::shirt()], 'total' => 22.10], 'VERANO'));

        $this->assertSame('No se puede usar un cupón con un artículo libre', $message);
        $this->assertCount(1, $this->requests);
    }

    public function testAQuoteThatDoesNotSayWhatEachLinePaysIsRefusedAtThePreview(): void
    {
        $this->setUpGenericProducts();
        $this->quotesLines = false;
        $this->paid = [9.0];
        $message = $this->refusal(fn () => $this->service()->previewCoupon(1, ['lines' => [self::free(10.0)], 'total' => 10.0], 'VERANO'));

        $this->assertSame('No se puede usar un cupón con un artículo libre', $message);
    }

    public function testAModuleGoneBackTo090BetweenPreviewAndChargeBooksNothing(): void
    {
        $this->setUpGenericProducts();
        $this->paid = [9.0];
        $cart = ['lines' => [self::free(10.0)], 'total' => 10.0];
        $service = $this->service();
        $preview = $service->previewCoupon(1, $cart, 'VERANO');
        $this->refusals = [self::OLD_MODULE];

        $this->refusal(fn () => $service->createOrder(1, $cart + ['coupon' => ['code' => 'VERANO', 'preview_cart_id' => 17, 'quote' => $preview['quote']]], 'cash', 10.0));
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM movement WHERE session_id = ?', [self::SESSION_ID]));
    }

    public function testThePreviewSetsUpTheGenericProductsWhenTheyAreMissing(): void
    {
        $this->paid = [9.0];
        $preview = $this->service()->previewCoupon(1, ['lines' => [self::free(10.0)], 'total' => 10.0], 'VERANO');

        $this->assertSame(9.0, $preview['total_paid']);
        $this->assertSame(['freeitem', 'orders'], array_column($this->requests, 'endpoint'));
    }

    public function testThePreviewSetsUpTheGenericProductsOnceMoreWhenTheShopHasOthers(): void
    {
        $this->setUpGenericProducts();
        $this->genericProduct = 40;
        $this->paid = [9.0];
        $stale = '{"error":"Validation failed","details":{"products.0.id_product_attribute":"Not a slot of the generic product of this VAT rate"}}';
        $cart = ['lines' => [self::free(10.0)], 'total' => 10.0];

        $this->refusals = [$stale];
        $this->service()->previewCoupon(1, $cart, 'VERANO');
        $this->assertSame(['orders', 'freeitem', 'orders'], array_column($this->requests, 'endpoint'));
        $this->assertSame(40, $this->requests[2]['body']['products'][0]['id_product']);

        $this->refusals = [$stale, $stale];
        $message = $this->refusal(fn () => $this->service()->previewCoupon(1, $cart, 'VERANO'));
        $this->assertSame('El artículo libre todavía no está preparado en la tienda: no se puede aplicar el cupón. Puedes cobrar sin él.', $message);
    }

    public function testACouponTheShopRejectsForThisTicketIsStillARejectedCoupon(): void
    {
        $this->setUpGenericProducts();
        $this->refusals = ['{"error":"Coupon checkout failed","details":"Coupon is no longer eligible"}'];

        $this->assertStringContainsString('Coupon preview rejected', $this->refusal(fn () => $this->service()->previewCoupon(1, ['lines' => [self::free(10.0)], 'total' => 10.0], 'VERANO')));
    }
}
