<?php

/**
 * Upgrade to 1.5.0: register the two hooks the TackQuote General forms use on shops that
 * installed an earlier version (install() registers them on a fresh install).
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
function upgrade_module_1_5_0($module)
{
    return $module->registerHook('displayTackQuoteForm')
        && $module->registerHook('filterCmsContent');
}
