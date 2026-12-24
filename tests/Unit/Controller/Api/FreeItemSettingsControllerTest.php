<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\Controller\Api;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use VenPosTPV\Controller\Api\FreeItemSettingsController;
use VenPosTPV\Service\Checkout\FreeItemSettings;
use VenPosTPV\Service\Checkout\FreeItemSettingsStore;
use VenPosTPV\Service\Checkout\FreeItemSetupService;
use VenPosTPV\Tests\Support\SessionRequest;

/** Ajustes → Tienda → «Artículo libre»: only an administrator reads or changes it. */
final class FreeItemSettingsControllerTest extends TestCase
{
    private const ADMIN = ['user_id' => 1, 'role' => 'admin'];

    public function testOnlyAnAdministratorReadsOrSaves(): void
    {
        $store = $this->createMock(FreeItemSettingsStore::class);
        $store->expects($this->never())->method('save');
        $controller = new FreeItemSettingsController($store, $this->createMock(FreeItemSetupService::class));

        foreach ([[[], Response::HTTP_UNAUTHORIZED], [['user_id' => 5, 'role' => 'cashier'], Response::HTTP_FORBIDDEN]] as [$session, $status]) {
            self::assertSame($status, $controller->show(SessionRequest::json([], $session))->getStatusCode());
            self::assertSame($status, $controller->save(SessionRequest::json(['enabled' => false], $session))->getStatusCode());
        }
    }

    public function testItAnswersTheSettingsTheRatesOnOfferAndTheOnesStillWithoutProduct(): void
    {
        $store = $this->createMock(FreeItemSettingsStore::class);
        $store->method('load')->willReturn(new FreeItemSettings(true, 'admin', 50.0, [21.0, 4.0]));
        $setup = $this->createMock(FreeItemSetupService::class);
        $setup->method('pendingRates')->willReturn([4.0]);

        $answer = (new FreeItemSettingsController($store, $setup))->show(SessionRequest::json([], self::ADMIN));

        self::assertSame(Response::HTTP_OK, $answer->getStatusCode());
        self::assertEquals(['data' => ['enabled' => true, 'role' => 'admin', 'max_price' => 50, 'vat_rates' => [21, 4],
            'available_rates' => [21, 10, 4], 'pending_rates' => [4]]], json_decode((string) $answer->getContent(), true));
    }

    public function testAnAdministratorSavesAndARefusedChoiceSaysWhy(): void
    {
        $body = ['enabled' => true, 'role' => 'all', 'max_price' => 20, 'vat_rates' => [21]];
        $store = $this->createMock(FreeItemSettingsStore::class);
        $store->method('load')->willReturn(new FreeItemSettings(true, 'all', 20.0, [21.0]));
        $store->expects($this->exactly(2))->method('save')->willReturnCallback(static function (mixed $sent) use ($body): void {
            if ($sent !== $body) {
                throw new \DomainException('Deja al menos un tipo de IVA');
            }
        });
        $controller = new FreeItemSettingsController($store, $this->createMock(FreeItemSetupService::class));

        $ok = $controller->save(SessionRequest::json($body, self::ADMIN));
        self::assertSame(Response::HTTP_OK, $ok->getStatusCode());
        self::assertEquals(20, json_decode((string) $ok->getContent(), true)['data']['max_price']);

        $bad = $controller->save(SessionRequest::json(['vat_rates' => []] + $body, self::ADMIN));
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $bad->getStatusCode());
        self::assertSame('Deja al menos un tipo de IVA', json_decode((string) $bad->getContent(), true)['error']);
    }
}
