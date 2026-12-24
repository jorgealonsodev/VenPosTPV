<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Checkout;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use VenPosTPV\Service\Sale\VatRate;
use VenPosTPV\Service\Sync\Outbox;

/**
 * The free item settings of app_setting, changed in Ajustes → Tienda → «Artículo
 * libre» (FreeItemSettingsController): (`free_item.enabled` 1/0,
 * `free_item.role` all/admin, `free_item.max_price`, `free_item.vat_rates` as
 * «21,10»). A missing or unusable value takes its default, so the till works before
 * anyone sets them; a rate that is not a Spanish VAT rate is ignored.
 *
 * `free_item.ps_products` holds the hidden generic PrestaShop products the module
 * created (articulo-libre.md, A5.2), as JSON keyed by rate:
 * {"21.00": {"id_product": 22, "slots": {"1": 46, …, "20": 65}}, …}.
 */
class FreeItemSettingsStore
{
    public const PS_PRODUCTS = 'free_item.ps_products';

    /**
     * The rates Ajustes offers, in the order the till shows them (the first one is its
     * default). Not 0 %: an exempt line needs its cause of exemption, which the TPV
     * does not store yet, and InvoiceIssuer refuses to invoice it (A8, P2).
     */
    public const OFFERED_RATES = [21.0, 10.0, 4.0];

    public const HIGHEST_MAX_PRICE = 99999.99;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function load(): FreeItemSettings
    {
        $defaults = FreeItemSettings::defaults();
        try {
            $rows = $this->connection->fetchAllKeyValue("SELECT name, value FROM app_setting WHERE name LIKE 'free\\_item.%'");
        } catch (TableNotFoundException) {
            return $defaults;
        }

        $enabled = $defaults->enabled;
        if (isset($rows['free_item.enabled']) && \in_array((string) $rows['free_item.enabled'], ['0', '1'], true)) {
            $enabled = (string) $rows['free_item.enabled'] === '1';
        }
        $role = \in_array($rows['free_item.role'] ?? null, [FreeItemSettings::ROLE_ALL, FreeItemSettings::ROLE_ADMIN], true)
            ? (string) $rows['free_item.role']
            : $defaults->role;
        $maxPrice = $defaults->maxPrice;
        if (isset($rows['free_item.max_price']) && is_numeric($rows['free_item.max_price']) && (float) $rows['free_item.max_price'] >= 0.01) {
            $maxPrice = round((float) $rows['free_item.max_price'], 2);
        }
        $rates = [];
        foreach (explode(',', (string) ($rows['free_item.vat_rates'] ?? '')) as $value) {
            $value = trim($value);
            if (is_numeric($value) && \in_array((float) $value, VatRate::KNOWN, true) && !\in_array((float) $value, $rates, true)) {
                $rates[] = (float) $value;
            }
        }

        return new FreeItemSettings($enabled, $role, $maxPrice, $rates === [] ? $defaults->vatRates : $rates);
    }

    /**
     * Stores the choice of Ajustes: {enabled: bool, role: all|admin, max_price: number,
     * vat_rates: list of numbers}. The products of a rate no longer offered stay in
     * free_item.ps_products, for its sales still waiting to be uploaded.
     *
     * @throws \DomainException with the message the settings window shows
     */
    public function save(mixed $choice): void
    {
        $choice = \is_array($choice) ? $choice : [];
        if (!\is_bool($choice['enabled'] ?? null)) {
            throw new \DomainException('Indica si el artículo libre está activado');
        }
        if (!\in_array($choice['role'] ?? null, [FreeItemSettings::ROLE_ALL, FreeItemSettings::ROLE_ADMIN], true)) {
            throw new \DomainException('Elige quién puede usar el artículo libre: todos o solo administradores');
        }
        $price = $choice['max_price'] ?? null;
        if ((!\is_int($price) && !\is_float($price)) || $price < 0.01 || $price > self::HIGHEST_MAX_PRICE || abs(round($price, 2) - $price) > 1e-9) {
            throw new \DomainException(sprintf('El precio máximo debe estar entre 0,01 € y %s €, con 2 decimales como mucho', number_format(self::HIGHEST_MAX_PRICE, 2, ',', '')));
        }
        $rates = $choice['vat_rates'] ?? null;
        if (!\is_array($rates) || $rates === []) {
            throw new \DomainException('Deja al menos un tipo de IVA');
        }
        foreach ($rates as $rate) {
            if ((!\is_int($rate) && !\is_float($rate)) || !\in_array((float) $rate, self::OFFERED_RATES, true)) {
                throw new \DomainException(sprintf('Tipo de IVA no disponible para el artículo libre: %s %%. Puedes elegir 21, 10 y 4 %%', \is_scalar($rate) ? (string) $rate : '?'));
            }
        }
        $rates = array_filter(self::OFFERED_RATES, static fn (float $offered): bool => \in_array($offered, array_map('floatval', $rates), true));

        $this->connection->transactional(function () use ($choice, $price, $rates): void {
            $this->write('free_item.enabled', $choice['enabled'] ? '1' : '0');
            $this->write('free_item.role', $choice['role']);
            $this->write('free_item.max_price', number_format((float) $price, 2, '.', ''));
            $this->write('free_item.vat_rates', implode(',', $rates));
        });
    }

