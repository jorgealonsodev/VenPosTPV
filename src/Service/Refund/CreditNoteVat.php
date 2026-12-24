<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Refund;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use VenPosTPV\Service\Checkout\FreeItemSettingsStore;
use VenPosTPV\Service\Sale\VatRate;

/**
 * The VAT of a new credit note. FiscalRecorder records it once; paper and reprints read
 * that record, and only calculate it for a credit note older than the records.
 *
 * Of a TPV sale (of(); docs/prd/articulo-libre.md, A6.4):
 *
 * 1. In a sale with several rates, what each returned line gives back at its own rate,
 *    rounded once per rate like the ticket's VAT box. In a sale with one rate, or whose
 *    lines have no usable rate, the sale's average (VAT / total).
 * 2. The credit note that completes the refund takes all the VAT not given back yet, so
 *    the parts add up to the sale's VAT whatever each one rounded. What was given back is
 *    read from the fiscal records, not recalculated: credit notes issued when every sale
 *    used the average count for what they said.
 * 3. No credit note gives back more VAT than is left, so the total never exceeds the
 *    sale's VAT and no part is negative. Nor does one leave the rest of the sale with more
 *    VAT than its amount can carry (only possible after an average that gave back too
 *    little): it takes the excess itself, or a last part of 1,00 € could get 8,00 € of VAT.
 *
 * Two credit notes of one sale are never calculated at once: a sale has at most one
 * unfinished refund, planned under the lock of its order_meta row, and a second refund
 * reads the sale only after the first one has committed.
 *
 * Without a TPV sale (withoutSale(): no ticket, or an online order) nothing says which VAT
 * was paid, so each line takes the rate of its product in the catalog now, also rounded
 * once per rate. A line whose rate is unknown is assumed at 21 %.
 */
final class CreditNoteVat
{
    /** What the parts of a refund may drift by rounding each one, in euros; the last part absorbs it. */
    private const ROUNDING_DRIFT = 0.05;

    /**
     * @param int      $refundId  the credit note, its lines already stored
     * @param int      $orderId   the sale (order_meta.id)
     * @param int|null $psOrderId its PrestaShop order: refunds older than order_id only have this one
     * @param float    $total     what the credit note refunds
     * @param float    $saleTotal more than 0
     */
    public static function of(Connection $connection, int $refundId, int $orderId, ?int $psOrderId, float $total, float $saleTotal, float $saleVat): float
    {
        $average = $saleVat / $saleTotal;
        [$refunded, $given] = self::alreadyGivenBack($connection, $refundId, $orderId, $psOrderId, $average);
        $left = max(0.0, round($saleVat - $given, 2));
        $rest = round($saleTotal - $refunded - $total, 2);
        if ($rest <= 0.0) {
            return $left;
        }

        $rates = self::lineRates($connection, $orderId, $saleVat);
        $vat = self::atLineRates($connection, $refundId, $rates) ?? round($total * $average, 2);
        $highest = $rates !== [] ? (float) max($rates) : 0.0;
        $restCarries = min($rest, round($rest * max($average, $highest / (100 + $highest)) + self::ROUNDING_DRIFT, 2));

        return round(min($left, max($vat, $left - $restCarries)), 2);
    }

    /** @param float $total what the credit note refunds, all at the assumed rate when it has no lines */
    public static function withoutSale(Connection $connection, int $refundId, float $total): float
    {
        $refundedByRate = [];
        foreach ($connection->fetchAllAssociative('SELECT product_id, id_product_attribute, amount FROM refund_line WHERE refund_id = ?', [$refundId]) as $line) {
            $key = FreeItemSettingsStore::rateKey(self::catalogRate($connection, (int) $line['product_id'], (int) $line['id_product_attribute']));
            $refundedByRate[$key] = ($refundedByRate[$key] ?? 0.0) + (float) $line['amount'];
        }

        return self::vatOf($refundedByRate !== [] ? $refundedByRate : [FreeItemSettingsStore::rateKey(VatRate::ASSUMED) => $total]);
    }

