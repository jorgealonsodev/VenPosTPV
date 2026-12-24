<?php
/**
 * Copyright (c) VenPosTPV. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace Tests\Unit\Module\TpvConnect;

use CouponCheckout;
use CouponCheckoutException;
use FreeItemOrderLines;
use PHPUnit\Framework\TestCase;

/** Per-cart prices that the fake carts of bootstrap.php really use, with 21 % VAT. */
final class CartPriceGateway implements \FreeItemOrderGateway
{
    /** @var list<string> */
    public array $renamed = [];
    public ?\Throwable $renameFails = null;
    public ?\RuntimeException $deleteFails = null;
    public bool $priceFails = false;

    public function addCartPrice(int $idCart, int $idProduct, int $idProductAttribute, float $netPrice): void
    {
        $key = $idProduct . '-' . $idProductAttribute;
        if (isset(\CouponTestState::$cartPrices[$idCart][$key])) {
            throw new \RuntimeException('Duplicate entry');
        }
        \CouponTestState::$cartPrices[$idCart][$key] = round($netPrice * 1.21, 2);
        if ($this->priceFails) {
            throw new \RuntimeException('price failure');
        }
    }

    public function flushPriceCache(): void
    {
    }

    public function renameOrderLine(int $idOrder, int $idProduct, int $idProductAttribute, string $name): void
    {
        if ($this->renameFails !== null) {
            throw $this->renameFails;
        }
        $this->renamed[] = "$idOrder/$idProduct-$idProductAttribute=$name";
    }

    public function deleteCartPrices(int $idCart): void
    {
        if ($this->deleteFails !== null) {
            throw $this->deleteFails;
        }
        unset(\CouponTestState::$cartPrices[$idCart]);
    }

    public function deleteExpiredCartPrices(array $productIds): void
    {
    }
}

/**
 * Coupons on carts with free items (docs/prd/articulo-libre.md, A9).
 */
final class FreeItemCouponTest extends TestCase
{
    private const SECRET = 'coupon-test-secret-which-is-at-least-32-bytes';
    private const CATALOG = ['21.00' => ['id_product' => 30, 'slots' => [1 => 301, 2 => 302]]];

    private CartPriceGateway $gateway;

    protected function setUp(): void
    {
        \CouponTestState::reset();
        \PrestaShopLogger::$logs = [];
        // The guard price a hidden product has outside this request's cart.
        \CouponTestState::$productPrices = [1 => 100.0, 30 => 120998.79];
        \CouponTestState::$rules['SAVE10'] = ['id' => 7, 'reduction' => 10.0, 'active' => true, 'quantity' => 1, 'date_from' => '2000-01-01 00:00:00', 'date_to' => '2030-01-01 00:00:00'];
        $this->gateway = new CartPriceGateway();
    }

    private function checkout(): CouponCheckout
    {
        return new CouponCheckout(self::SECRET, \Context::getContext(), new FreeItemOrderLines($this->gateway, self::CATALOG));
    }

    private static function free(array $override = []): array
    {
        return $override + ['free_item' => true, 'id_product' => 30, 'id_product_attribute' => 301, 'quantity' => 2, 'price' => 20.0, 'vat_rate' => 21, 'concept' => 'Arreglo'];
    }

    private static function catalog(): array
    {
        return ['id_product' => 1, 'id_product_attribute' => 0, 'quantity' => 1, 'price' => 100.0];
    }

    private static function preview(array $products): array
    {
        return ['operation' => 'coupon_preview', 'coupon_code' => 'SAVE10', 'id_customer' => 1, 'id_currency' => 1, 'id_shop' => 1, 'payment_method' => 'TPV', 'products' => $products];
    }

    private static function order(array $preview, array $products): array
    {
        return ['id_customer' => 1, 'id_currency' => 1, 'id_shop' => 1, 'payment_method' => 'TPV', 'products' => $products, 'coupon' => [
            'code' => 'SAVE10', 'preview_cart_id' => $preview['cart_id'], 'quote' => $preview['quote'], 'expected_total_paid' => $preview['total_paid'],
        ]];
    }

