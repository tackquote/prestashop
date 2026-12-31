<?php

/**
 * Upgrade to 1.7.0: the size and color grid's hook and settings on shops that installed an
 * earlier version. The grid itself stays off until the merchant switches it on.
 *
 * @license GPL-2.0-or-later
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @param TackQuotes $module
 *
 * @return bool
 */
function upgrade_module_1_7_0($module)
{
    return $module->registerHook('displayFooterProduct')
        && Configuration::updateValue(TackOptionGrid::CONFIG_ENABLED, 0)
        && Configuration::updateValue(TackOptionGrid::CONFIG_VISITOR_PRICES, 1);
}
