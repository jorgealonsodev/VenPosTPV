<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Checkout;

/**
 * The discount of one ticket line. The till sends `discount`, the percentage the
 * line is charged with, plus what the cashier typed (discount_type «pct» or «amt»,
 * discount_value), which only decides how the ticket shows it.
 */
final class LineDiscount
{
    /**
     * @param array<string, mixed> $line
     *
     * @return array{discount_type?: string, discount_value?: float}
     */
    public static function typed(array $line): array
    {
        $type = $line['discount_type'] ?? null;
        $value = $line['discount_value'] ?? null;
        if (!\in_array($type, ['pct', 'amt'], true) || !is_numeric($value) || !is_finite((float) $value) || (float) $value <= 0) {
            return [];
        }

        return ['discount_type' => $type, 'discount_value' => (float) $value];
    }

    /**
     * What the sale stores of a discounted line: the amount taken off, to the cent,
     * and the percentage to show, null when an amount was typed. A typed percentage
     * that is not the one charged is ignored.
     *
     * @param array<string, mixed> $line
     *
     * @return array{discount_amount?: float, discount_pct?: ?float}
     */
    public static function stored(array $line, float $gross, float $net): array
    {
        $amount = round($gross - $net, 2);
        if ($amount <= 0) {
            return [];
        }
        $typed = self::typed($line);
        if (($typed['discount_type'] ?? null) === 'amt') {
            return ['discount_amount' => $amount, 'discount_pct' => null];
        }
        $pct = (float) ($line['discount'] ?? 0);
        if ($typed !== [] && abs($gross * $typed['discount_value'] / 100 - $amount) < 0.011) {
            $pct = $typed['discount_value'];
        }

        return ['discount_amount' => $amount, 'discount_pct' => round($pct, 2)];
    }
}
