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
 * Upgrade script for tpvconnect module v0.11.0 (discounts typed at the till reach
 * the order). Nothing to change in the shop: orders already created stay as they are.
 */
function upgrade_module_0_11_0(Module $module): bool
{
    return true;
}
