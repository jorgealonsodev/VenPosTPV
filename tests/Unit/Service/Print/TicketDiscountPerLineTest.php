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
use VenPosTPV\Service\Print\TicketVerificationService;

/**
 * A discount on the whole ticket prints under each product the part it took, and
 * what the product cost after it: the amount a refund gives back.
 */
final class TicketDiscountPerLineTest extends TestCase
{
    /** @param list<array<string, mixed>> $lines */
    private function ticket(array $lines, float $total): TicketData
    {
        $breakdown = ['reference' => 'A26001600', 'total' => $total, 'payment_method' => 'card', 'lines' => $lines];
        $order = ['id' => 9, 'ps_order_id' => 42, 'terminal_id' => 7, 'user_id' => 5, 'payment_breakdown' => json_encode($breakdown), 'created_at' => '2026-12-23 19:15:00'];
        $conn = $this->createMock(Connection::class);
        $conn->method('fetchAssociative')->willReturnCallback(static fn (string $sql) => str_contains($sql, 'FROM order_meta') ? $order : false);
        $conn->method('fetchAllAssociative')->willReturn([]);

        return (new TicketDataResolver($conn, $this->createMock(TicketVerificationService::class), 'Tienda', ''))->resolve(42);
    }

    private function html(TicketData $ticket, bool $gift = false): string
    {
        return (new Environment(new FilesystemLoader(\dirname(__DIR__, 4) . '/templates')))
            ->render('ticket/print.html.twig', ['ticket' => $ticket, 'giftMode' => $gift, 'qrPath' => '', 'barcodePath' => '', 'logoPath' => '']);
    }

    private function escPos(TicketData $ticket, bool $gift = false): string
    {
        return (new EscPosTicketBuilder(['type' => 'network', 'host' => '127.0.0.1', 'port' => 9100, 'paperWidth' => 80, 'enabled' => true]))->build($ticket, $gift);
    }

    public function testATicketDiscountShowsThePartOfEachProduct(): void
    {
        $ticket = $this->ticket([
            ['name' => 'ENERGY', 'qty' => 1, 'price' => 45, 'line_total' => 45, 'paid_total' => 43.33],
            ['name' => 'TANK', 'qty' => 1, 'price' => 36, 'line_total' => 36, 'paid_total' => 34.67],
        ], 78.0);

        $html = $this->html($ticket);
        $paper = $this->escPos($ticket);
        foreach (['Dto. ticket: -1,67 € = 43,33 €', 'Dto. ticket: -1,33 € = 34,67 €', 'Dto. ticket: -3,00 €'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (["Dto. ticket: -1.67 \x80 = 43.33 \x80", "Dto. ticket: -1.33 \x80 = 34.67 \x80", 'Dto. ticket: -3.00'] as $text) {
            $this->assertStringContainsString($text, $paper);
        }
        $this->assertStringNotContainsString('Dto.', $this->html($ticket, true), 'a gift ticket shows no amounts');
        $this->assertStringNotContainsString('Dto.', $this->escPos($ticket, true));
    }

    public function testADiscountOnOneProductShowsOnlyOnIt(): void
    {
        $ticket = $this->ticket([
            ['name' => 'ENERGY', 'qty' => 1, 'price' => 45, 'line_total' => 45, 'discount_amount' => 3, 'discount_pct' => null, 'paid_total' => 42],
            ['name' => 'TANK', 'qty' => 1, 'price' => 36, 'line_total' => 36, 'paid_total' => 36],
        ], 78.0);

        $this->assertStringContainsString('<div>Dto.: -3,00 €</div>', $this->html($ticket));
        $this->assertStringContainsString('  Dto.: -3.00', $this->escPos($ticket));
        $this->assertStringNotContainsString('Dto. ticket', $this->html($ticket) . $this->escPos($ticket));
    }

    public function testASaleStoredWithoutPaidTotalsPrintsAsBefore(): void
    {
        $ticket = $this->ticket([['name' => 'ENERGY', 'qty' => 1, 'price' => 45, 'line_total' => 45]], 42.0);

        $this->assertSame(1, substr_count($this->html($ticket), 'Dto. ticket'));
    }
}
