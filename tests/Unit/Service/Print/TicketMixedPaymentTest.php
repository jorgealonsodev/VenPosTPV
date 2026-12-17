<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\Service\Print;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use VenPosTPV\Service\Print\EscPosTicketBuilder;
use VenPosTPV\Service\Print\TicketData;
use VenPosTPV\Service\Print\TicketDataResolver;
use VenPosTPV\Service\Print\TicketLine;
use VenPosTPV\Service\Print\TicketVerificationService;

/**
 * A mixed payment prints how much was paid in cash and how much by card, on the PDF
 * and on ESC/POS; reprints of earlier sales too, since the split is stored with the
 * sale (payment_breakdown.tender).
 */
final class TicketMixedPaymentTest extends TestCase
{
    /** @param array{cash: float, card: float}|null $split */
    private function ticket(string $method, ?array $split): TicketData
    {
        return new TicketData(
            orderId: 42, reference: 'A26001600', storeName: 'Tienda', storeAddress: '', ticketHeader: '', ticketFooter: '',
            ticketLogo: null, ticketWidthPx: null, date: new \DateTimeImmutable('2026-12-17 12:00'), cashierName: 'Ana',
            lines: [new TicketLine('Bañador', 1, 90.0, 90.0)],
            subtotal: 74.38, tax: 15.62, total: 90.0,
            paymentMethod: $method, amountTendered: 90.0, changeDue: 0.0, verificationUrl: 'http://tpv/v',
            mixedSplit: $split,
        );
    }

    private function html(TicketData $ticket): string
    {
        $twig = new Environment(new FilesystemLoader(\dirname(__DIR__, 4) . '/templates'));

        return $twig->render('ticket/print.html.twig', ['ticket' => $ticket, 'giftMode' => false, 'qrPath' => '', 'barcodePath' => '', 'logoPath' => '']);
    }

    private function escPos(TicketData $ticket): string
    {
        return (new EscPosTicketBuilder(['type' => 'network', 'host' => '127.0.0.1', 'port' => 9100, 'paperWidth' => 80, 'enabled' => true]))->build($ticket);
    }

    public function testThePdfTicketShowsTheCashAndCardParts(): void
    {
        $html = $this->html($this->ticket('mixed', ['cash' => 70.0, 'card' => 20.0]));

        $this->assertStringContainsString('<div>Efectivo: 70,00 €</div>', $html);
        $this->assertStringContainsString('<div>Tarjeta: 20,00 €</div>', $html);
    }

    public function testTheEscPosTicketShowsTheCashAndCardParts(): void
    {
        $bytes = $this->escPos($this->ticket('mixed', ['cash' => 70.0, 'card' => 20.0]));

        $this->assertStringContainsString("Metodo: Mixto\nEfectivo: 70.00 \x80\nTarjeta: 20.00 \x80\n", $bytes);
    }

    public function testThePdfTicketNamesThePaymentMethodInSpanish(): void
    {
        foreach (['cash' => 'Efectivo', 'card' => 'Tarjeta', 'mixed' => 'Mixto', 'voucher' => 'Vale'] as $method => $label) {
            $this->assertStringContainsString('<div>Metodo: ' . $label . '</div>', $this->html($this->ticket($method, null)), $method);
        }
    }

    public function testATicketPaidOneWayHasNoSplit(): void
    {
        $this->assertStringNotContainsString('Efectivo:', $this->html($this->ticket('cash', null)));
        $this->assertStringNotContainsString('Efectivo:', $this->escPos($this->ticket('cash', null)));
        $this->assertStringNotContainsString('Tarjeta:', $this->escPos($this->ticket('card', null)));
    }

    public function testTheResolverReadsTheSplitOfAMixedSaleOnly(): void
    {
        $cases = [
            ['mixed', ['cash' => 70, 'card' => 20], ['cash' => 70.0, 'card' => 20.0]],
            ['mixed', null, null],
            ['cash', ['cash' => 90, 'card' => 0], null],
            ['card', ['cash' => 0, 'card' => 90], null],
        ];
        foreach ($cases as [$method, $tender, $expected]) {
            $breakdown = ['reference' => 'A26001600', 'total' => 90.0, 'payment_method' => $method, 'lines' => []] + ($tender !== null ? ['tender' => $tender] : []);
            $order = ['id' => 9, 'ps_order_id' => 42, 'terminal_id' => 7, 'user_id' => 5, 'payment_breakdown' => json_encode($breakdown), 'created_at' => '2026-12-17 12:00:00'];
            $conn = $this->createMock(Connection::class);
            $conn->method('fetchAssociative')->willReturnCallback(fn (string $sql) => str_contains($sql, 'FROM order_meta') ? $order : false);
            $conn->method('fetchOne')->willReturn(false);
            $verification = $this->createMock(TicketVerificationService::class);
            $verification->method('buildVerificationUrl')->willReturn('http://v');

            $ticket = (new TicketDataResolver($conn, $verification, 'Tienda', ''))->resolve(42);

            $this->assertSame($expected, $ticket?->mixedSplit, $method . ' ' . json_encode($tender));
        }
    }
}