    /**
     * The rate of a product from its current catalog prices, the combination's when it has
     * both; the assumed one when the product is gone or has no net price.
     */
    private static function catalogRate(Connection $connection, int $productId, int $attributeId): float
    {
        $prices = $connection->fetchAssociative('SELECT price_ttc, price_net FROM catalog_product WHERE id = ?', [$productId]);
        if ($attributeId > 0) {
            $combination = $connection->fetchAssociative('SELECT price_ttc, price_net FROM catalog_combination WHERE id = ? AND id_product = ?', [$attributeId, $productId]);
            if ($combination !== false && is_numeric($combination['price_ttc']) && is_numeric($combination['price_net'])) {
                $prices = $combination;
            }
        }
        if ($prices === false || !is_numeric($prices['price_ttc'])) {
            return VatRate::ASSUMED;
        }

        return VatRate::fromPrices((float) $prices['price_ttc'], is_numeric($prices['price_net']) ? (float) $prices['price_net'] : null)['rate'];
    }

    /**
     * Amount and VAT of the sale's other credit notes. One without a fiscal record is
     * older than the records and had the average, the only rule then.
     *
     * @return array{0: float, 1: float}
     */
    private static function alreadyGivenBack(Connection $connection, int $refundId, int $orderId, ?int $psOrderId, float $average): array
    {
        $from = "FROM refund r%s WHERE r.status = 'done' AND r.id <> ? AND (r.order_id = ? OR (r.order_id IS NULL AND r.ps_order_id = ?))";
        $params = [$refundId, $orderId, $psOrderId];
        try {
            $rows = $connection->fetchAllAssociative(
                'SELECT r.total, f.tax_total ' . sprintf($from, ' LEFT JOIN fiscal_record f ON f.refund_id = r.id'),
                $params
            );
        } catch (TableNotFoundException) {
            // Code deployed before Version00000042.
            $rows = $connection->fetchAllAssociative('SELECT r.total, NULL AS tax_total ' . sprintf($from, ''), $params);
        }

        $refunded = 0.0;
        $given = 0.0;
        foreach ($rows as $row) {
            $refunded += (float) $row['total'];
            $given += $row['tax_total'] !== null ? -(float) $row['tax_total'] : round((float) $row['total'] * $average, 2);
        }

        return [round($refunded, 2), round($given, 2)];
    }

    /**
     * The rate of each line of the sale, by line index; empty when they cannot be used:
     * no stored lines, or rates guessed from the current catalog (approximate) that do
     * not add up to the VAT the sale was issued with.
     *
     * @return array<int, float|null>
     */
    private static function lineRates(Connection $connection, int $orderId, float $saleVat): array
    {
        try {
            $lines = $connection->fetchAllAssociative('SELECT line_index, vat_rate, paid_amount, approximate FROM sale_line WHERE order_id = ?', [$orderId]);
        } catch (TableNotFoundException) {
            // Code deployed before Version00000046.
            return [];
        }

        $rates = [];
        $paidByRate = [];
        foreach ($lines as $line) {
            $rate = $line['vat_rate'] !== null ? (float) $line['vat_rate'] : null;
            $rates[(int) $line['line_index']] = $rate;
            if ($rate !== null) {
                $key = FreeItemSettingsStore::rateKey($rate);
                $paidByRate[$key] = ($paidByRate[$key] ?? 0.0) + (float) $line['paid_amount'];
            }
        }
        $guessed = array_filter(array_column($lines, 'approximate')) !== [];

        return $guessed && abs(self::vatOf($paidByRate) - $saleVat) >= 0.005 ? [] : $rates;
    }

    /**
     * @param array<int, float|null> $rates the rate of each line of the sale
     *
     * @return float|null null when the average applies
     */
    private static function atLineRates(Connection $connection, int $refundId, array $rates): ?float
    {
        // A line without rate counts as another one: it is not known to share it.
        $distinct = array_unique(array_map(static fn (?float $rate): string => $rate !== null ? FreeItemSettingsStore::rateKey($rate) : '', $rates));
        if (\count($distinct) < 2) {
            return null;
        }
        $refundedByRate = [];
        foreach ($connection->fetchAllAssociative('SELECT line_index, amount FROM refund_line WHERE refund_id = ?', [$refundId]) as $line) {
            $rate = $line['line_index'] !== null ? $rates[(int) $line['line_index']] ?? null : null;
            if ($rate === null) {
                return null;
            }
            $key = FreeItemSettingsStore::rateKey($rate);
            $refundedByRate[$key] = ($refundedByRate[$key] ?? 0.0) + (float) $line['amount'];
        }

        return $refundedByRate !== [] ? self::vatOf($refundedByRate) : null;
    }

    /** @param array<int|string, float> $paidByRate */
    private static function vatOf(array $paidByRate): float
    {
        return round(array_sum(array_column(VatRate::summary($paidByRate), 'vat')), 2);
    }
}