    /**
     * @return array<string, array{id_product: int, slots: array<int, int>}> keyed by rate ("21.00");
     *                                                                     empty before the setup
     */
    public function loadPsProducts(): array
    {
        try {
            $json = $this->connection->fetchOne('SELECT value FROM app_setting WHERE name = ?', [self::PS_PRODUCTS]);
        } catch (TableNotFoundException) {
            return [];
        }
        $map = \is_string($json) ? json_decode($json, true) : null;
        if (!\is_array($map)) {
            return [];
        }

        $clean = [];
        foreach ($map as $rate => $entry) {
            if (!is_numeric($rate) || !\is_array($entry) || (int) ($entry['id_product'] ?? 0) < 1 || !\is_array($entry['slots'] ?? null)) {
                continue;
            }
            $slots = [];
            foreach ($entry['slots'] as $slot => $combination) {
                if ((int) $slot >= 1 && (int) $combination >= 1) {
                    $slots[(int) $slot] = (int) $combination;
                }
            }
            $clean[self::rateKey((float) $rate)] = ['id_product' => (int) $entry['id_product'], 'slots' => $slots];
        }

        return $clean;
    }

    /**
     * Gives each free item line the generic product of its VAT rate and the
     * combination of its slot, read now from the setup (tpv:free-item:setup), so a
     * sale made before the setup is uploaded unchanged once it exists. Other lines
     * are returned as they are.
     *
     * @param mixed $products the products of an order request
     *
     * @return mixed null when a free line's rate or slot is not set up
     */
    public function withPsProducts(mixed $products): mixed
    {
        if (!\is_array($products)) {
            return $products;
        }
        $generic = null;
        foreach ($products as $index => $product) {
            if (!FreeItemLine::isFree($product)) {
                continue;
            }
            $generic ??= $this->loadPsProducts();
            $entry = is_numeric($product['vat_rate'] ?? null) ? ($generic[self::rateKey((float) $product['vat_rate'])] ?? null) : null;
            $combination = $entry['slots'][(int) ($product['slot'] ?? 0)] ?? null;
            if ($combination === null) {
                return null;
            }
            $products[$index]['id_product'] = $entry['id_product'];
            $products[$index]['id_product_attribute'] = $combination;
        }

        return $products;
    }

    /**
     * Stores the products of these rates; the ones of any other rate are kept.
     *
     * @param array<string, array{id_product: int, slots: array<int|string, int>}> $map
     */
    public function savePsProducts(array $map): void
    {
        $this->write(self::PS_PRODUCTS, json_encode(array_replace($this->loadPsProducts(), $map), \JSON_THROW_ON_ERROR));
    }

    /**
     * VAT rates of the free items in sales still to be uploaded, offered or not at the
     * till now: the upload needs their generic product.
     *
     * @return list<float>
     */
    public function ratesWaitingForUpload(): array
    {
        try {
            $rates = $this->connection->fetchFirstColumn(
                "SELECT DISTINCT l.vat_rate FROM sale_line l INNER JOIN outbox o ON o.order_id = l.order_id
                 WHERE l.product_id IS NULL AND l.vat_rate IS NOT NULL AND o.type = ? AND o.status IN (?, ?)",
                [Outbox::TYPE_SALE, Outbox::STATUS_PENDING, Outbox::STATUS_PROCESSING]
            );
        } catch (TableNotFoundException) {
            return [];
        }

        return array_values(array_intersect(VatRate::KNOWN, array_map('floatval', $rates)));
    }

    /**
     * Drops the stored ids, so FreeItemSetupService::isComplete() is false and the
     * «free-item-products» provisioning step runs the setup again (used when
     * PrestaShop no longer has the generic product).
     */
    public function forgetPsProducts(): void
    {
        $this->connection->executeStatement('DELETE FROM app_setting WHERE name = ?', [self::PS_PRODUCTS]);
    }

    private function write(string $name, string $value): void
    {
        $this->connection->executeStatement(
            'INSERT INTO app_setting (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            [$name, $value]
        );
    }

    /** @return list<int> the PrestaShop ids of the generic products */
    public function genericProductIds(): array
    {
        return array_values(array_unique(array_column($this->loadPsProducts(), 'id_product')));
    }

    public static function rateKey(float $rate): string
    {
        return number_format($rate, 2, '.', '');
    }
}
