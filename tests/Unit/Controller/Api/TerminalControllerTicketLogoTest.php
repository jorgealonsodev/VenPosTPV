<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\Controller\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use VenPosTPV\Controller\Api\TerminalController;
use VenPosTPV\Service\Print\SystemPrintQueue;
use VenPosTPV\Tests\Support\SessionRequest;

/**
 * Ajustes → Tienda: the ticket logo is kept only as PNG or JPG, the formats every
 * ticket (the PDF and the printer) shows. Any other image would be saved and then
 * silently missing from the ticket.
 */
final class TerminalControllerTicketLogoTest extends TestCase
{
    private const ADMIN = ['user_id' => 1, 'role' => 'admin', 'shop_id' => 1];
    private const PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @return array{0: TerminalController, 1: \ArrayObject<int, array<string, mixed>>} */
    private function controller(): array
    {
        $updates = new \ArrayObject();
        $conn = $this->createMock(Connection::class);
        $conn->method('fetchAssociative')->willReturn(['id' => 2, 'ps_shop_id' => 1, 'printer_config' => null, 'ticket_width_px' => 302]);
        $conn->method('fetchOne')->willReturn(0);
        $conn->method('update')->willReturnCallback(function (string $table, array $fields) use ($updates): int {
            $updates->append($fields);

            return 1;
        });

        return [new TerminalController($conn, $this->createMock(SystemPrintQueue::class)), $updates];
    }

    /** @return iterable<string, array{string}> */
    public static function shownFormats(): iterable
    {
        yield 'png' => ['data:image/png;base64,' . self::PIXEL];
        yield 'jpeg' => ['data:image/jpeg;base64,' . self::PIXEL];
        yield 'jpg' => ['data:image/jpg;base64,' . self::PIXEL];
    }

    #[DataProvider('shownFormats')]
    public function testAPngOrJpgLogoIsSaved(string $logo): void
    {
        [$controller, $updates] = $this->controller();

        $response = $controller->update(2, SessionRequest::json(['ticket_logo' => $logo], self::ADMIN));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['ticket_logo' => $logo], $updates[0]);
    }

    /** @return iterable<string, array{string}> */
    public static function hiddenFormats(): iterable
    {
        yield 'webp' => ['data:image/webp;base64,' . self::PIXEL];
        yield 'gif' => ['data:image/gif;base64,' . self::PIXEL];
        yield 'svg' => ['data:image/svg+xml;base64,' . self::PIXEL];
        yield 'not a data uri' => ['https://example.com/logo.png'];
    }

    #[DataProvider('hiddenFormats')]
    public function testAnyOtherLogoIsRefusedAndNothingIsSaved(string $logo): void
    {
        [$controller, $updates] = $this->controller();

        $response = $controller->update(2, SessionRequest::json(['ticket_logo' => $logo, 'store_name' => 'Tienda'], self::ADMIN));

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        $this->assertSame(
            'El logo del ticket tiene que ser PNG o JPG: con otro formato no sale en el ticket',
            json_decode((string) $response->getContent(), true)['error'] ?? null,
        );
        $this->assertCount(0, $updates);
    }

    public function testRemovingTheLogoStillWorks(): void
    {
        [$controller, $updates] = $this->controller();

        foreach ([null, ''] as $empty) {
            $response = $controller->update(2, SessionRequest::json(['ticket_logo' => $empty], self::ADMIN));
            $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        }

        $this->assertSame([['ticket_logo' => null], ['ticket_logo' => null]], $updates->getArrayCopy());
    }
}