    private static function quote(array $preview): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', $preview['quote'])[0], '-_', '+/')), true);
    }

    /** @return \Closure(\Cart, float): array{order_id: int, reference: string} */
    private static function validateOrder(): \Closure
    {
        return static function (\Cart $cart, float $total): array {
            ++\CouponTestState::$ordersCreated;
            \Order::record($cart->id, 55, $total, 'ORD55', [['id_cart_rule' => 7, 'value' => 10.0]], $total + 10.0);

            return ['order_id' => 55, 'reference' => 'ORD55'];
        };
    }

    public function test_a_preview_prices_the_free_line_and_leaves_no_price_behind(): void
    {
        $preview = $this->checkout()->preview(self::preview([self::free()]));

        self::assertSame([40.0, 10.0, 30.0], [$preview['before_discount_total'], $preview['discount_amount'], $preview['total_paid']]);
        self::assertSame([], \CouponTestState::$cartPrices, 'the preview cart must not keep a sellable price of the hidden product');
    }

    public function test_the_quote_says_what_each_line_pays(): void
    {
        $preview = $this->checkout()->preview(self::preview([self::free(['price' => 50.0]), self::catalog()]));

        self::assertEquals([
            ['id_product' => 30, 'id_product_attribute' => 301, 'quantity' => 2, 'paid' => 95.0],
            ['id_product' => 1, 'id_product_attribute' => 0, 'quantity' => 1, 'paid' => 95.0],
        ], self::quote($preview)['lines']);
    }

    public function test_a_coupon_for_a_catalog_product_takes_nothing_off_the_free_line(): void
    {
        \CouponTestState::$rules['SAVE10']['product'] = 1;
        $lines = self::quote($this->checkout()->preview(self::preview([self::free(), self::catalog()])))['lines'];

        self::assertEquals([40.0, 90.0], array_column($lines, 'paid'));
    }

    public function test_a_catalog_quote_has_no_new_field(): void
    {
        $quote = self::quote($this->checkout()->preview(self::preview([self::catalog()])));

        self::assertArrayNotHasKey('lines', $quote);
        self::assertArrayNotHasKey('free_items', $quote);
    }

    public function test_the_prices_go_when_the_preview_is_refused_or_the_price_cannot_be_stored(): void
    {
        \CouponTestState::$rules['SAVE10']['quantity'] = 0;
        try {
            $this->checkout()->preview(self::preview([self::free()]));
            self::fail('Expected a refusal');
        } catch (CouponCheckoutException) {
        }
        self::assertSame([], \CouponTestState::$cartPrices);

        $this->gateway->priceFails = true;
        try {
            $this->checkout()->preview(self::preview([self::free()]));
            self::fail('Expected a failure');
        } catch (\RuntimeException $e) {
            self::assertSame('price failure', $e->getMessage());
        }
        self::assertSame([], \CouponTestState::$cartPrices);
    }

    public function test_redeeming_prices_the_cart_again_names_the_line_and_removes_the_price(): void
    {
        $products = [self::free(), self::catalog()];
        $preview = $this->checkout()->preview(self::preview($products));
        // A request that died left its price: the retry must not fail on it.
        \CouponTestState::$cartPrices[$preview['cart_id']]['30-301'] = 20.0;
        $pricesDuringOrder = null;
        $create = self::validateOrder();

        $result = $this->checkout()->redeem(self::order($preview, $products), static function (\Cart $cart, float $total) use (&$pricesDuringOrder, $create): array {
            $pricesDuringOrder = \CouponTestState::$cartPrices[$cart->id] ?? null;

            return $create($cart, $total);
        });

        self::assertSame(['order_id' => 55, 'reference' => 'ORD55', 'total_paid' => 130.0], $result);
        self::assertSame(['30-301' => 20.0], $pricesDuringOrder);
        self::assertSame(['55/30-301=Arreglo'], $this->gateway->renamed);
        self::assertSame([], \CouponTestState::$cartPrices);
    }

    public function test_the_price_goes_and_nothing_is_named_when_the_order_fails(): void
    {
        $products = [self::free()];
        $preview = $this->checkout()->preview(self::preview($products));
        try {
            $this->checkout()->redeem(self::order($preview, $products), static fn (): array => throw new \RuntimeException('native failure'));
            self::fail('Expected native failure');
        } catch (\RuntimeException $e) {
            self::assertSame('native failure', $e->getMessage());
        }

        self::assertSame([], \CouponTestState::$cartPrices);
        self::assertSame([], $this->gateway->renamed);
        self::assertSame(1, \CouponTestState::$rules['SAVE10']['quantity']);
    }

    public function test_a_replayed_coupon_order_that_was_not_named_takes_its_concept(): void
    {
        $products = [self::free()];
        $preview = $this->checkout()->preview(self::preview($products));
        // validateOrder finished and the request died before naming the line.
        self::validateOrder()(\CouponTestState::$carts[$preview['cart_id']], 30.0);
        \CouponTestState::$rules['SAVE10']['quantity'] = 0;
        $never = static fn (): array => self::fail('Must not create a second order');

        $first = $this->checkout()->redeem(self::order($preview, $products), $never);
        $second = $this->checkout()->redeem(self::order($preview, $products), $never);

        self::assertSame($first, $second);
        self::assertSame(['55/30-301=Arreglo', '55/30-301=Arreglo'], $this->gateway->renamed);
        self::assertSame([], \CouponTestState::$cartPrices);
        self::assertSame(1, \CouponTestState::$ordersCreated);
    }

    public function test_a_line_that_cannot_be_named_does_not_hide_the_order_that_spent_the_coupon(): void
    {
        $products = [self::free()];
        $preview = $this->checkout()->preview(self::preview($products));
        $this->gateway->renameFails = new \RuntimeException('database gone');

        self::assertSame(55, $this->checkout()->redeem(self::order($preview, $products), self::validateOrder())['order_id']);
        self::assertStringContainsString('55', \PrestaShopLogger::$logs[0]['message']);
    }

    public function test_a_price_that_cannot_be_deleted_hides_neither_the_answer_nor_the_locks(): void
    {
        $products = [self::free()];
        $preview = $this->checkout()->preview(self::preview($products));
        \CouponTestState::$lockQueries = [];
        $create = function (\Cart $cart, float $total): array {
            // Only the clean-up at the end fails: the one before pricing must still stop the sale.
            $this->gateway->deleteFails = new \RuntimeException('database gone');

            return self::validateOrder()($cart, $total);
        };

        self::assertSame(55, $this->checkout()->redeem(self::order($preview, $products), $create)['order_id']);

        $names = static fn (string $operation): array => array_column(array_filter(\CouponTestState::$lockQueries, static fn (array $q): bool => $q['operation'] === $operation), 'name');
        self::assertCount(2, $names('GET_LOCK'));
        self::assertSame($names('GET_LOCK'), array_reverse($names('RELEASE_LOCK')));
        self::assertStringContainsString('price', \PrestaShopLogger::$logs[0]['message']);
    }

    public function test_releasing_a_cart_never_throws_so_every_caller_can_do_it_in_a_finally(): void
    {
        $lines = new \FreeItemOrderLines($this->gateway, \FreeItemCatalog::load());
        $lines->repriceCart(9, [self::free()]);
        $this->gateway->deleteFails = new \RuntimeException('database gone');

        $lines->releaseCart();
        $lines->releaseCart();

        self::assertCount(1, \PrestaShopLogger::$logs);
    }

    public function test_a_price_or_rate_other_than_the_quoted_one_is_refused_before_any_order(): void
    {
        $products = [self::free(['quantity' => 1, 'price' => 30.0]), self::free(['id_product_attribute' => 302, 'quantity' => 1, 'price' => 40.0])];
        $preview = $this->checkout()->preview(self::preview($products));
        $swapped = $products;
        [$swapped[0]['price'], $swapped[1]['price']] = [40.0, 30.0];
        $otherRate = $products;
        $otherRate[0]['vat_rate'] = 10;

        foreach ([$swapped, $otherRate] as $changed) {
            try {
                $this->checkout()->redeem(self::order($preview, $changed), static fn (): array => self::fail('Must not create an order'));
                self::fail('Expected a refusal');
            } catch (CouponCheckoutException $e) {
                self::assertSame('Coupon quote does not match this order', $e->getMessage());
            }
        }
    }
}
