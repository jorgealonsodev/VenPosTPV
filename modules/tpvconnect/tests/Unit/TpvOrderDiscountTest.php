<?php
/**
 * Copyright (c) VenPosTPV. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace Tests\Unit\Module\TpvConnect;

use PHPUnit\Framework\TestCase;
use TpvOrderDiscount;

/** The discount typed at the till becomes a cart rule of that order only (0.11.0). */
final class TpvOrderDiscountTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/classes/TpvOrderDiscount.php';
    }

    protected function setUp(): void
    {
        \CouponTestState::reset();
        \PrestaShopLogger::$logs = [];
    }

    /** One product of 100,00 €. */
    private function cart(): \Cart
    {
        $cart = new \Cart();
        $cart->id_customer = 42;
        $cart->id_currency = 1;
        $cart->updateQty(1, 1);

        return $cart;
    }

    public function test_the_order_total_is_what_the_customer_paid(): void
    {
        $cart = $this->cart();
        (new TpvOrderDiscount())->applyTo($cart, ['discount_amount' => 12.34]);

        self::assertSame(87.66, $cart->getOrderTotal(true, \Cart::BOTH));
        self::assertSame(100.0, $cart->getOrderTotal(true, \Cart::ONLY_PRODUCTS), 'the lines keep their price');
        self::assertCount(1, $cart->cartRules);
        self::assertSame([], \PrestaShopLogger::$logs);
    }

    public function test_the_rule_is_only_for_this_order(): void
    {
        (new TpvOrderDiscount())->applyTo($this->cart(), ['discount_amount' => 12.34]);

        $rule = \CartRule::$added[0];
        self::assertSame([1 => 'Descuento TPV', 2 => 'Descuento TPV'], $rule->name);
        self::assertMatchesRegularExpression('/^TPV-[0-9A-F]{16}$/', $rule->code, 'a rule without code applies itself to every cart');
        self::assertSame([42, 1, 1, false, false], [$rule->id_customer, $rule->quantity, $rule->quantity_per_user, $rule->partial_use, $rule->highlight]);
        self::assertSame([12.34, true, 1, 0.0], [$rule->reduction_amount, $rule->reduction_tax, $rule->reduction_currency, $rule->reduction_percent]);
        self::assertEqualsWithDelta(time() + 3600, strtotime($rule->date_to), 5);
    }

    public function test_a_ticket_discounted_completely_is_a_hundred_percent(): void
    {
        $cart = $this->cart();
        (new TpvOrderDiscount())->applyTo($cart, ['discount_amount' => 100.0]);

        self::assertSame(0.0, (float) $cart->getOrderTotal(true, \Cart::BOTH));
        self::assertSame([100.0, 0.0], [(float) \CartRule::$added[0]->reduction_percent, \CartRule::$added[0]->reduction_amount]);
    }

    public function test_a_discount_larger_than_the_shops_total_never_leaves_the_order_at_zero(): void
    {
        // The shop's price fell after the sale: 110,00 with 100,06 off, 9,94 charged.
        $cart = $this->cart();
        (new TpvOrderDiscount())->applyTo($cart, ['discount_amount' => 100.06]);
        self::assertSame([100.0, []], [$cart->getOrderTotal(true, \Cart::BOTH), $cart->cartRules]);
        self::assertCount(1, \PrestaShopLogger::$logs);

        // A ticket paid 0,00 whose total the shop rounds some cents lower is still free.
        $cart = $this->cart();
        (new TpvOrderDiscount())->applyTo($cart, ['discount_amount' => 100.05]);
        self::assertSame(0.0, (float) $cart->getOrderTotal(true, \Cart::BOTH));
        self::assertCount(1, \PrestaShopLogger::$logs);
    }

    public function test_an_order_without_discount_creates_no_rule(): void
    {
        foreach ([[], ['discount_amount' => 0], ['discount_amount' => 0.004]] as $data) {
            $cart = $this->cart();
            (new TpvOrderDiscount())->applyTo($cart, $data);
            self::assertSame([], $cart->cartRules);
        }
        self::assertSame([], \CartRule::$added);
    }

    public function test_a_discount_prestashop_cannot_apply_leaves_the_full_price_and_no_rule(): void
    {
        $break = [
            'the shop works out another total' => static function (): void { \CouponTestState::$payableAdjustment = 0.01; \CouponTestState::$adjustOnlyWithRules = true; },
            'the total without VAT is negative' => static function (): void { \CouponTestState::$netTotal = -0.01; },
            'another module rejects the rule' => static function (): void { \CartRule::$moduleRejects = 'not allowed'; },
            'the rule is stored only in part' => static function (): void { \CartRule::$addDies = true; },
            'the rule cannot be created' => static function (): void { \CartRule::$addFails = true; },
        ];
        foreach ($break as $case => $apply) {
            $this->setUp();
            $apply();
            $cart = $this->cart();
            (new TpvOrderDiscount())->applyTo($cart, ['discount_amount' => 12.34]);

            self::assertSame(100.0, $cart->getOrderTotal(true, \Cart::BOTH), $case);
            self::assertSame([[], []], [$cart->cartRules, \CouponTestState::$rules], $case);
            self::assertCount(1, \PrestaShopLogger::$logs, $case);
            self::assertStringContainsString('12.34', \PrestaShopLogger::$logs[0]['message'], $case);
        }
    }

    public function test_discard_deletes_the_rule_of_an_order_that_was_not_created(): void
    {
        $discount = new TpvOrderDiscount();
        $discount->discard();
        $discount->applyTo($this->cart(), ['discount_amount' => 5]);
        self::assertCount(1, \CouponTestState::$rules);
        $discount->discard();
        self::assertSame([], \CouponTestState::$rules);
    }

    public function test_request_validation(): void
    {
        foreach ([[], ['discount_amount' => 0], ['discount_amount' => 5], ['discount_amount' => 5.5], ['discount_amount' => 0, 'coupon' => []]] as $valid) {
            self::assertSame([], TpvOrderDiscount::validateRequest($valid));
        }
        foreach (['5', null, -0.01, INF, NAN, true, []] as $invalid) {
            self::assertArrayHasKey('discount_amount', TpvOrderDiscount::validateRequest(['discount_amount' => $invalid]));
        }
        self::assertArrayHasKey('discount_amount', TpvOrderDiscount::validateRequest(['discount_amount' => 5, 'coupon' => []]));
    }
}
