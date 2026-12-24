<?php
/**
 * Copyright (c) VenPosTPV. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/../classes/FreeItemProductSetup.php';

/**
 * Upgrade script for tpvconnect module v0.10.0 (coupons with free items).
 *
 * - The hidden generic products leave the category «Inicio», so a coupon limited to
 *   it never reaches a free item. New installs create them without it.
 * - Deletes the per-cart prices of those products that earlier versions left without
 *   an end date when a request died. A cart of the last hour is left alone: its order
 *   may be on its way.
 *
 * It always succeeds: PrestaShop turns a module off when its upgrade returns false,
 * and the shop would stop taking TPV sales over a clean-up. A failure goes to the
 * shop's log; saving the free item setup from the TPV takes the categories away too,
 * and the old prices only apply to their own carts.
 */
function upgrade_module_0_10_0(Module $module): bool
{
    $gateway = new PsFreeItemSetupGateway();
    foreach (FreeItemCatalog::load() as $entry) {
        try {
            $removed = $gateway->removeFromSelections($entry['id_product']);
            $deleted = Db::getInstance()->delete(
                'specific_price',
                '`id_product` = ' . $entry['id_product'] . ' AND `id_cart` > 0 AND `id_cart` NOT IN (
                    SELECT `id_cart` FROM `' . _DB_PREFIX_ . "cart` WHERE `date_add` >= '" . date('Y-m-d H:i:s', time() - 3600) . "')"
            );
            $done = $removed && $deleted;
        } catch (Throwable $e) {
            $done = false;
        }
        if (!$done) {
            PrestaShopLogger::addLog(sprintf('TPV Connect 0.10.0: generic product %d could not be cleaned up', $entry['id_product']), 3);
        }
    }

    return true;
}
