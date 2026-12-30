<?php
/**
 * Copyright (c) VenPosTPV. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The discount the cashier typed on a TPV sale (per product or on the whole
 * ticket), sent as `discount_amount`: euros with VAT off the products' total.
 *
 * It becomes a cart rule of that order only, as PrestaShop's back office does with
 * a discount added by hand: the lines keep their price, the order shows the
 * discount and its total is what the customer paid. The rule belongs to the
 * order's customer, works once, has a random code (never applied by itself) and
 * expires within the hour. It stays in the shop, because editing the order in the
 * back office recalculates it from its rules.
 *
 * The sale is already charged, so a discount PrestaShop cannot apply never stops
 * the order: it is created at full price and the shop's log says so.
 */
class TpvOrderDiscount
{
    private const NAME = 'Descuento TPV';
    private const MONEY_EPSILON = 0.005;
    /** Cents the shop may round a completely discounted ticket below the till's total. */
    private const ROUNDING = 0.05;

    private ?CartRule $rule = null;

    /**
     * @param array<string, mixed> $data the order request
     *
     * @return array<string, string> field errors, empty when valid
     */
    public static function validateRequest(array $data): array
    {
        if (!array_key_exists('discount_amount', $data)) {
            return [];
        }
        $amount = $data['discount_amount'];
        if (!(is_int($amount) || is_float($amount)) || !is_finite((float) $amount) || (float) $amount < 0) {
            return ['discount_amount' => 'Must be a number >= 0'];
        }

        return array_key_exists('coupon', $data) && (float) $amount > 0
            ? ['discount_amount' => 'Cannot be combined with a coupon']
            : [];
    }

    /**
     * Applies the discount to a cart whose products are already in it.
     *
     * @param array<string, mixed> $data
     */
    public function applyTo(Cart $cart, array $data): void
    {
        $amount = round((float) ($data['discount_amount'] ?? 0), 2);
        if ($amount <= 0) {
            return;
        }
        try {
            $before = self::total($cart);
            if ($amount > $before + self::ROUNDING + self::MONEY_EPSILON) {
                // The shop's prices fell after the sale: 100 % would leave a paid order at 0.
                throw new RuntimeException(sprintf('it is more than the total of %.2f in the shop', $before));
            }
            // Kept before add(): a rule PrestaShop stored only in part is deleted too.
            $this->rule = $this->newRule($cart, $amount, $before);
            if (!$this->rule->add()) {
                throw new RuntimeException('it could not be created');
            }
            if (!$cart->addCartRule((int) $this->rule->id)) {
                throw new RuntimeException('the cart refused it');
            }
            $after = self::total($cart);
            $expected = max(0.0, round($before - $amount, 2));
            if (abs($after - $expected) > self::MONEY_EPSILON) {
                throw new RuntimeException(sprintf('the total would be %.2f instead of %.2f', $after, $expected));
            }
            if (round((float) $cart->getOrderTotal(false, Cart::BOTH, null, null, false), 2) < 0) {
                // Order refuses a negative amount in the middle of the payment.
                throw new RuntimeException('the total without VAT would be negative');
            }
            // validateOrder makes this check too, and answers a rejected rule (another
            // module can reject it) with a redirect that ends the request without order.
            $context = Context::getContext();
            $context->cart = $cart;
            $context->customer = new Customer((int) $cart->id_customer);
            $error = $this->rule->checkValidity($context, true, true);
            if ($error) {
                throw new RuntimeException('PrestaShop rejects it: ' . (is_string($error) ? $error : 'not valid'));
            }
        } catch (Throwable $e) {
            $this->discard($cart);
            PrestaShopLogger::addLog(sprintf('TPV Connect: the discount of %.2f could not be applied to cart %d, its order keeps the full price (%s)', $amount, (int) $cart->id, $e->getMessage()), 2);
        }
    }

    /** The order was not created: its rule must not stay behind. */
    public function discard(?Cart $cart = null): void
    {
        $rule = $this->rule;
        $this->rule = null;
        if ($rule === null || (int) $rule->id < 1) {
            return;
        }
        try {
            $cart?->removeCartRule((int) $rule->id);
            $rule->delete();
        } catch (Throwable $e) {
            PrestaShopLogger::addLog(sprintf('TPV Connect: the unused discount %d stays until it expires (%s)', (int) $rule->id, get_class($e)), 2);
        }
    }

    private function newRule(Cart $cart, float $amount, float $total): CartRule
    {
        $rule = new CartRule();
        $rule->name = array_fill_keys(array_map('intval', Language::getIDs(false)), self::NAME);
        $rule->code = 'TPV-' . strtoupper(bin2hex(random_bytes(8)));
        $rule->id_customer = (int) $cart->id_customer;
        $rule->date_from = date('Y-m-d H:i:s', time() - 3600);
        $rule->date_to = date('Y-m-d H:i:s', time() + 3600);
        $rule->quantity = 1;
        $rule->quantity_per_user = 1;
        $rule->partial_use = false;
        $rule->highlight = false;
        $rule->active = true;
        if ($amount >= $total) {
            // As an amount, rounding may leave the total without VAT at -0.01.
            $rule->reduction_percent = 100;
        } else {
            $rule->reduction_amount = $amount;
            $rule->reduction_tax = true;
            $rule->reduction_currency = (int) $cart->id_currency;
        }

        return $rule;
    }

    private static function total(Cart $cart): float
    {
        return round((float) $cart->getOrderTotal(true, Cart::BOTH, null, null, false), 2);
    }
}
