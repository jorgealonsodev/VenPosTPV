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
use VenPosTPV\Service\Checkout\PsOrderClient;
use VenPosTPV\Service\Exchange\ExchangeService;
use VenPosTPV\Service\Print\PrinterService;
use VenPosTPV\Service\Print\TicketData;
use VenPosTPV\Service\Print\TicketDataResolver;
use VenPosTPV\Service\Print\TicketVerificationService;
use VenPosTPV\Service\Refund\OrderSearchService;
use VenPosTPV\Service\Refund\PsRefundClient;
use VenPosTPV\Service\Refund\RefundService;
use VenPosTPV\Service\Sale\TicketNumberer;
use VenPosTPV\Service\Sync\Outbox;
use VenPosTPV\Service\Sync\OutboxSyncTrigger;
use VenPosTPV\Tests\Support\TestDatabase;

/**
 * The VAT of a credit note (CreditNoteVat): the rate of each returned line, the same
 * on paper as in the fiscal record, and never more than the VAT of the sale.
 */
final class CreditNoteVatMySqlIntegrationTest extends TestCase
{
    private const TERMINAL_ID = 9482;
    private const LETTER = 'V';
    private const SESSION_ID = 9482;
    /** product id => [price with VAT, price without VAT] */
    private const PRODUCTS = [
        948201 => [12.10, 10.0],   // 21 %
        948202 => [5.0, 4.55],     // 10 %
        948203 => [100.0, 100.0],  // 0 %
        948204 => [100.0, 82.64],  // 21 %
        948205 => [1.0, 1.0],      // 0 %
        948206 => [3.33, 2.75],    // 21 %
    ];

    private ?Connection $connection = null;

