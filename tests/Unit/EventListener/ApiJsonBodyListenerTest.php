<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\EventListener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use VenPosTPV\EventListener\ApiJsonBodyListener;

/**
 * Pentest 2026-12-04 #6: the hosting's filter inspects only bodies declared as JSON,
 * so a payload sent as text/plain passed it, and the API read it as JSON anyway.
 * A body sent to /api must say it is JSON, or it is refused before any route runs.
 */
final class ApiJsonBodyListenerTest extends TestCase
{
    private static function handle(string $method, string $path, ?string $contentType, string $body): ?Response
    {
        $server = $contentType === null ? [] : ['CONTENT_TYPE' => $contentType];
        $request = Request::create($path, $method, [], [], [], $server, $body);
        $event = new RequestEvent(new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        }, $request, HttpKernelInterface::MAIN_REQUEST);
        (new ApiJsonBodyListener())->onRequest($event);

        return $event->getResponse();
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function notJson(): iterable
    {
        yield 'text/plain' => ['POST', 'text/plain'];
        yield 'form' => ['POST', 'application/x-www-form-urlencoded'];
        yield 'multipart' => ['PUT', 'multipart/form-data; boundary=x'];
        yield 'xml' => ['PATCH', 'application/xml'];
        yield 'no content type' => ['DELETE', null];
    }

    #[DataProvider('notJson')]
    public function testABodyThatIsNotDeclaredJsonIsRefused(string $method, ?string $contentType): void
    {
        $response = self::handle($method, '/api/auth/login', $contentType, '{"type":"admin","user":"x"}');

        self::assertNotNull($response);
        self::assertSame(415, $response->getStatusCode());
        self::assertSame(['error' => 'Se espera un cuerpo JSON'], json_decode((string) $response->getContent(), true));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testAJsonBodyPassesAsBefore(): void
    {
        self::assertNull(self::handle('POST', '/api/checkout', 'application/json', '{"a":1}'));
        self::assertNull(self::handle('PUT', '/api/agent/v1/status', 'application/json; charset=utf-8', '{"a":1}'));
    }

    public function testRequestsWithoutABodyAndOutsideTheApiAreUntouched(): void
    {
        self::assertNull(self::handle('POST', '/api/auth/logout', null, ''), 'an empty POST');
        self::assertNull(self::handle('GET', '/api/cart', 'text/plain', ''), 'a GET');
        self::assertNull(self::handle('POST', '/sso', 'application/x-www-form-urlencoded', 'token=x'), 'outside /api');
    }
}
