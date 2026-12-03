<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\Controller\Api;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use VenPosTPV\Controller\Api\MaintenanceController;
use VenPosTPV\Service\Maintenance\MaintenanceMode;
use VenPosTPV\Tests\Support\SessionRequest;

/** Ajustes → Acerca de → «Modo mantenimiento»: anyone signed in reads it, only an admin changes it. */
final class MaintenanceControllerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/venpos-maintenance-ctl-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    private function controller(): MaintenanceController
    {
        return new MaintenanceController(new MaintenanceMode($this->dir . '/maintenance.json', static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-03T10:00:00+01:00')));
    }

    /** @return array<string, mixed> */
    private static function body(Response $response): array
    {
        return json_decode((string) $response->getContent(), true);
    }

    public function testWithoutASessionItIs401(): void
    {
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->controller()->show(SessionRequest::json([], []))->getStatusCode());
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->controller()->save(SessionRequest::json(['enabled' => true], []))->getStatusCode());
        self::assertFileDoesNotExist($this->dir . '/maintenance.json');
    }

    public function testACashierReadsItButCannotChangeIt(): void
    {
        $cashier = ['user_id' => 5, 'role' => 'cashier'];

        $read = $this->controller()->show(SessionRequest::json([], $cashier));
        self::assertSame(200, $read->getStatusCode());
        self::assertSame(['data' => ['enabled' => false, 'since' => null]], self::body($read));

        $refused = $this->controller()->save(SessionRequest::json(['enabled' => true], $cashier));
        self::assertSame(Response::HTTP_FORBIDDEN, $refused->getStatusCode());
        self::assertSame('Acceso denegado — solo administradores', self::body($refused)['error']);
        self::assertFileDoesNotExist($this->dir . '/maintenance.json');
    }

    public function testAnAdminTurnsItOnAndOff(): void
    {
        $admin = ['user_id' => 1, 'role' => 'admin', 'cashier_name' => 'Admin'];

        $on = $this->controller()->save(SessionRequest::json(['enabled' => true], $admin));
        self::assertSame(200, $on->getStatusCode());
        self::assertSame(['data' => ['enabled' => true, 'since' => '2026-12-03T10:00:00+01:00']], self::body($on));
        self::assertSame(['since' => '2026-12-03T10:00:00+01:00', 'by' => 'Admin'], json_decode((string) file_get_contents($this->dir . '/maintenance.json'), true));
        self::assertSame(['data' => ['enabled' => true, 'since' => '2026-12-03T10:00:00+01:00']], self::body($this->controller()->show(SessionRequest::json([], $admin))));

        $off = $this->controller()->save(SessionRequest::json(['enabled' => false], $admin));
        self::assertSame(['data' => ['enabled' => false, 'since' => null]], self::body($off));
        self::assertFileDoesNotExist($this->dir . '/maintenance.json');
    }

    public function testABodyWithoutABooleanIs422(): void
    {
        $admin = ['user_id' => 1, 'role' => 'admin'];
        foreach ([[], ['enabled' => 'yes'], ['enabled' => 1]] as $body) {
            $response = $this->controller()->save(SessionRequest::json($body, $admin));
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), json_encode($body));
            self::assertSame('enabled debe ser true o false', self::body($response)['error']);
        }
        self::assertFileDoesNotExist($this->dir . '/maintenance.json');
    }
}
