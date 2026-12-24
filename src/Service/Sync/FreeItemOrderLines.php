<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Sync;

use VenPosTPV\Service\Checkout\FreeItemLine;
use VenPosTPV\Service\Checkout\FreeItemSettingsStore;

/**
 * Finds the PrestaShop order line of each free item of an uploaded sale
 * (docs/prd/articulo-libre.md, A6.3), so its refund goes to that very line.
 *
 * The sale was uploaded on the generic product of the VAT rate and the combination
 * of the slot (FreeItemLine::assignSlots), but the stored ids may have changed since:
 * when the generic products are created again they get new ids and the order keeps
 * the old ones. So the ids are only trusted when the order really has that line
 * (PrestaShop never reuses an id). The other free lines are matched with what the
 * order keeps of them: concept, quantity and unit price. Lines that share all three
 * are told apart by their slot (the combinations of a product are created in slot
 * order), but only within one rate and one product. Anything else stays unresolved:
 * the refund must never go to a wrong line.
 */
final class FreeItemOrderLines
{
    /**
     * @param array<int, mixed> $saleLines the sale's lines (payment_breakdown)
     * @param array<string, array{id_product: int, slots: array<int, int>}> $generic the current generic products
     * @param array<int, mixed> $orderLines the order's lines (PsOrderLookupClient)
     *
     * @return array<int, array{id_product: int, id_product_attribute: int}> by sale line index; an unresolved line is left out
     */
    public static function resolve(array $saleLines, array $generic, array $orderLines): array
    {
        $saleLines = FreeItemLine::assignSlots(array_values(array_filter($saleLines, 'is_array')));
        $catalogProducts = [];
        $free = [];
        foreach ($saleLines as $index => $line) {
            if (FreeItemLine::isFree($line)) {
                $free[$index] = $line;
            } else {
                $catalogProducts[(int) ($line['product_id'] ?? 0)] = true;
            }
        }

        $candidates = [];
        foreach ($orderLines as $line) {
            $productId = \is_array($line) ? (int) ($line['product_id'] ?? 0) : 0;
            if ($productId > 0 && !isset($catalogProducts[$productId])) {
                $candidates[$productId . ':' . (int) ($line['product_attribute_id'] ?? 0)] = $line;
            }
        }

        $resolved = [];
        foreach ($free as $index => $line) {
            $entry = $generic[FreeItemSettingsStore::rateKey((float) $line['vat_rate'])] ?? null;
            $key = $entry === null ? '' : $entry['id_product'] . ':' . ($entry['slots'][$line['slot']] ?? 0);
            if (isset($candidates[$key])) {
                $resolved[$index] = self::ids($candidates[$key]);
                unset($candidates[$key], $free[$index]);
            }
        }

        $wanted = [];
        foreach ($free as $index => $line) {
            $wanted[self::signature($line['name'] ?? '', $line['qty'] ?? 0, $line['price'] ?? 0)][$index] = $line;
        }
        $found = [];
        foreach ($candidates as $line) {
            $found[self::signature($line['name'] ?? '', $line['quantity'] ?? 0, $line['unit_price_tax_incl'] ?? 0)][] = $line;
        }
        foreach ($wanted as $signature => $lines) {
            $matches = $found[$signature] ?? [];
            $rates = array_unique(array_map(static fn (array $l): string => FreeItemSettingsStore::rateKey((float) $l['vat_rate']), $lines));
            $products = array_unique(array_map(static fn (array $l): int => (int) $l['product_id'], $matches));
            if (\count($matches) !== \count($lines) || \count($rates) !== 1 || \count($products) !== 1) {
                continue;
            }
            // Sale lines are in slot order already.
            usort($matches, static fn (array $a, array $b): int => (int) ($a['product_attribute_id'] ?? 0) <=> (int) ($b['product_attribute_id'] ?? 0));
            foreach (array_keys($lines) as $position => $index) {
                $resolved[$index] = self::ids($matches[$position]);
            }
        }

        return $resolved;
    }

    private static function signature(mixed $name, mixed $quantity, mixed $price): string
    {
        return json_encode([trim((string) $name), (int) $quantity, (int) round((float) $price * 100)], \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $line
     *
     * @return array{id_product: int, id_product_attribute: int}
     */
    private static function ids(array $line): array
    {
        return ['id_product' => (int) $line['product_id'], 'id_product_attribute' => (int) ($line['product_attribute_id'] ?? 0)];
    }
}
