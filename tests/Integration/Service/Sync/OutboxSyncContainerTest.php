<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Integration\Service\Sync;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use VenPosTPV\Kernel;
use VenPosTPV\Service\Refund\PsOrderLookupClient;
use VenPosTPV\Service\Sync\OutboxSync;

/**
 * The clients of OutboxSync are optional arguments: one the container does not give
 * it leaves its uploads waiting for ever, and no test that builds it by hand notices.
 */
final class OutboxSyncContainerTest extends TestCase
{
    private const ENV = [
        'APP_SECRET' => 'test_secret_for_phpunit_32_chars_min', 'TPV_BASE_PATH' => '', 'TPV_URL' => 'https://tpv.tutienda.com',
        'TPV_DB_HOST' => '127.0.0.1', 'TPV_DB_PORT' => '3306', 'TPV_DB_NAME' => 'none', 'TPV_DB_USER' => 'none', 'TPV_DB_PASSWORD' => 'none',
        'PS_SHOP_URL' => 'https://tienda.invalid', 'PS_API_KEY' => 'none', 'SSO_SHARED_SECRET' => 'none', 'MESSENGER_TRANSPORT_DSN' => 'sync://',
    ];

    private string $dir = '';

    /** @var array<string, mixed> */
    private array $env = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/outbox-container-' . bin2hex(random_bytes(6));
        $this->env = $_ENV;
        $_ENV += self::ENV;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->env;
        (new Filesystem())->remove($this->dir);
    }

    public function testTheContainerGivesTheOutboxTheClientThatReadsTheOrdersOfTheShop(): void
    {
        $kernel = new class ($this->dir) extends Kernel implements CompilerPassInterface {
            public function __construct(private readonly string $dir)
            {
                parent::__construct('test', false);
            }

            public function getCacheDir(): string
            {
                return $this->dir . '/cache';
            }

            public function process(ContainerBuilder $container): void
            {
                $container->getDefinition(OutboxSync::class)->setPublic(true);
            }
        };
        $kernel->boot();
        try {
            $sync = $kernel->getContainer()->get(OutboxSync::class);
            $this->assertInstanceOf(PsOrderLookupClient::class, (new \ReflectionProperty(OutboxSync::class, 'orderLookupClient'))->getValue($sync));
        } finally {
            $kernel->shutdown();
        }
    }
}