    protected function setUp(): void
    {
        $this->connection = TestDatabase::connection();
        if ($this->connection === null) {
            $this->markTestSkipped('MySQL test database unavailable');
        }
        $this->clean();
        $c = $this->connection;
        $c->insert('terminal', ['id' => self::TERMINAL_ID, 'ps_shop_id' => 1, 'name' => 'Credit note VAT', 'ticket_letter' => self::LETTER]);
        $c->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $c->insert('session', ['id' => self::SESSION_ID, 'terminal_id' => self::TERMINAL_ID, 'user_id' => 1, 'opened_at' => '2026-11-09 09:00:00', 'opening_cash' => 100]);
        $c->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        foreach (self::PRODUCTS as $id => [$gross, $net]) {
            $c->insert('catalog_product', ['id' => $id, 'name' => 'Producto ' . $id, 'price' => $net, 'price_ttc' => $gross, 'price_net' => $net]);
            $c->insert('catalog_stock', ['id_product' => $id, 'id_product_attribute' => 0, 'quantity' => 500]);
        }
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
        foreach ($c->fetchFirstColumn('SELECT id FROM order_meta WHERE session_id = ?', [self::SESSION_ID]) as $id) {
            $c->executeStatement('DELETE FROM outbox WHERE order_id = ?', [(int) $id]);
            $c->executeStatement('DELETE FROM exchange WHERE order_id = ?', [(int) $id]);
        }
        // The chain head follows the records left, so later tests find a whole chain.
        $c->executeStatement('UPDATE fiscal_chain SET last_record_id = (SELECT MAX(id) FROM fiscal_record), last_hash = (SELECT hash FROM fiscal_record ORDER BY id DESC LIMIT 1) WHERE id = 1');
        $c->executeStatement('DELETE FROM outbox WHERE order_id IS NULL AND request_id IN (SELECT request_id FROM refund WHERE session_id = ?)', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM refund_line WHERE refund_id IN (SELECT id FROM refund WHERE session_id = ?)', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM refund WHERE session_id = ?', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM credit_note_sequence');
        $c->executeStatement('DELETE FROM movement WHERE session_id = ?', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM order_meta WHERE session_id = ?', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM session WHERE id = ?', [self::SESSION_ID]);
        $c->executeStatement('DELETE FROM ticket_sequence WHERE letter = ?', [self::LETTER]);
        $c->executeStatement('DELETE FROM terminal WHERE id = ?', [self::TERMINAL_ID]);
        foreach (array_keys(self::PRODUCTS) as $id) {
            $c->executeStatement('DELETE FROM catalog_stock WHERE id_product = ?', [$id]);
            $c->executeStatement('DELETE FROM catalog_product WHERE id = ?', [$id]);
        }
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
        return new RefundService(new OrderSearchService($this->connection), $this->createMock(PsRefundClient::class), $this->connection, $this->cash());
    }

    /**
     * @param array<int, int> $quantities product => units, one line each
     *
     * @return array{0: int, 1: float} the sale and its VAT
     */
    private function sell(array $quantities, ?float $total = null): array
    {
        $lines = [];
        $sum = 0.0;
        foreach ($quantities as $id => $quantity) {
            [$gross, $net] = self::PRODUCTS[$id];
            $lines[] = ['product_id' => $id, 'id_product_attribute' => 0, 'qty' => $quantity, 'price' => $gross, 'price_net' => $net, 'name' => 'Producto ' . $id];
            $sum += $quantity * $gross;
        }
        $sum = round($sum, 2);
        $payload = ['lines' => $lines, 'total' => $total ?? $sum];
        if ($total !== null) {
            $payload['discount'] = ['type' => 'amt', 'value' => round($sum - $total, 2)];
        }
        $order = (int) $this->checkout()->createOrder(1, $payload, 'cash', $total ?? $sum)['order_id'];

        return [$order, (float) $this->connection->fetchOne('SELECT tax_total FROM fiscal_record WHERE order_id = ?', [$order])];
    }

    private function refund(int $order, int $line, int $quantity = 1): int
    {
        return (int) $this->refunds()->processSaleRefund(1, $order, [['line_index' => $line, 'quantity' => $quantity, 'restock' => true]], 'size')['refund_id'];
    }

    private function refundRest(int $order): int
    {
        return (int) $this->refunds()->processSaleRefund(1, $order, null, 'size')['refund_id'];
    }

    /** VAT of a credit note in the fiscal record, checked against the printed one. */
    private function vat(int $refund): float
    {
        $recorded = round(-(float) $this->connection->fetchOne('SELECT tax_total FROM fiscal_record WHERE refund_id = ?', [$refund]), 2);
        $this->assertSame($recorded, $this->printed($refund)->tax, 'paper and fiscal record agree');

        return $recorded;
    }

    private function printed(int $refund): TicketData
    {
        $ticket = (new TicketDataResolver($this->connection, $this->createMock(TicketVerificationService::class), 'Tienda', 'Calle 1'))->resolveRefund($refund);
        $this->assertNotNull($ticket);

        return $ticket;
    }

    /** Leaves the credit note as the version before CreditNoteVat issued it: the sale's average. */
    private function issuedWithTheAverage(int $order, int $refund): float
    {
        $sale = json_decode((string) $this->connection->fetchOne('SELECT payment_breakdown FROM order_meta WHERE id = ?', [$order]), true);
        $total = (float) $this->connection->fetchOne('SELECT total FROM refund WHERE id = ?', [$refund]);
        $vat = round($total * $sale['tax'] / $sale['total'], 2);
        $this->connection->update('fiscal_record', ['tax_total' => number_format(-$vat, 2, '.', '')], ['refund_id' => $refund]);

        return $vat;
    }

    public function testEachCatalogLineOfAMixedSaleIsRefundedAtItsOwnRate(): void
    {
        [$order, $saleVat] = $this->sell([948201 => 1, 948202 => 1]);
        $this->assertSame(2.55, $saleVat);

        $this->assertSame(2.10, $this->vat($this->refund($order, 0)), 'the average would give 1.80');
        $this->assertSame(0.45, $this->vat($this->refund($order, 1)));
    }

    public function testAMixedSaleRefundedAtOnceGivesBackItsVat(): void
    {
        [$order, $saleVat] = $this->sell([948201 => 1, 948202 => 3, 948206 => 2]);

        $this->assertSame($saleVat, $this->vat($this->refundRest($order)));
    }

    /** @return iterable<string, array{0: array<int, int>, 1: ?float}> */
    public static function salesInParts(): iterable
    {
        yield 'mixed rates' => [[948201 => 2, 948202 => 3, 948206 => 7], null];
        yield 'mixed rates with a ticket discount' => [[948206 => 7, 948202 => 3, 948205 => 2], 33.33];
        yield 'one rate, whose rounded parts do not add up' => [[948206 => 7], null];
    }

    /** @param array<int, int> $quantities */
    #[DataProvider('salesInParts')]
    public function testASaleRefundedUnitByUnitGivesBackItsVatToTheCent(array $quantities, ?float $total): void
    {
        [$order, $saleVat] = $this->sell($quantities, $total);

        $returned = 0.0;
        foreach (array_values($quantities) as $line => $quantity) {
            for ($unit = 0; $unit < $quantity; ++$unit) {
                $vat = $this->vat($this->refund($order, $line));
                $this->assertGreaterThanOrEqual(0.0, $vat);
                $returned = round($returned + $vat, 2);
                $this->assertLessThanOrEqual($saleVat, $returned);
            }
        }

        $this->assertSame($saleVat, $returned);
    }

    public function testTheLastPartCompletesASaleWhoseFirstCreditNoteUsedTheAverage(): void
    {
        [$order, $saleVat] = $this->sell([948201 => 1, 948202 => 1]);
        $old = $this->refund($order, 0);
        $this->assertSame(1.80, $this->issuedWithTheAverage($order, $old));

        $this->assertSame(round($saleVat - 1.80, 2), $this->vat($this->refund($order, 1)));
    }

    public function testAfterAnAverageThatGaveBackTooMuchTheTotalNeverExceedsTheSaleVat(): void
    {
        // 100,00 without VAT and 2 × 12,10: the old note gave back VAT for the exempt line.
        [$order, $saleVat] = $this->sell([948203 => 1, 948201 => 2]);
        $old = $this->issuedWithTheAverage($order, $this->refund($order, 0));

        $second = $this->vat($this->refund($order, 1));
        $third = $this->vat($this->refund($order, 1));

        $this->assertGreaterThanOrEqual(0.0, $third);
        $this->assertSame($saleVat, round($old + $second + $third, 2));
    }

    public function testAfterAnAverageThatGaveBackTooLittleNoPartCarriesMoreVatThanItsAmountAllows(): void
    {
        // The taxed line went back first at the average; what is left is exempt.
        [$order, $saleVat] = $this->sell([948204 => 1, 948203 => 1, 948205 => 1]);
        $old = $this->issuedWithTheAverage($order, $this->refund($order, 0));

        $second = $this->vat($this->refund($order, 1));
        $last = $this->refund($order, 2);
        $third = $this->vat($last);

        $this->assertSame($saleVat, round($old + $second + $third, 2));
        $this->assertGreaterThan(0.0, $this->printed($last)->subtotal, 'a base of the same sign as the total');
    }

    public function testAReprintShowsTheVatRecordedWhenTheCreditNoteWasIssued(): void
    {
        [$order] = $this->sell([948201 => 1, 948202 => 1]);
        $old = $this->refund($order, 0);
        $this->issuedWithTheAverage($order, $old);
        $this->refund($order, 1);

        $ticket = $this->printed($old);

        $this->assertSame(1.80, $ticket->tax);
        $this->assertSame(10.30, $ticket->subtotal);
    }

    public function testACreditNoteWithoutFiscalRecordIsReprintedWithTheAverage(): void
    {
        [$order] = $this->sell([948201 => 1, 948202 => 1]);
        $old = $this->refund($order, 0);
        $this->connection->delete('fiscal_record', ['refund_id' => $old]);

        $this->assertSame(1.80, $this->printed($old)->tax, 'issued before the fiscal records, when it was the only rule');
        $last = $this->refund($order, 1);
        $this->assertSame(0.75, $this->vat($last), 'and it counts as given back');
    }

    public function testTheReprintOfARefundWithoutTicketDoesNotFollowTheCatalog(): void
    {
        $refund = (int) $this->refunds()->processNoTicketRefund(1, 1, [['product_id' => 948201, 'quantity' => 1, 'restock' => true]], 'cash', 'size')['refund_id'];
        $this->assertSame(2.10, $this->vat($refund));

        $this->connection->update('catalog_product', ['price_net' => 11.0], ['id' => 948201]);

        $this->assertSame(2.10, $this->printed($refund)->tax);
    }

    /** @param array<int, int> $quantities product => units */
    private function refundWithoutTicket(array $quantities): int
    {
        $lines = [];
        foreach ($quantities as $id => $quantity) {
            $lines[] = ['product_id' => $id, 'quantity' => $quantity, 'restock' => true];
        }

        return (int) $this->refunds()->processNoTicketRefund(1, 1, $lines, 'cash', 'size')['refund_id'];
    }

    /** @return iterable<string, array{0: array<int, int>, 1: float}> */
    public static function refundsWithoutTicket(): iterable
    {
        yield '10 %, not the 0.87 of 21 %' => [[948202 => 1], 0.45];
        yield 'no VAT' => [[948203 => 1], 0.0];
        yield 'each line at its rate' => [[948201 => 1, 948202 => 1], 2.55];
        // 103,33 has 17,93 of VAT; line by line it would be 17,36 + 0,58.
        yield 'rounded once per rate' => [[948204 => 1, 948206 => 1], 17.93];
    }

    /** @param array<int, int> $quantities */
    #[DataProvider('refundsWithoutTicket')]
    public function testARefundWithoutTicketRecordsTheRateOfEachProduct(array $quantities, float $vat): void
    {
        $this->assertSame($vat, $this->vat($this->refundWithoutTicket($quantities)));
    }

    public function testAProductWithoutNetPriceIsAssumedAt21AndOnlyThatOne(): void
    {
        $this->connection->update('catalog_product', ['price_net' => null], ['id' => 948203]);

        // 100,00 at the assumed 21 % and 5,00 at its 10 %.
        $this->assertSame(17.81, $this->vat($this->refundWithoutTicket([948203 => 1, 948202 => 1])));
    }

    public function testASaleWithoutStoredLinesKeepsTheAverage(): void
    {
        [$order, $saleVat] = $this->sell([948201 => 1, 948202 => 1]);
        $this->connection->delete('sale_line', ['order_id' => $order]);

        $this->assertSame(1.80, $this->vat($this->refund($order, 0)));
        $this->assertSame(round($saleVat - 1.80, 2), $this->vat($this->refund($order, 1)));
    }

    public function testAReturnedLineWithoutRateKeepsTheAverage(): void
    {
        [$order] = $this->sell([948201 => 1, 948202 => 1]);
        $this->connection->update('sale_line', ['vat_rate' => null], ['order_id' => $order, 'line_index' => 0]);

        $this->assertSame(1.80, $this->vat($this->refund($order, 0)));
    }

    public function testRatesGuessedFromTheCatalogThatDoNotExplainTheSaleVatAreNotUsed(): void
    {
        // tpv:sales:backfill-lines: the catalog says 0 % now, the sale had 21 %.
        [$order] = $this->sell([948201 => 1, 948202 => 1]);
        $this->connection->update('sale_line', ['vat_rate' => 0, 'approximate' => 1], ['order_id' => $order, 'line_index' => 0]);

        $this->assertSame(1.80, $this->vat($this->refund($order, 0)));
    }

    public function testASaleOfOneRateKeepsItsAverageUntilTheLastPart(): void
    {
        // 23,31 with 4,05 of VAT: 3,33 is 0,58 every time, and the last one 0,57.
        [$order, $saleVat] = $this->sell([948206 => 7]);
        $this->assertSame(4.05, $saleVat);

        $vat = [];
        for ($unit = 0; $unit < 7; ++$unit) {
            $vat[] = $this->vat($this->refund($order, 0));
        }

        $this->assertSame([0.58, 0.58, 0.58, 0.58, 0.58, 0.58, 0.57], $vat);
    }

    public function testTheReturnedPartOfAnExchangeUsesItsOwnRate(): void
    {
        [$order] = $this->sell([948201 => 1, 948202 => 1]);
        $service = new ExchangeService($this->refunds(), $this->checkout(), $this->connection);
        $new = ['product_id' => 948202, 'id_product_attribute' => 0, 'qty' => 1, 'price' => 5.0, 'name' => 'Producto'];

        $result = $service->processExchange(1, 0, [['line_index' => 0, 'quantity' => 1, 'restock' => true]], 'size', '', ['lines' => [$new], 'total' => 5.0], '', 0.0, false, 1, $order);

        $this->assertSame('done', $result['status']);
        $this->assertSame(2.10, $this->vat((int) $result['refund']['refund_id']));
    }

    /** Two tills refund the two halves of a sale at once: the second waits and sees the first. */
    public function testASecondTillSeesTheCreditNoteItWaitedFor(): void
    {
        [$order, $saleVat] = $this->sell([948206 => 7]);
        for ($unit = 0; $unit < 5; ++$unit) {
            $this->refund($order, 0);
        }
        $autoload = \dirname(__DIR__, 4) . '/vendor/autoload.php';
        $code = sprintf(
            'require %s; $c = VenPosTPV\Tests\Support\TestDatabase::connection();'
            . '$cash = new class($c) extends VenPosTPV\Service\Cash\CashSessionService { public function __construct(private $c) {}'
            . ' public function requireOpenSession(int $userId): array { return ["session_id" => %2$d, "terminal_id" => %3$d]; }'
            . ' public function lockOpenSessionInTransaction(int $id): void {} };'
            . '$ps = (new ReflectionClass(VenPosTPV\Service\Refund\PsRefundClient::class))->newInstanceWithoutConstructor();'
            . '(new VenPosTPV\Service\Refund\RefundService(new VenPosTPV\Service\Refund\OrderSearchService($c), $ps, $c, $cash))'
            . '->processSaleRefund(1, %4$d, [["line_index" => 0, "quantity" => 1, "restock" => true]], "size"); echo "ok";',
            var_export($autoload, true),
            self::SESSION_ID,
            self::TERMINAL_ID,
            $order
        );
        // Both start while the sale is locked here, so they really compete for it.
        $this->connection->beginTransaction();
        $this->connection->fetchOne('SELECT id FROM order_meta WHERE id = ? FOR UPDATE', [$order]);
        $tills = [];
        foreach ([0, 1] as $till) {
            $process = proc_open([\PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $tills[$till] = [$process, $pipes];
        }
        usleep(1500000);
        $this->connection->commit();
        foreach ($tills as [$process, $pipes]) {
            $this->assertSame('ok', stream_get_contents($pipes[1]), (string) stream_get_contents($pipes[2]));
            proc_close($process);
        }

        $vat = array_map('floatval', $this->connection->fetchFirstColumn('SELECT f.tax_total FROM fiscal_record f JOIN refund r ON r.id = f.refund_id WHERE r.order_id = ?', [$order]));
        $this->assertCount(7, $vat);
        $this->assertSame($saleVat, round(-array_sum($vat), 2));
    }
}
