<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Integration\Service\Refund;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use VenPosTPV\Service\Cart\CartService;
use VenPosTPV\Service\Cash\CashSessionService;
use VenPosTPV\Service\Cash\TerminalService;
use VenPosTPV\Service\Checkout\CheckoutService;
use VenPosTPV\Service\Checkout\FreeItemSettingsStore;
use VenPosTPV\Service\Checkout\PsOrderClient;
use VenPosTPV\Service\Exchange\ExchangeService;
use VenPosTPV\Service\Print\PrinterService;
use VenPosTPV\Service\Print\TicketDataResolver;
use VenPosTPV\Service\Print\TicketVerificationService;
use VenPosTPV\Service\Refund\Exception\RefundException;
use VenPosTPV\Service\Refund\OrderSearchService;
use VenPosTPV\Service\Refund\PsOrderLookupClient;
use VenPosTPV\Service\Refund\PsRefundClient;
use VenPosTPV\Service\Refund\RefundService;
use VenPosTPV\Service\Sale\TicketNumberer;
use VenPosTPV\Service\Stock\PendingUploadStock;
use VenPosTPV\Service\Sync\Outbox;
use VenPosTPV\Service\Sync\OutboxSync;
use VenPosTPV\Service\Sync\OutboxSyncTrigger;
use VenPosTPV\Tests\Support\TestDatabase;

/**
 * docs/prd/articulo-libre.md, A6: a free item is refunded with its ticket by what was
 * paid, never restocked, and its credit slip goes to the very order line PrestaShop
 * created for it. The shop is a fake that keeps the order as the module describes it.
 */
final class FreeItemRefundMySqlIntegrationTest extends TestCase
{
    private const TERMINAL_ID = 9481;
    private const LETTER = 'F';
    private const SESSION_ID = 9481;
    private const PRODUCT = 948101;
    private const PRICE = 12.10;
    private const PS_ORDER = 9481001;

    private ?Connection $connection = null;

    /** @var list<array<string, mixed>> the order's lines, as POST orderlookup returns them */
    private array $shopLines = [];

    /** @var list<array<string, mixed>> the slips the shop received */
    private array $slips = [];

    private int $lookups = 0;

    private ?\Throwable $lookupFailure = null;

    protected function setUp(): void
    {
        $this->connection = TestDatabase::connection();
        if ($this->connection === null) {
            $this->markTestSkipped('MySQL test database unavailable');
        }
        $this->clean();
        $c = $this->connection;
        $c->insert('terminal', ['id' => self::TERMINAL_ID, 'ps_shop_id' => 1, 'name' => 'Free refund', 'ticket_letter' => self::LETTER]);
        $c->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $c->insert('session', ['id' => self::SESSION_ID, 'terminal_id' => self::TERMINAL_ID, 'user_id' => 1, 'opened_at' => '2026-11-09 09:00:00', 'opening_cash' => 100]);
        $c->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        $c->insert('catalog_product', ['id' => self::PRODUCT, 'name' => 'Camiseta', 'price' => 10.0, 'price_ttc' => self::PRICE, 'price_net' => 10.0]);
        $c->insert('catalog_stock', ['id_product' => self::PRODUCT, 'id_product_attribute' => 0, 'quantity' => 5]);
        $_SESSION = ['shop_id' => 1, 'cash_session_id' => self::SESSION_ID, 'user_id' => 1, 'terminal_id' => self::TERMINAL_ID, 'role' => 'cashier'];
        $this->setUpGenericProducts(['21.00' => 22, '10.00' => 23]);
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
        foreach ($c->fetchFirstColumn('SELECT credit_note_number FROM refund WHERE session_id = ? AND credit_note_number IS NOT NULL', [self::SESSION_ID]) as $number) {
            $c->executeStatement('DELETE FROM fiscal_record WHERE number = ?', [(string) $number]);
        }
        foreach ($c->fetchAllAssociative('SELECT id, reference FROM order_meta WHERE session_id = ?', [self::SESSION_ID]) as $order) {
            $c->executeStatement('DELETE FROM outbox WHERE order_id = ?', [(int) $order['id']]);
            $c->executeStatement('DELETE FROM fiscal_record WHERE number = ?', [(string) $order['reference']]);
            $c->executeStatement('DELETE FROM exchange WHERE order_id = ?', [(int) $order['id']]);
        }
        // The chain head follows the records left, so later tests find a whole chain.
        $c->executeStatement('UPDATE fiscal_chain SET last_record_id = (SELECT MAX(id) FROM fiscal_record), last_hash = (SELECT hash FROM fiscal_record ORDER BY id DESC LIMIT 1) WHERE id = 1');
        $c->executeStatement('DELETE FROM refund_line WHERE refund_id IN (SELECT id FROM refund WHERE session_id = ?)', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM refund WHERE session_id = ?', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM credit_note_sequence');
        $c->executeStatement('DELETE FROM movement WHERE session_id = ?', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM order_meta WHERE session_id = ?', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM session WHERE id = ?', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM ticket_sequence WHERE letter = ?', [self::LETTER]);
        $c->executeStatement('DELETE FROM terminal WHERE id = ?', [self::TERMINAL_ID]);
        $c->executeStatement('DELETE FROM catalog_stock WHERE id_product = ?', [self::PRODUCT]);
        $c->executeStatement('DELETE FROM catalog_product WHERE id = ?', [self::PRODUCT]);
        $c->executeStatement("DELETE FROM app_setting WHERE name LIKE 'free\\_item.%'");
    }

    /** @param array<string, int> $rates rate => generic product id; slot n is combination product × 100 + n */
    private function setUpGenericProducts(array $rates): void
    {
        $map = [];
        foreach ($rates as $rate => $product) {
            $map[$rate] = ['id_product' => $product, 'slots' => array_combine(range(1, 20), range($product * 100 + 1, $product * 100 + 20))];
        }
        (new FreeItemSettingsStore($this->connection))->savePsProducts($map);
    }

    private function cash(): CashSessionService
    {
        return new CashSessionService($this->connection, $this->createMock(TerminalService::class), new RequestStack());
    }

    private function checkout(): CheckoutService
    {
        $c = $this->connection;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $m): Envelope => new Envelope($m));

