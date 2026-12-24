<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Refund;

use Doctrine\DBAL\Connection;
use VenPosTPV\Service\Checkout\FreeItemLine;
use VenPosTPV\Service\Checkout\FreeItemSettingsStore;
use VenPosTPV\Service\Sale\VatRate;

/**
 * The VAT of a credit note that gives back a free item (docs/prd/articulo-libre.md,
 * A6.4): what is refunded at each line's own rate, rounded once per rate like the
 * ticket's VAT box. Only when the sale mixes rates: with a single one the sale's
 * average is that rate, and refunds of catalog lines alone keep using the average.
 */
final class FreeItemRefundVat
{
    /**
     * @param array<int, mixed> $saleLines the sale's lines (payment_breakdown)
     *
     * @return float|null null when the sale's average VAT applies
     */
    public static function of(Connection $connection, int $refundId, int $orderId, array $saleLines): ?float
    {
        if (array_filter($saleLines, FreeItemLine::isFree(...)) === []) {
            return null;
        }
        $rates = $connection->fetchAllKeyValue('SELECT line_index, vat_rate FROM sale_line WHERE order_id = ?', [$orderId]);
        if (\count(array_unique($rates)) < 2) {
            return null;
        }

        $free = false;
        $refundedByRate = [];
        foreach ($connection->fetchAllAssociative('SELECT line_index, amount FROM refund_line WHERE refund_id = ?', [$refundId]) as $line) {
            $index = (int) $line['line_index'];
            if (!isset($rates[$index])) {
                return null;
            }
            $free = $free || FreeItemLine::isFree($saleLines[$index] ?? null);
            $key = FreeItemSettingsStore::rateKey((float) $rates[$index]);
            $refundedByRate[$key] = ($refundedByRate[$key] ?? 0.0) + (float) $line['amount'];
        }

        return $free ? round(array_sum(array_column(VatRate::summary($refundedByRate), 'vat')), 2) : null;
    }
}
