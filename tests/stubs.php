<?php

/**
 * Minimal PrestaShop stand-ins so tackquotes.php can be loaded and its quote-only
 * guard exercised under plain `php -f`, with no shop, no database and no vendor
 * autoloader.
 *
 * Every stub here reproduces only the behaviour the guard actually depends on, and
 * each one names the real file it was copied from so it can be re-checked when
 * PrestaShop changes. These are NOT a model of PrestaShop; do not extend them into
 * one.
 *
 * @license GPL-2.0-or-later
 */

define('_PS_VERSION_', '8.2.0');
define('TACKQUOTES_TEST_MODE', true);
require_once __DIR__ . '/stub-widget-interface.php';

/** Thrown by the Tools::redirect stub so a refusal is observable instead of fatal. */
class StubRedirect extends Exception
{
}

class Configuration
{
    /** @var array<string,mixed> persisted values (updateValue) */
    public static $persisted = [];

    /** @var array<string,mixed> request-scoped values (set) */
    public static $temporary = [];

    public static function reset()
    {
        self::$persisted = [];
        self::$temporary = [];
    }

    /** Mirrors Configuration::get() precedence: temporary cache shadows the row. */
    public static function get($key, $idLang = null, $idShopGroup = null, $idShop = null, $default = false)
    {
        if (array_key_exists($key, self::$temporary)) {
            return self::$temporary[$key];
        }
        if (array_key_exists($key, self::$persisted)) {
            return self::$persisted[$key];
        }

        return $default;
    }

    /**
     * classes/Configuration.php:369-406 — "Set TEMPORARY a single configuration
     * value". No database write. The stub keeps the two stores separate precisely
     * so a test can assert the persistent row was NOT touched.
     */
    public static function set($key, $values, $idShopGroup = null, $idShop = null)
    {
        self::$temporary[$key] = $values;
    }

    public static function updateValue($key, $values, $html = false, $idShopGroup = null, $idShop = null)
    {
        self::$persisted[$key] = $values;

        return true;
    }

    public static function deleteByName($key)
    {
        unset(self::$persisted[$key], self::$temporary[$key]);

        return true;
    }

    /** @var bool the visitor's group may see prices (Group::show_prices) */
    public static $groupShowsPrices = true;

    /** classes/Configuration.php:710 (8.2.9) */
    public static function showPrices()
    {
        return self::$groupShowsPrices;
    }

    /** classes/Configuration.php:697 (8.2.9), without the geolocation half */
    public static function isCatalogMode()
    {
        return self::get('PS_CATALOG_MODE') || !self::showPrices();
    }
}

class PrestaShopLogger
{
    /** @var string[] */
    public static $lines = [];

    public static function addLog($message, $severity = 1)
    {
        self::$lines[] = $message;

        return true;
    }
}

class Tools
{
    public static function substr($str, $start, $length = false)
    {
        return mb_substr($str, $start, $length === false ? null : $length, 'utf-8');
    }

    /** Same body as PrestaShop core's Tools::safeOutput() (classes/Tools.php, 1.7.0.0 and develop). */
    public static function safeOutput($string, $html = false)
    {
        if (!$html) {
            $string = strip_tags($string);
        }

        return @htmlentities((string) $string, ENT_QUOTES, 'utf-8');
    }

    /** @var array<string,mixed> */
    public static $request = [];

    /** @var string|null last URL passed to redirect() */
    public static $redirectedTo = null;

    public static function reset()
    {
        self::$request = [];
        self::$redirectedTo = null;
        $_GET = [];
        $_POST = [];
    }

    public static function getValue($key, $defaultValue = false)
    {
        if (array_key_exists($key, self::$request)) {
            return self::$request[$key];
        }
        if (array_key_exists($key, $_POST)) {
            return $_POST[$key];
        }
        if (array_key_exists($key, $_GET)) {
            return $_GET[$key];
        }

        return $defaultValue;
    }

    public static function getIsset($key)
    {
        return isset($_POST[$key]) || isset($_GET[$key]);
    }

    public static function isSubmit($key)
    {
        return self::getValue($key) !== false;
    }

    /** @var int how many times getAdminToken() was reached */
    public static $adminTokenCalls = 0;

    /** classes/Tools.php:1291-1294 */
    public static function getAdminToken($string)
    {
        ++self::$adminTokenCalls;

        return !empty($string) ? sha1('stub-salt' . $string) : false;
    }

    public static function redirect($url)
    {
        self::$redirectedTo = $url;

        throw new StubRedirect($url);
    }

    public static function getToken($page = true)
    {
        return 'front-token';
    }

    public static function ps_round($value, $precision = 0)
    {
        return round($value, $precision);
    }

    /** Gone in PrestaShop 9 (classes/Tools.php, 9.0.0). */
    public static function displayPrice($price, $currency = null)
    {
        return '$' . number_format($price, 2);
    }

    public static function strtoupper($str)
    {
        return strtoupper((string) $str);
    }
}

class Tab
{
    public static function getIdFromClassName($className)
    {
        return 42;
    }
}

class Customer
{
    public $id = 0;
    public $firstname = '';
    public $lastname = '';

    /** @var bool controlled by the test */
    public $stubLogged = false;

    /** @var array<int,int[]> id_customer => group ids */
    public static $groupsByCustomer = [];

    public function isLogged($withGuest = false)
    {
        return $this->stubLogged;
    }

    /** classes/Customer.php:1092-1100 */
    public static function getGroupsStatic($idCustomer)
    {
        if (isset(self::$groupsByCustomer[(int) $idCustomer])) {
            return self::$groupsByCustomer[(int) $idCustomer];
        }

        return [1]; // stands in for PS_UNIDENTIFIED_GROUP
    }
}

