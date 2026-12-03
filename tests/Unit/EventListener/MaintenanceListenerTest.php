<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\EventListener;

use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Controller\ArgumentResolverInterface;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use VenPosTPV\EventListener\MaintenanceListener;
use VenPosTPV\EventListener\SecurityHeadersListener;
use VenPosTPV\Service\Maintenance\MaintenanceMode;

/**
 * Maintenance mode: only administrators use the TPV. Cashiers get the maintenance
 * page (or 503 JSON under /api/), print agents 503 JSON; logging in stays open.
 */
final class MaintenanceListenerTest extends TestCase
{
    private const MESSAGE = 'El TPV está en mantenimiento. Vuelve a intentarlo en unos minutos.';

    private string $dir;

    /** @var list<string> controllers that ran */
    private array $ran = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/venpos-maintenance-listener-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    private function mode(bool $on): MaintenanceMode
    {
        $mode = new MaintenanceMode($this->dir . '/maintenance.json');
        $on ? $mode->enable('Admin') : $mode->disable();

        return $mode;
    }

    private function twig(): Environment
    {
        $twig = new Environment(new FilesystemLoader(\dirname(__DIR__, 3) . '/templates'));
        $twig->addGlobal('base_path', '/tpv');

        return $twig;
    }

    /**
     * @param array<string, mixed>|null $session null = a request without a session cookie (the agent API)
     */
    private function handle(bool $on, string $method, string $path, string $controller, ?array $session = null, ?Request &$request = null): Response
    {
        $listener = new MaintenanceListener($this->mode($on), fn (): Environment => $this->twig());
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::REQUEST, $listener->onRequest(...));
        $action = function () use ($controller): Response {
            $this->ran[] = $controller;

            return new JsonResponse(['data' => 'done']);
        };
        $resolver = new class($action) implements ControllerResolverInterface {
            public function __construct(private readonly \Closure $action)
            {
            }

            public function getController(Request $request): callable|false
            {
                return $this->action;
            }
        };
        $arguments = new class implements ArgumentResolverInterface {
            public function getArguments(Request $request, callable $controller, ?\ReflectionFunctionAbstract $reflector = null): array
            {
                return [];
            }
        };

        $storage = new MockArraySessionStorage();
        $sessionObject = new Session($storage);
        $cookies = [];
        if ($session !== null) {
            foreach ($session as $key => $value) {
                $sessionObject->set($key, $value);
            }
            $sessionObject->save();
            $cookies[$sessionObject->getName()] = $sessionObject->getId();
        }
        $request = Request::create($path, $method, [], $cookies, [], [], '{}');
        $request->attributes->set('_controller', $controller);
        $request->attributes->set(SecurityHeadersListener::NONCE_ATTRIBUTE, 'test-nonce');
        $request->setSession($sessionObject);

