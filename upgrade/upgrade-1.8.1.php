<?php

/**
 * Upgrade to 1.8.1: a shop that combines its scripts and styles ("Smart cache") keeps the
 * joined files under the same name when a module's files change, so shoppers would go on with
 * the scripts of the version before. This makes PrestaShop join them again under a new name.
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
function upgrade_module_1_8_1($module)
{
    Media::clearCache();

    return true;
}
