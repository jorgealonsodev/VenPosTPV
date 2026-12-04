<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\EventListener;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use VenPosTPV\EventListener\AnonymousApiResponseListener;

/**
 * Pentest 2026-12-04 #3: an anonymous caller must not tell an administrators-only
 * route (403) from a route that needs a session (401), nor learn a route's methods
 * from a 405 and its Allow header. Signed-in users keep the messages as before.
 */
final class AnonymousApiResponseListenerTest extends TestCase
{
    private static function request(string $path, ?int $userId = null, bool $cookie = true): Request
    {
        $request = Request::create($path);
        $session = new Session(new MockArraySessionStorage());
        if ($userId !== null) {
            $session->set('user_id', $userId);
        }
        $request->setSession($session);
        if ($cookie) {
            $request->cookies->set($session->getName(), 'sid');
        }

        return $request;
    }

    private static function kernel(): HttpKernelInterface
    {
        return new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };
    }

    private static function respond(Request $request, Response $response): Response
    {
        $event = new ResponseEvent(self::kernel(), $request, HttpKernelInterface::MAIN_REQUEST, $response);
        (new AnonymousApiResponseListener())->onResponse($event);

        return $event->getResponse();
    }

    public function testAnAnonymousAdminOnlyRefusalLooksLikeAMissingSession(): void
    {
        foreach ([self::request('/api/numbering'), self::request('/api/numbering', null, false)] as $request) {
            $response = self::respond($request, new JsonResponse(['error' => 'Solo un administrador puede cambiar la numeración'], 403));

            self::assertSame(401, $response->getStatusCode());
            self::assertSame(['error' => 'Unauthorized'], json_decode((string) $response->getContent(), true));
            self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    public function testASignedInCashierStillReadsWhyItWasRefused(): void
    {
        $response = self::respond(self::request('/api/numbering', 5), new JsonResponse(['error' => 'Acceso denegado — solo administradores'], 403));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('Acceso denegado — solo administradores', json_decode((string) $response->getContent(), true)['error']);
    }

    public function testTheLoginLockoutAndOtherResponsesAreUntouched(): void
    {
        $locked = self::respond(self::request('/api/auth/login'), new JsonResponse(['error' => 'Cuenta bloqueada', 'locked' => true], 403));
        self::assertSame(403, $locked->getStatusCode());
        self::assertTrue(json_decode((string) $locked->getContent(), true)['locked']);

        $page = self::respond(self::request('/app/settings'), new JsonResponse(['error' => 'x'], 403));
        self::assertSame(403, $page->getStatusCode());

        $ok = self::respond(self::request('/api/health'), new JsonResponse(['status' => 'healthy']));
        self::assertSame(200, $ok->getStatusCode());
    }

    private static function exception(Request $request, \Throwable $e): \Throwable
    {
        $event = new ExceptionEvent(self::kernel(), $request, HttpKernelInterface::MAIN_REQUEST, $e);
        (new AnonymousApiResponseListener())->onException($event);

        return $event->getThrowable();
    }

    public function testAnAnonymousWrongMethodLooksLikeAMissingRoute(): void
    {
        $thrown = self::exception(self::request('/api/employees/1'), new MethodNotAllowedHttpException(['PUT']));

        self::assertInstanceOf(NotFoundHttpException::class, $thrown);
        self::assertSame([], $thrown->getHeaders(), 'no Allow header');
    }

    public function testASignedInUserStillGets405(): void
    {
        $original = new MethodNotAllowedHttpException(['PUT']);

        self::assertSame($original, self::exception(self::request('/api/employees/1', 5), $original));
        self::assertSame($original, self::exception(self::request('/app/pos'), $original), 'only /api');
    }
}
