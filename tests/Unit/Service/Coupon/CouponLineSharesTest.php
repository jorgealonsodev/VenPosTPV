<?php

declare(strict_types=1);

namespace VenPosTPV\Tests\Unit\Service\Coupon;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VenPosTPV\Service\Coupon\CouponLineShares;

final class CouponLineSharesTest extends TestCase
{
    /**
     * @param list<array{0: int, 1: int, 2: float, 3: float}> $lines product, quantity, unit price and what the shop says it paid
     * @param list<float> $expected
     */
    #[DataProvider('sales')]
    public function testTheSharesAddUpToTheTotal(array $lines, float $total, array $expected): void
    {
        [$products, $quoted] = self::sale($lines);
        $shares = CouponLineShares::of(array_reverse($quoted), $products, $total);

        self::assertNotNull($shares);
        self::assertEqualsWithDelta($expected, $shares, 0.0001);
    }

    /** @return iterable<string, array{0: list<array{0: int, 1: int, 2: float, 3: float}>, 1: float, 2: list<float>}> */
    public static function sales(): iterable
    {
        yield 'whole ticket' => [[[1, 1, 10.0, 9.0], [2, 2, 5.0, 9.0]], 18.0, [9.0, 9.0]];
        // 10 % of 9.95 and of 9.85: the shop rounds the discount, not each line.
        yield 'the cent of the rounding never reaches the line without discount' => [[[1, 1, 9.95, 8.955], [2, 1, 9.85, 8.865], [3, 1, 50.0, 50.0]], 67.82, [8.95, 8.87, 50.0]];
        yield 'a line paid in full by the coupon' => [[[1, 1, 12.0, 0.0], [2, 1, 20.0, 20.0]], 20.0, [0.0, 20.0]];
        yield 'everything paid by a voucher' => [[[1, 1, 12.0, 0.0], [2, 1, 20.0, 0.0]], 0.0, [0.0, 0.0]];
        // PrestaShop 9 order level discounts do not lower the rows.
        yield 'a discount the rows do not show' => [[[1, 1, 10.0, 10.0], [2, 1, 30.0, 30.0]], 36.0, [9.0, 27.0]];
    }

    public function testTwoTicketLinesOfOneProductShareItsAmount(): void
    {
        $products = [['id_product' => 1, 'id_product_attribute' => 4, 'quantity' => 1, 'price' => 10.0], ['id_product' => 1, 'id_product_attribute' => 4, 'quantity' => 3, 'price' => 10.0]];

        self::assertEquals([5.0, 15.0], CouponLineShares::of([['id_product' => 1, 'id_product_attribute' => 4, 'quantity' => 4, 'paid' => 20]], $products, 20.0));
    }

    public function testAQuoteForOtherLinesIsNoAnswer(): void
    {
        [$products, $quoted] = self::sale([[1, 1, 10.0, 9.0], [2, 2, 5.0, 9.0]]);

        self::assertNull(CouponLineShares::of(null, $products, 18.0));
        self::assertNull(CouponLineShares::of([], $products, 18.0));
        self::assertNull(CouponLineShares::of([$quoted[0]], $products, 18.0));
        self::assertNull(CouponLineShares::of([['quantity' => 2] + $quoted[0], $quoted[1]], $products, 18.0));
        self::assertNull(CouponLineShares::of([['paid' => -1] + $quoted[0], $quoted[1]], $products, 18.0));
        self::assertNull(CouponLineShares::of([['paid' => 'x'] + $quoted[0], $quoted[1]], $products, 18.0));
    }

    /** @param list<array{0: int, 1: int, 2: float, 3: float}> $lines @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} */
    private static function sale(array $lines): array
    {
        $products = $quoted = [];
        foreach ($lines as [$id, $quantity, $price, $paid]) {
            $products[] = ['id_product' => $id, 'id_product_attribute' => 0, 'quantity' => $quantity, 'price' => $price];
            $quoted[] = ['id_product' => $id, 'id_product_attribute' => 0, 'quantity' => $quantity, 'paid' => $paid];
        }

        return [$products, $quoted];
    }
}
