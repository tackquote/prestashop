<?php

/**
 * Stand-in for PrestaShop\PrestaShop\Core\Module\WidgetInterface (src/Core/Module/WidgetInterface.php,
 * PrestaShop 1.7 through 9), which the module implements since 1.5.0.
 *
 * @license GPL-2.0-or-later
 */

namespace PrestaShop\PrestaShop\Core\Module;

interface WidgetInterface
{
    public function renderWidget($hookName, array $configuration);

    public function getWidgetVariables($hookName, array $configuration);
}