class Group
{
    public static $all = [
        ['id_group' => 1, 'name' => 'Visitor'],
        ['id_group' => 2, 'name' => 'Guest'],
        ['id_group' => 3, 'name' => 'Customer'],
        ['id_group' => 4, 'name' => 'Wholesale'],
    ];

    public static function getCurrent()
    {
        return (object) ['id' => 1];
    }

    public static function getGroups($idLang, $idShop = false)
    {
        return self::$all;
    }
}

class Validate
{
    public static function isEmail($email)
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function isName($name)
    {
        return true;
    }

    /** classes/Validate.php: digits only, up to 4294967295. */
    public static function isUnsignedId($id)
    {
        return preg_match('#^[0-9]+$#', (string) $id) && $id <= 4294967295;
    }

    public static function isAbsoluteUrl($url)
    {
        return (bool) preg_match('/^https?:\/\/./', (string) $url);
    }

    public static function isLoadedObject($object)
    {
        return is_object($object) && !empty($object->id);
    }
}

class StubLink
{
    public function getProductLink($id)
    {
        return 'https://shop.test/product/' . (int) $id;
    }

    public function getPageLink($page, $ssl = null)
    {
        return 'https://shop.test/' . $page;
    }

    public function getModuleLink($module, $controller, $params = [], $ssl = null)
    {
        return 'https://shop.test/module/' . $module . '/' . $controller;
    }

    /** @var array[] arguments of every getAdminLink() call */
    public $adminLinkCalls = [];

    /**
     * classes/Link.php:754 (9.2.0). Answers with the shape LegacyUrlConverter gives for
     * the module configure route, so a test can tell which path built the URL.
     */
    public function getAdminLink($controller, $withToken = true, $sfRouteParams = [], $params = [])
    {
        $this->adminLinkCalls[] = func_get_args();

        return 'https://shop.test/admin-x/index.php/improve/modules/manage/action/configure/'
            . (isset($params['module_name']) ? $params['module_name'] : '')
            . '?' . http_build_query(array_diff_key($params, ['module_name' => 1]));
    }
}

/** Only the static the module reads. classes/controller/AdminController.php:30 */
class AdminController
{
    public static $currentIndex = 'index.php?controller=AdminModules';
}

class StubContext
{
    public $customer;
    public $link;
    public $controller;
    public $language;
    public $shop;
    public $smarty;
    public $currency;
    public $country;
    public $cart;
    public $cookie;

    /** Its own translator: hands every sentence back. */
    public function getTranslator()
    {
        return $this;
    }

    public function trans($id, array $parameters = [], $domain = null)
    {
        return $id;
    }

    public function __construct()
    {
        $this->customer = new Customer();
        $this->link = new StubLink();
        $this->language = (object) ['id' => 1];
        $this->shop = (object) ['id' => 1, 'theme_name' => 'classic'];
        $this->currency = (object) ['id' => 1, 'iso_code' => 'USD'];
        $this->country = (object) ['id' => 21];
        $this->smarty = new StubSmarty();
    }
}

class StubSmarty
{
    public $assigned = [];

    public function assign($vars, $value = null)
    {
        if (is_array($vars)) {
            $this->assigned = array_merge($this->assigned, $vars);
        } else {
            $this->assigned[$vars] = $value;
        }
    }
}

/** Stands in for any front controller; php_self is what the guard reads. */
class StubFrontController
{
    public $php_self = 'index';
    public $auth = false;

    /** @var array[] id => [path, params] */
    public $assets = [];

    public function __construct($phpSelf = 'index')
    {
        $this->php_self = $phpSelf;
    }

    /** classes/controller/FrontController.php:1070 (1.7.5.0), :1136 (8.2.7) */
    public function registerJavascript($id, $relativePath, $params = [])
    {
        $this->assets[$id] = [$relativePath, $params];
    }

    public function registerStylesheet($id, $relativePath, $params = [])
    {
        $this->assets[$id] = [$relativePath, $params];
    }
}

class ProductController extends StubFrontController
{
    public $php_self = 'product';
}

abstract class Module
{
    public $name;
    public $tab;
    public $version;
    public $author;
    public $need_instance;
    public $bootstrap;
    public $ps_versions_compliancy;
    public $displayName;
    public $description;
    public $confirmUninstall;
    public $warning;
    public $table = 'module';
    public $identifier = 'id_module';
    public $context;

    /** @var string[] hooks passed to registerHook() */
    public $registeredHooks = [];

    /** @var string[] template paths passed to fetch() */
    public $fetched = [];

    public function __construct()
    {
        $this->context = new StubContext();
    }

    public function install()
    {
        return true;
    }

    public function uninstall()
    {
        return true;
    }

    /** Module::enable()/disable() take `$force_all` in core (classes/module/Module.php). */
    public function enable($force_all = false)
    {
        return true;
    }

    public function disable($force_all = false)
    {
        return true;
    }

    public function registerHook($hookName, $shopList = null)
    {
        $this->registeredHooks[] = $hookName;

        return true;
    }

    public function fetch($template)
    {
        $this->fetched[] = $template;

        return '<!--tackquotes-widget-->';
    }

    public function getPathUri()
    {
        return '/modules/tackquotes/';
    }

    public function trans($id, array $parameters = [], $domain = null, $locale = null)
    {
        return $id;
    }

    public function displayError($msg)
    {
        return 'ERROR:' . $msg;
    }

    public function displayConfirmation($msg)
    {
        return 'OK:' . $msg;
    }

    public function displayWarning($msg)
    {
        return 'WARN:' . $msg;
    }
}
