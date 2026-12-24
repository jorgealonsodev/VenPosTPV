# TPV Connect native coupon contract

`POST /module/tpvconnect/orders` remains HMAC-authenticated. Authentication is checked before a preview creates its PrestaShop cart or address. Coupon codes and quote tokens are request-body values only; the module does not log either value or put either in a URL.

## Preview

Send the normal order cart fields plus:

```json
{
  "operation": "coupon_preview",
  "id_customer": 12,
  "id_currency": 1,
  "id_shop": 1,
  "payment_method": "TPV Connect",
  "products": [{"id_product": 34, "id_product_attribute": 0, "quantity": 1}],
  "coupon_code": "SAVE10"
}
```

A successful preview is HTTP 200:

```json
{
  "operation": "coupon_preview",
  "cart_id": 123,
  "before_discount_total": 25.00,
  "discount_amount": 10.00,
  "total_paid": 15.00,
  "coupon": {"code": "SAVE10", "expires_at": "2026-12-31 23:59:59"},
  "quote": "base64url-payload.hmac-sha256"
}
```

Amounts are the native PrestaShop order-total currency amounts, rounded to two decimal places. The signed quote binds cart ID, customer, shop, currency, requested product quantities, native cart-rule ID/code/expiry, and all displayed amounts. It expires after five minutes. Preview uses native `CartRule::checkValidity($context, false, true)` and `Cart::addCartRule()`, but never calls `validateOrder`; it therefore does not consume the rule quantity or create an order.

### Coupons refused at the preview (0.10.0)

Besides the coupons PrestaShop itself rejects, the preview answers `422` and spends nothing for:

| `details` | When | What the cashier reads |
|---|---|---|
| `Coupon discounts nothing on this order` | The total does not change, for example a coupon for a product that is not in the ticket | «Este cupón no descuenta nada en esta venta: puede ser solo para productos que no están en el ticket. No se ha gastado; puedes cobrar sin él.» |
| `Coupon adds a gift product` | The rule puts its gift in the cart, also when it has a discount too: the ticket does not have that product | «Este cupón regala un producto y no se puede usar en el TPV. No se ha gastado; puedes cobrar sin él.» |
| `Coupon leaves a negative order total` | The coupon pays the whole ticket and PrestaShop's total without VAT is left at -0.01, an order it refuses to save (rare: about 0.4 % of the tickets a voucher pays in full, with vouchers with or without VAT) | «La tienda no puede cuadrar el IVA de esta venta si el vale la paga entera. No se ha gastado; reparte los artículos en dos tickets o cobra sin él.» |

A free shipping coupon is still accepted without a discount, also when it has another discount that does not apply here. Its quote carries `free_shipping: true`, which no other quote has; PrestaShop leaves a rule worth nothing out of the order and does not spend it. The TPV refuses any other preview with a zero discount, so it also covers module 0.9.0, which accepts them (there a free shipping coupon is refused as well, because that quote does not say it).

### Free item lines (0.10.0)

`products` may hold free item lines (`free_item`, `concept`, `vat_rate`, `price` with VAT, and the generic `id_product` and slot combination), in the preview and in the order. Module 0.7.0 to 0.9.0 answers `422` with `details.coupon: "A coupon cannot be used with a free item"` before it creates anything, and the TPV shows «No se puede usar un cupón con un artículo libre».

The quote of such a cart has two more fields, absent from every other quote:

- `free_items`: product, slot, price and VAT rate of each free line. An order with other values is refused.
- `lines`: `{id_product, id_product_attribute, quantity, paid}` per cart line, what it pays with VAT after PrestaShop's cart rules. The TPV books each line with it, and refuses the preview when it is missing.

The per-cart price of a free item is set and deleted inside each request, preview and order. Between them, and in an abandoned preview, the hidden product has its guard price. A request that dies leaves a price that PrestaShop ignores after 15 minutes and that the next free item order deletes. The generic products are in no category, so a coupon limited to categories does not reach them.

Redeeming the same quote again returns the order it created and gives its free lines their concept if they still have the generic name.

## Create an order with a coupon

Send the same cart fields with the default `operation` (or `"operation":"order"`) and one `coupon` object:

```json
{
  "operation": "order",
  "id_customer": 12,
  "id_currency": 1,
  "id_shop": 1,
  "payment_method": "TPV Connect",
  "products": [{"id_product": 34, "id_product_attribute": 0, "quantity": 1}],
  "coupon": {
    "code": "SAVE10",
    "preview_cart_id": 123,
    "quote": "base64url-payload.hmac-sha256",
    "expected_total_paid": 15.00
  }
}
```

The module reuses that preview cart rather than creating another one. It checks the HMAC quote and expiry, input/cart context and product fingerprint, current product quantities, cart-rule identity/expiry/native eligibility, the attached rule's effective discount, and independently measured native pre-discount (`ONLY_PRODUCTS`) and payable (`BOTH`) totals before `validateOrder`. Any additional or changed cart-rule interaction fails closed. A changed, expired, forged, used, or amount-drifted coupon returns HTTP 422 before an order is created; the cashier must obtain a new preview.

Since 0.8.1 PrestaShop's own e-mails (`order_conf`, the `voucher` mail of a partial-use rest) are not sent while a till order is created: the `actionEmailSendBefore` hook answers false inside `TpvOrderMail::withoutShopMail()` around `validateOrder`. Web orders still send theirs. See [tpv-coupon-checkout.md](tpv-coupon-checkout.md#till-orders-do-not-send-prestashops-e-mails-module-081).

A successful order response includes `order_id`, `reference`, and `total_paid`. Existing non-coupon order requests preserve their previous payload and now also include `total_paid`.

## Retry and concurrency boundary

For coupon creation only, TPV Connect obtains bounded five-second, uncached MySQL `GET_LOCK`s keyed first by native cart-rule ID and then by preview cart ID. Lock acquisition failure returns HTTP 503 and creates no order; every acquired lock is released in `finally`, including an acquisition exception. The rule lock serializes module redemption attempts for one coupon across distinct quoted carts, while the cart lock orders exact retries. While holding both, an existing `Order::getIdByCartId()` is replayed only when its native `Order::getCartRules()` association has exactly the quoted cart rules and its totals before the discount and paid are the quoted ones (a coupon worth nothing, free shipping, is not in the order); otherwise it fails closed rather than invoking `validateOrder` again.

PrestaShop has three figures for one coupon, and they may be a cent or more apart: the discount in the order total (worked out line by line), the rule's `value_real` (from the whole cart and an average VAT rate) and the value stored with the order (the sum of the line discounts). `discount_amount` is always the total before the discount less the total paid, so the three amounts of the quote add up to the cent, and it is what the TPV shows, books and prints. Each check compares a figure only with itself:

- Before the order: the cart has the quoted rules with the quoted `value_real` (`cart_rules` in the quote), and its totals before the discount and to pay are the quoted ones. Any change in the discount is refused.
- When the same quote is sent again: the order has the quoted rules, and its products total and total paid are the quoted ones.

This is module-local coupon/cart serialization, not a global web/TPV transaction. Native PrestaShop still owns cart-rule consumption during `validateOrder`, and another checkout channel can race it. The module does not modify PrestaShop core, manually decrement/disable rules, call a cart-rule webservice update, or create a TPV balance. A native coupon remains a discount, not electronic tender or a reusable balance.