        return new CheckoutService($this->createMock(CartService::class), $this->createMock(PsOrderClient::class), $c, $this->cash(), $bus, $this->createMock(PrinterService::class), false, null, new TicketNumberer($c), new Outbox($c), new OutboxSyncTrigger());
    }

    private function refunds(): RefundService
    {
        $client = $this->createMock(PsRefundClient::class);
        $client->expects($this->never())->method('createRefund');

        return new RefundService(new OrderSearchService($this->connection), $client, $this->connection, $this->cash());
    }

    /** @return array{uploaded: int, retried: int, incidents: int, recovered: int} */
    private function sync(int $minutesLater = 1): array
    {
        $orders = $this->createMock(PsOrderClient::class);
        $orders->method('createReferencedOrder')->willReturnCallback(function (array $payload): array {
            foreach ($payload['products'] as $i => $product) {
                $this->shopLines[] = [
                    'id_order_detail' => 500 + $i,
                    'product_id' => $product['id_product'],
                    'product_attribute_id' => $product['id_product_attribute'],
                    'name' => $product['concept'] ?? 'Camiseta',
                    'quantity' => $product['quantity'],
                    'refundable_quantity' => $product['quantity'],
                    'unit_price_tax_incl' => $product['price'],
                ];
            }

            return ['order_id' => self::PS_ORDER, 'reference' => (string) $payload['reference'], 'total_paid' => 0.0, 'replayed' => false];
        });
        $refunds = $this->createMock(PsRefundClient::class);
        $refunds->method('createRefund')->willReturnCallback(function (array $payload): array {
            $this->slips[] = $payload;

            return [
                'order_slip_id' => 8481, 'refunded_amount' => round(array_sum(array_column($payload['lines'], 'amount')), 2),
                'refunded_lines' => array_map(static fn (array $l): array => $l + ['restocked' => $l['restock']], $payload['lines']),
                'restock_failed' => [], 'replayed' => false,
            ];
        });
        $lookup = $this->createMock(PsOrderLookupClient::class);
        $lookup->method('lookup')->willReturnCallback(function (array $query): array {
            ++$this->lookups;
            if ($this->lookupFailure !== null) {
                throw $this->lookupFailure;
            }
            $this->assertSame(['id_order' => self::PS_ORDER], $query);

            return $this->shopLines === [] ? [] : [['id_order' => self::PS_ORDER, 'created_by_tpv' => true, 'lines' => $this->shopLines]];
        });
        $at = new \DateTimeImmutable(sprintf('+%d minutes', $minutesLater));

        return (new OutboxSync($this->connection, $orders, null, fn (): \DateTimeImmutable => $at, $refunds, orderLookupClient: $lookup))->run();
    }

    /** @return array<string, mixed> */
    private static function free(string $concept, float $price, int $rate = 21, int $qty = 1): array
    {
        return ['free_item' => true, 'concept' => $concept, 'name' => $concept, 'product_id' => 0, 'price' => $price, 'vat_rate' => $rate, 'qty' => $qty, 'discount' => 0];
    }

    /** @return array<string, mixed> */
    private static function shirt(): array
    {
        return ['product_id' => self::PRODUCT, 'id_product_attribute' => 0, 'qty' => 1, 'price' => self::PRICE, 'name' => 'Camiseta'];
    }

    /** @param list<array<string, mixed>> $lines */
    private function sell(array $lines, float $total, mixed $discount = null): int
    {
        return (int) $this->checkout()->createOrder(1, ['lines' => $lines, 'total' => $total] + ($discount !== null ? ['discount' => $discount] : []), 'cash', $total)['order_id'];
    }

    /** @return array<string, mixed> */
    private function refund(int $orderId, int $line, int $quantity = 1): array
    {
        return $this->refunds()->processSaleRefund(1, $orderId, [['line_index' => $line, 'quantity' => $quantity, 'restock' => true]], 'size');
    }

    /** @return array<string, mixed> */
    private function refundRow(int $orderId): array
    {
        return $this->connection->fetchAssociative("SELECT status, last_error FROM outbox WHERE order_id = ? AND type = 'refund' ORDER BY id DESC LIMIT 1", [$orderId]);
    }

    /** @return list<array{int, int}> product and combination of each line sent in each slip */
    private function slipLines(): array
    {
        return array_merge(...array_map(static fn (array $slip): array => array_map(static fn (array $l): array => [$l['id_product'], $l['id_product_attribute']], $slip['lines']), $this->slips));
    }

    public function testAFreeItemIsRefundedInPartsByWhatWasPaidAndIsNeverRestocked(): void
    {
        // 3 × 10,00 with 10 % off the ticket: 27,00 paid.
        $order = $this->sell([self::free('KRAKEN L NAVY', 10.0, 21, 3)], 27.0, ['type' => 'pct', 'value' => 10]);

        $first = $this->refund($order, 0, 1);
        $this->assertSame(9.0, $first['refunded_amount']);
        $this->assertSame(9.0, $first['cash_amount']);
        $rest = $this->refunds()->processSaleRefund(1, $order, null, 'size');
        $this->assertSame(18.0, $rest['refunded_amount']);

        $lines = $this->connection->fetchAllAssociative('SELECT line_index, product_id, id_product_attribute, quantity, amount, restock, restocked FROM refund_line WHERE refund_id IN (?, ?) ORDER BY id', [$first['refund_id'], $rest['refund_id']]);
        $this->assertEquals([
            ['line_index' => 0, 'product_id' => 0, 'id_product_attribute' => 0, 'quantity' => 1, 'amount' => '9.00', 'restock' => 0, 'restocked' => 0],
            ['line_index' => 0, 'product_id' => 0, 'id_product_attribute' => 0, 'quantity' => 2, 'amount' => '18.00', 'restock' => 0, 'restocked' => 0],
        ], $lines, 'restock is false although the browser asked for it');
        $this->assertSame([], array_filter((new PendingUploadStock($this->connection))->owedByPendingUploads(), static fn (string $key): bool => str_starts_with($key, '0:'), \ARRAY_FILTER_USE_KEY));

        try {
            $this->refund($order, 0, 1);
            $this->fail('expected a refusal');
        } catch (RefundException $e) {
            $this->assertSame(422, $e->getCode());
        }
    }

    public function testTheCreditNoteNamesTheConceptAndTheReportGroupsItWithItsSale(): void
    {
        $order = $this->sell([self::free('KRAKEN L NAVY', 10.0)], 10.0);
        $refund = $this->refund($order, 0);

        $ticket = (new TicketDataResolver($this->connection, $this->createMock(TicketVerificationService::class), 'Club', 'Calle 1'))->resolveRefund($refund['refund_id']);
        $this->assertSame('KRAKEN L NAVY', $ticket->lines[0]->name);
        $this->assertSame(10.0, $ticket->total);

        $this->assertSame('KRAKEN L NAVY', $this->connection->fetchOne('SELECT name FROM refund_line WHERE refund_id = ?', [$refund['refund_id']]), 'the product report groups free items by this name');
    }

    public function testARefundMadeBeforeTheUploadGoesToTheSlotOfItsLine(): void
    {
        // Same concept, price and rate: only the slot tells them apart.
        $order = $this->sell([self::free('Arreglo', 5.0), self::shirt(), self::free('Arreglo', 5.0), self::free('Cuota', 30.0, 10)], 52.1);
        $this->refund($order, 2);
        $this->refund($order, 3);

        $this->assertSame(3, $this->sync()['uploaded']);

        $this->assertSame([[22, 2202], [23, 2301]], $this->slipLines());
        $this->assertSame(['id_product' => 22, 'id_product_attribute' => 2202, 'quantity' => 1, 'amount' => 5.0, 'restock' => false], $this->slips[0]['lines'][0], 'the module request keeps its shape');
        $this->assertSame(self::PS_ORDER, $this->slips[0]['ps_order_id']);
        $this->assertSame('done', $this->refundRow($order)['status']);
    }

    public function testAfterTheGenericProductsAreRecreatedTheRefundGoesToTheLinesOfTheOldOrder(): void
    {
        $order = $this->sell([self::free('Arreglo', 5.0), self::free('Bajo', 7.5), self::free('Arreglo', 5.0), self::free('Cuota', 30.0, 10)], 47.5);
        $this->sync();
        $this->setUpGenericProducts(['21.00' => 32, '10.00' => 33]);
        foreach ([1, 2, 3] as $line) {
            $this->refund($order, $line);
        }

        $this->assertSame(3, $this->sync()['uploaded']);

        $this->assertSame([[22, 2202], [22, 2203], [23, 2301]], $this->slipLines());
    }

    /**
     * The upload carries the price before discounts (as for catalog lines), which is
     * also the price of the sale line: a discount never hides the line of the order.
     */
    public function testDiscountedLinesAreStillFoundAfterTheGenericProductsAreRecreated(): void
    {
        // Two lines that differ only in their discount, and 10 % off the whole ticket.
        $order = $this->sell([['discount' => 50] + self::free('Arreglo', 10.0), self::free('Arreglo', 10.0), ['discount' => 25] + self::free('Cuota', 40.0, 10)], 40.5, ['type' => 'pct', 'value' => 10]);
        $this->sync();
        $this->assertEquals([10.0, 10.0, 40.0], array_column($this->shopLines, 'unit_price_tax_incl'), 'the order holds the price before discounts');
        $this->setUpGenericProducts(['21.00' => 32, '10.00' => 33]);
        foreach ([1, 0, 2] as $line) {
            $this->refund($order, $line);
        }

        $this->assertSame(3, $this->sync()['uploaded']);

        $this->assertSame([[22, 2202], [22, 2201], [23, 2301]], $this->slipLines());
        $this->assertSame([9.0, 4.5, 27.0], array_map(static fn (array $slip): float => $slip['lines'][0]['amount'], $this->slips), 'each line gives back what was paid for it');
    }

    public function testTheOrderIsStillResolvedWhileTheGenericProductsAreForgotten(): void
    {
        $order = $this->sell([self::free('Arreglo', 5.0)], 5.0);
        $this->sync();
        (new FreeItemSettingsStore($this->connection))->forgetPsProducts();
        $this->refund($order, 0);

        $this->assertSame(1, $this->sync()['uploaded']);

        $this->assertSame([[22, 2201]], $this->slipLines());
    }

    public function testLinesThatCannotBeToldApartAreAnIncidentAndNoSlipIsSent(): void
    {
        // Same concept, price and quantity at two rates, and both products recreated.
        $order = $this->sell([self::free('Arreglo', 5.0), self::free('Arreglo', 5.0, 10)], 10.0);
        $this->sync();
        $this->setUpGenericProducts(['21.00' => 32, '10.00' => 33]);
        $this->refund($order, 1);

        $this->assertSame(1, $this->sync()['incidents']);

        $this->assertSame([], $this->slips);
        $this->assertSame('incident', $this->refundRow($order)['status']);
        $this->assertStringContainsString('No se puede identificar el artículo libre «Arreglo»', $this->refundRow($order)['last_error']);
    }

    public function testALineThatIsNoLongerInTheOrderIsAnIncident(): void
    {
        $order = $this->sell([self::free('Arreglo', 5.0), self::shirt()], 17.1);
        $this->sync();
        $this->shopLines = array_values(array_filter($this->shopLines, static fn (array $l): bool => $l['product_id'] === self::PRODUCT));
        $this->refund($order, 0);

        $this->assertSame(1, $this->sync()['incidents']);
        $this->assertSame([], $this->slips);
    }

    /** @return iterable<string, array{0: \Throwable, 1: string}> */
    public static function lookupFailures(): iterable
    {
        yield 'shop unreachable' => [RefundException::psUnavailable('Connection refused'), 'pending'];
        yield 'query rejected' => [RefundException::validationFailed('bad query'), 'incident'];
    }

    #[DataProvider('lookupFailures')]
    public function testWhenTheOrderCannotBeReadNoSlipIsSent(\Throwable $failure, string $status): void
    {
        $order = $this->sell([self::free('Arreglo', 5.0)], 5.0);
        $this->sync();
        $this->refund($order, 0);
        $this->lookupFailure = $failure;

        $this->sync();

        $this->assertSame([], $this->slips);
        $this->assertSame($status, $this->refundRow($order)['status']);
    }

    public function testACatalogLineIsRefundedAsBeforeWithoutReadingTheOrder(): void
    {
        $order = $this->sell([self::free('Arreglo', 5.0, 10), self::shirt()], 17.1);
        $refund = $this->refund($order, 1);

        $this->assertSame(5, (int) $this->connection->fetchOne('SELECT quantity FROM catalog_stock WHERE id_product = ?', [self::PRODUCT]), 'restocked');
        $this->assertNull($this->connection->fetchOne('SELECT name FROM refund_line WHERE refund_id = ?', [$refund['refund_id']]));
        $this->sync();
        $this->assertSame(0, $this->lookups);
        $this->assertSame([['id_product' => self::PRODUCT, 'id_product_attribute' => 0, 'quantity' => 1, 'amount' => self::PRICE, 'restock' => true]], $this->slips[0]['lines']);
        $this->assertSame(1, (int) $this->connection->fetchOne('SELECT restocked FROM refund_line WHERE refund_id = ?', [$refund['refund_id']]));
    }

    public function testTheCreditNoteVatIsTheOneOfTheRefundedLines(): void
    {
        // 11,00 at 10 % (1,00 of VAT) + 12,10 at 21 % (2,10): the sale average would give 1,48.
        $order = $this->sell([self::free('Curso', 11.0, 10), self::shirt()], 23.1);
        $refund = $this->refund($order, 0);

        $record = $this->connection->fetchAssociative('SELECT tax_total, total FROM fiscal_record WHERE refund_id = ?', [$refund['refund_id']]);
        $this->assertSame('-1.00', $record['tax_total']);
        $this->assertSame('-11.00', $record['total']);
    }

    public function testRefundingAWholeMixedTicketGivesBackExactlyItsVat(): void
    {
        $order = $this->sell([self::free('Curso', 11.0, 10), self::shirt()], 23.1);
        $refund = $this->refunds()->processSaleRefund(1, $order, null, 'size');

        $this->assertSame('-3.10', $this->connection->fetchOne('SELECT tax_total FROM fiscal_record WHERE refund_id = ?', [$refund['refund_id']]));
        $this->assertSame([0, 1], array_map('intval', $this->connection->fetchFirstColumn('SELECT restock FROM refund_line WHERE refund_id = ? ORDER BY line_index', [$refund['refund_id']])));
    }

    /** @return iterable<string, array{0: list<int>, 1: float, 2: string}> refunded lines, printed VAT, recorded VAT */
    public static function printedVat(): iterable
    {
        yield 'free item' => [[0], 1.0, '-1.00'];
        yield 'free item and catalog line' => [[0, 1], 3.1, '-3.10'];
        // Catalog lines alone keep the sale average: 12,10 × 3,10 / 23,10.
        yield 'catalog line only' => [[1], 1.62, '-1.62'];
    }

    /** @param list<int> $lines */
    #[DataProvider('printedVat')]
    public function testThePrintedCreditNoteHasTheVatOfItsFiscalRecord(array $lines, float $printed, string $recorded): void
    {
        $order = $this->sell([self::free('Curso', 11.0, 10), self::shirt()], 23.1);
        $refund = $this->refunds()->processSaleRefund(1, $order, array_map(static fn (int $line): array => ['line_index' => $line, 'quantity' => 1, 'restock' => true], $lines), 'size');

        $ticket = (new TicketDataResolver($this->connection, $this->createMock(TicketVerificationService::class), 'Club', 'Calle 1'))->resolveRefund($refund['refund_id']);

        $this->assertSame($recorded, $this->connection->fetchOne('SELECT tax_total FROM fiscal_record WHERE refund_id = ?', [$refund['refund_id']]));
        $this->assertSame($printed, $ticket->tax);
        $this->assertSame(round($ticket->total - $printed, 2), $ticket->subtotal);
    }

    public function testAFreeItemCanBeTheReturnedPartOfAnExchange(): void
    {
        $order = $this->sell([self::free('KRAKEN L NAVY', 20.0)], 20.0);
        $service = new ExchangeService($this->refunds(), $this->checkout(), $this->connection);

        $result = $service->processExchange(1, 0, [['line_index' => 0, 'quantity' => 1, 'restock' => true]], 'size', '', ['lines' => [self::shirt()], 'total' => self::PRICE], '', 0.0, false, 1, $order);

        $this->assertSame('done', $result['status']);
        $this->assertSame(20.0, $result['credit']);
        $this->assertSame(7.9, $result['refund']['cash_amount'], 'what the new item does not absorb');
        $this->assertSame(4, (int) $this->connection->fetchOne('SELECT quantity FROM catalog_stock WHERE id_product = ?', [self::PRODUCT]), 'only the new item moves stock');
    }

    /** The lines as RefundScreen sends them. */
    public function testFreeItemsCanBeTheNewItemsOfAnExchange(): void
    {
        $order = $this->sell([self::free('KRAKEN L NAVY', 40.0)], 40.0);
        $service = new ExchangeService($this->refunds(), $this->checkout(), $this->connection);
        $new = [self::free('Arreglo', 25.0), self::free('Arreglo', 30.0)];

        $result = $service->processExchange(1, 0, [['line_index' => 0, 'quantity' => 1, 'restock' => false]], 'size', '', ['lines' => $new, 'total' => 55.0], 'card', 0.0, false, 1, $order);

        $this->assertSame('done', $result['status']);
        $this->assertSame(15.0, $result['balance']);
        $upload = json_decode((string) $this->connection->fetchOne("SELECT payload FROM outbox WHERE order_id = ? AND type = 'sale'", [$result['sale']['order_id']]), true);
        $this->assertEquals([[1, 25.0], [2, 30.0]], array_map(static fn (array $p): array => [$p['slot'], $p['price']], $upload['products']));
    }

    /** @return iterable<string, array{0: list<string>}> */
    public static function missingData(): iterable
    {
        yield 'no paid total' => [['paid_total']];
        yield 'no product and not a free item' => [['free_item']];
    }

    /** @param list<string> $missing */
    #[DataProvider('missingData')]
    public function testASaleThatReallyLacksTheDataIsStillRefused(array $missing): void
    {
        $order = $this->sell([self::free('Arreglo', 5.0)], 5.0);
        $breakdown = json_decode((string) $this->connection->fetchOne('SELECT payment_breakdown FROM order_meta WHERE id = ?', [$order]), true);
        $breakdown['lines'][0] = array_diff_key($breakdown['lines'][0], array_flip($missing));
        $this->connection->update('order_meta', ['payment_breakdown' => json_encode($breakdown)], ['id' => $order]);

        $this->expectException(RefundException::class);
        $this->expectExceptionMessage('This sale was recorded before refunds were supported and cannot be refunded from the TPV');
        $this->refund($order, 0);
    }
}
