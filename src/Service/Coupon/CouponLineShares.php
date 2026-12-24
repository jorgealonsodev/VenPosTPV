<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Coupon;

use VenPosTPV\Service\Sale\Prorate;

/**
 * What each ticket line pays in a coupon sale, as PrestaShop spread the discount
 * (docs/prd/articulo-libre.md, A9). TPV Connect 0.10.0 signs it in the quote of a
 * cart with free items (`lines`). Spreading the discount over the whole ticket would
 * charge a free item less for a coupon that is only for some catalog products, and
 * give the ticket another VAT than the order when the rates differ.
 */
final class CouponLineShares
{
    /**
     * @param mixed $quoted the quote's `lines`: {id_product, id_product_attribute, quantity, paid}
     * @param array<int, array<string, mixed>> $products the order request's products: id_product, id_product_attribute, quantity and price
     *
     * @return array<int, float>|null paid with VAT per product, adding up to $total; null when
     *                                the quote does not say it for exactly these products
     */
    public static function of(mixed $quoted, array $products, float $total): ?array
    {
        if (!\is_array($quoted) || $quoted === []) {
            return null;
        }
        $paid = $quotedUnits = [];
        foreach ($quoted as $line) {
            if (!\is_array($line) || !is_numeric($line['paid'] ?? null) || !is_finite((float) $line['paid']) || (float) $line['paid'] < 0) {
                return null;
            }
            $key = self::key($line);
            $paid[$key] = ($paid[$key] ?? 0.0) + (float) $line['paid'];
            $quotedUnits[$key] = ($quotedUnits[$key] ?? 0) + (int) ($line['quantity'] ?? 0);
        }

        $gross = $grossByKey = $units = [];
        foreach ($products as $index => $product) {
            $key = self::key($product);
            $gross[$index] = round((float) $product['price'] * (int) $product['quantity'], 2);
            $grossByKey[$key] = ($grossByKey[$key] ?? 0.0) + $gross[$index];
            $units[$key] = ($units[$key] ?? 0) + (int) $product['quantity'];
        }
        ksort($units);
        ksort($quotedUnits);
        if ($units !== $quotedUnits) {
            return null;
        }

        $full = $discounted = [];
        foreach ($products as $index => $product) {
            $key = self::key($product);
            $weight = $grossByKey[$key] > 0 ? $paid[$key] * $gross[$index] / $grossByKey[$key] : 0.0;
            if ($weight > $gross[$index] - 0.005) {
                $full[$index] = $gross[$index];
            } else {
                $discounted[$index] = $weight;
            }
        }
        // A line the coupon does not touch pays its price to the cent: the rounding
        // of the discount stays in the lines that have one.
        $rest = round($total - array_sum($full), 2);
        $shares = $discounted === [] || $rest < 0 || (array_sum($discounted) <= 0 && $rest > 0)
            ? Prorate::shares($full + $discounted, $total)
            : $full + Prorate::shares($discounted, $rest);
        ksort($shares);

        return abs(array_sum($shares) - $total) < 0.005 ? $shares : null;
    }

    /** @param array<string, mixed> $product */
    private static function key(array $product): string
    {
        return (int) ($product['id_product'] ?? 0) . '-' . (int) ($product['id_product_attribute'] ?? 0);
    }
}