        return (new HttpKernel($dispatcher, $resolver, null, $arguments))->handle($request);
    }

    private function assertMaintenanceJson(Response $response): void
    {
        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['error' => self::MESSAGE, 'code' => 'maintenance'], json_decode((string) $response->getContent(), true));
        self::assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        self::assertSame('300', $response->headers->get('Retry-After'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testWhenOffEverythingPassesAsBefore(): void
    {
        $agent = $this->handle(false, 'POST', '/api/agent/v1/jobs/claim', 'VenPosTPV\Controller\Api\AgentApiController::claim');
        $page = $this->handle(false, 'GET', '/app/pos', 'VenPosTPV\Controller\App\PosController::index', ['user_id' => 7, 'role' => 'cashier']);

        self::assertSame(200, $agent->getStatusCode());
        self::assertSame(200, $page->getStatusCode());
        self::assertSame(['VenPosTPV\Controller\Api\AgentApiController::claim', 'VenPosTPV\Controller\App\PosController::index'], $this->ran);
    }

    public function testAnAdministratorKeepsUsingEverything(): void
    {
        $admin = ['user_id' => 1, 'role' => 'admin'];
        foreach ([['GET', '/app/pos', 'VenPosTPV\Controller\App\PosController::index'], ['POST', '/api/checkout', 'VenPosTPV\Controller\Api\CheckoutController::checkout'], ['PUT', '/api/settings/maintenance', 'VenPosTPV\Controller\Api\MaintenanceController::save']] as [$method, $path, $controller]) {
            self::assertSame(200, $this->handle(true, $method, $path, $controller, $admin)->getStatusCode(), $path);
        }
        self::assertCount(3, $this->ran);
    }

    public function testThePrintAgentGets503JsonAndNoSessionIsStarted(): void
    {
        $response = $this->handle(true, 'POST', '/api/agent/v1/jobs/claim', 'VenPosTPV\Controller\Api\AgentApiController::claim', null, $request);

        $this->assertMaintenanceJson($response);
        self::assertSame([], $this->ran);
        self::assertFalse($request->getSession()->isStarted(), 'a sessionless request never starts a session');
    }

    public function testACashierGetsTheMaintenancePageForTheTillAndJsonForTheApi(): void
    {
        $cashier = ['user_id' => 7, 'role' => 'cashier'];

        $page = $this->handle(true, 'GET', '/app/pos', 'VenPosTPV\Controller\App\PosController::index', $cashier);
        self::assertSame(503, $page->getStatusCode());
        self::assertStringContainsString('text/html', (string) $page->headers->get('Content-Type'));
        self::assertSame('300', $page->headers->get('Retry-After'));
        self::assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $html = (string) $page->getContent();
        self::assertStringContainsString('El TPV está en mantenimiento', $html);
        self::assertStringContainsString('href="/tpv/app/login"', $html);
        self::assertStringContainsString('<script nonce="test-nonce">', $html);
        self::assertStringNotContainsString('<script>', $html, 'every inline script carries the CSP nonce');

        $this->assertMaintenanceJson($this->handle(true, 'POST', '/api/checkout', 'VenPosTPV\Controller\Api\CheckoutController::checkout', $cashier));
        $this->assertMaintenanceJson($this->handle(true, 'GET', '/api/products', 'VenPosTPV\Controller\Api\ProductController::list', $cashier));
        self::assertSame([], $this->ran);
    }

    public function testTheMaintenancePageRetriesByItselfSoTheTillComesBackWhenMaintenanceEnds(): void
    {
        $html = (string) $this->handle(true, 'GET', '/app/pos', 'VenPosTPV\Controller\App\PosController::index', ['user_id' => 7, 'role' => 'cashier'])->getContent();

        // No URL: the browser reloads the address it asked for (the till), which the server
        // answers with the till again once maintenance is off. A meta tag needs no script (CSP).
        self::assertMatchesRegularExpression('#<meta http-equiv="refresh" content="60">#', $html);
        self::assertStringContainsString('lo vuelve a comprobar cada minuto', $html);
    }

    public function testAnonymousPagesGetTheMaintenancePage(): void
    {
        $download = $this->handle(true, 'GET', '/d/abc.def', 'VenPosTPV\Controller\App\DocumentDownloadController::download');

        self::assertSame(503, $download->getStatusCode());
        self::assertStringContainsString('El TPV está en mantenimiento', (string) $download->getContent());
    }

    public function testOnlyTheExactAdminRolePasses(): void
    {
        foreach (['ADMIN', 'Admin', 'admin ', ''] as $role) {
            $response = $this->handle(true, 'GET', '/api/products', 'VenPosTPV\Controller\Api\ProductController::list', ['user_id' => 1, 'role' => $role]);
            $this->assertSame(503, $response->getStatusCode(), sprintf('role "%s"', $role));
        }
    }

    public function testEveryAllowedControllerStillExists(): void
    {
        // A renamed controller would silently close the way in for administrators.
        foreach (MaintenanceListener::ALLOWED as $controller) {
            [$class, $method] = explode('::', $controller);
            $this->assertTrue(method_exists($class, $method), $controller);
        }
    }

    public function testLoggingInAndTheHealthCheckStayOpen(): void
    {
        $open = [
            ['GET', '/api/health', 'VenPosTPV\Controller\Api\HealthController::index'],
            ['GET', '/app/login', 'VenPosTPV\Controller\App\LoginController::index'],
            ['GET', '/sso', 'VenPosTPV\Controller\App\SsoController::index'],
            ['POST', '/api/auth/login', 'VenPosTPV\Controller\Api\AuthController::login'],
            ['POST', '/api/auth/logout', 'VenPosTPV\Controller\Api\AuthController::logout'],
            ['POST', '/api/auth/employee-lookup', 'VenPosTPV\Controller\Api\AuthController::employeeLookup'],
        ];
        foreach ($open as [$method, $path, $controller]) {
            self::assertSame(200, $this->handle(true, $method, $path, $controller)->getStatusCode(), $path);
            self::assertSame(200, $this->handle(true, $method, $path, $controller, ['user_id' => 7, 'role' => 'cashier'])->getStatusCode(), $path);
        }
        self::assertCount(12, $this->ran);
    }
}
