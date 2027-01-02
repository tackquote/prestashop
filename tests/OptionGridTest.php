<?php

/**
 * The size and color grid (classes/TackOptionGrid.php, controllers/front/optiongrid.php,
 * views/js/option-grid.js).
 *
 * Runs the REAL module, TackOptionGrid and TackApiClient. Only the raw cURL call is scripted,
 * and the shop's classes are small stand-ins that name the PrestaShop source they follow.
 *
 * Mutations, each turns a check here red:
 *   G1 isOptionGridReady(): drop the isSupported() check (older TackQuote).
 *   G2 isOptionGridReady(): drop TackOptionGrid::isEnabled() (an update changes a storefront).
 *   G3 possible(): drop the `customizable` check.
 *   G4 ask(): send buyerEmail, or describe(): keep TackQuote's unitPrice.
 *   G5 pricesShown(): ignore the visitor switch.
 *   G6 countsTogether(): invert PS_QTY_DISCOUNT_ON_COMBINATION.
 *   G7 storeProblems(): forget what the cart holds.
 *   G8 answerOptionGrid(): accept any token for `add`.
 *   G9 quoteLines(): accept a combination of another product, or send externalProductId.
 *   G10 add(): treat -1 from Cart::updateQty() as added (drop `=== true`).
 *   G11 canBuy(): ignore catalog mode.
 *   G12 evaluate(): let layout() ask, or drop rulesBroken().
 *   G14 registerAsset(): drop the `version` option, the `remote` address, the "Smart cache"
 *       check, or isThemeFile().
 *   G15 upgrade-1.8.1.php: leave out Media::clearCache().
 *   G16 tackquotes.css: drop the grid's paragraph color, or one of its three exceptions.
 *   G17 chosenLine(): the product's reference, no combination id for the price, a partial
 *       match, or no options in the name; quoterequest.php: fall back to the product.
 *   G13 countAsk(): always yes. layout(): forget the old layout.
 *
 * Run: php tests/OptionGridTest.php   (exit 0 = all passed)
 */
define('_PS_CACHE_DIR_', sys_get_temp_dir() . '/tackquotes-grid-test-' . getmypid() . '/');
require_once __DIR__ . '/stubs.php';
require_once __DIR__ . '/../tackquotes.php';

$passed = 0;
$failures = [];

function check($label, $condition)
{
    global $passed, $failures;
    if ($condition) {
        ++$passed;
        echo '  ok   ' . $label . PHP_EOL;
    } else {
        $failures[] = $label;
        echo '  FAIL ' . $label . PHP_EOL;
    }
}

/** classes/Product.php. Prices follow SpecificPrice::getSpecificPrice() for a call without a cart id. */
class Product
{
    public static $fields = [];
    public static $rows = [];
    public static $priceCalls = [];
    public static $taxExcluded = 0;
    /** The context currency's rate: priceCalculation() converts to it (8.2.9 lines 3854, 3899). */
    public static $rate = 1.0;
    public $id;
    public $name = 'Work shirt';
    public $reference = 'SHIRT';
    public $link_rewrite = 'work-shirt';
    public $active = 1;
    public $customizable = 0;
    public $out_of_stock = 2;
    public $available_for_order = 1;
    public $show_price = 1;

    public function __construct($id, $full = false, $idLang = null)
    {
        $this->id = $id === 7 ? 7 : 0;
        foreach (self::$fields as $name => $value) {
            $this->$name = $value;
        }
    }

    public function checkAccess($idCustomer)
    {
        return true;
    }

    public function getAttributesGroups($idLang)
    {
        return self::$rows;
    }

    public function getCombinationImages($idLang)
    {
        return [11 => [['id_image' => 101]], 12 => [['id_image' => 101]], 13 => [['id_image' => 102]]];
    }

    public static function isAvailableWhenOutOfStock($outOfStock)
    {
        return (int) $outOfStock === 1;
    }

    public static function getTaxCalculationMethod($idCustomer = null)
    {
        return self::$taxExcluded;
    }

    /** 10.00 net, 9.00 from 10 units, 20% tax. */
    public static function getPriceStatic($id, $tax = true, $ipa = null, $decimals = 6, $divisor = null, $onlyReduc = false, $useReduc = true, $quantity = 1, $force = false, $idCustomer = null, $idCart = null)
    {
        self::$priceCalls[] = ['ipa' => $ipa, 'quantity' => $quantity, 'cart' => $idCart];

        return ($quantity >= 10 ? 9.0 : 10.0) * ($tax ? 1.2 : 1) * self::$rate;
    }
}

class SpecificPrice
{
    public static function getQuantityDiscounts()
    {
        return [['from_quantity' => 10]];
    }
}

class Pack
{
    public static function isPack($id)
    {
        return false;
    }
}

class ImageType
{
    public static function getFormattedName($name)
    {
        return $name . '_default';
    }
}

class CartRule
{
    public static $runs = 0;

    public static function autoRemoveFromCart($context)
    {
        ++self::$runs;
    }

    public static function autoAddToCart($context)
    {
        ++self::$runs;
    }
}

/** classes/Cart.php: updateQty() answers true, false (refused) or -1 (below the minimum). */
class StubCart
{
    public $id = 0;
    public $units = [];
    public $answers = [];

    public function add()
    {
        $this->id = 5;
    }

    public function getProducts()
    {
        $out = [['id_product' => 8, 'id_product_attribute' => 11, 'cart_quantity' => 50]];
        foreach ($this->units as $id => $quantity) {
            $out[] = ['id_product' => 7, 'id_product_attribute' => $id, 'cart_quantity' => $quantity];
        }

        return $out;
    }

    public function updateQty($quantity, $idProduct, $ipa)
    {
        $answer = isset($this->answers[$ipa]) ? $this->answers[$ipa] : true;
        if ($answer === true) {
            $this->units[$ipa] = (isset($this->units[$ipa]) ? $this->units[$ipa] : 0) + $quantity;
        }

        return $answer;
    }
}

class StubCookie
{
    public $here = true;
    public $id_cart = 0;

    public function exists()
    {
        return $this->here;
    }
}

class GridClient extends TackApiClient
{
    public $answers = [];
    public $calls = [];

    protected function transport($method, $path, $body = null, $base = null)
    {
        $this->calls[] = [$method . ' ' . $path, $body, $this->timeout];

        return isset($this->answers[$path])
            ? ['error' => null, 'status' => $this->answers[$path][0], 'body' => $this->answers[$path][1]]
            : ['error' => 'Connection error: refused', 'status' => 0, 'body' => ''];
    }

    public function count($path)
    {
        return count(array_filter($this->calls, function ($call) use ($path) {
            return strpos($call[0], $path) !== false;
        }));
    }
}

/** classes/Media.php:643 (8.2.7) */
class Media
{
    public static $cleared = 0;

    public static function clearCache()
    {
        ++self::$cleared;
    }
}

class GridTackQuotes extends TackQuotes
{
    public $client;
    public static $core = '8.2.7';

    public function getTranslator()
    {
        return $this->context->getTranslator();
    }

    protected function coreVersion()
    {
        return self::$core;
    }

    protected function connectionClient()
    {
        return $this->client;
    }

    /** The two panels under the notices, which need PrestaShop's HelperForm and Smarty. */
    protected function renderForm()
    {
        return '[form]';
    }

    protected function renderGeneralForms($force = false)
    {
        return '[forms]';
    }
}

/** One row of Product::getAttributesGroups(). */
function row($ipa, $group, $name, $idValue, $value, array $more = [])
{
    return $more + [
        'id_product_attribute' => $ipa, 'id_attribute_group' => $group, 'group_name' => $name . ' (internal)',
        'public_group_name' => $name, 'id_attribute' => $idValue, 'attribute_name' => $value, 'attribute_color' => '',
        'is_color_group' => 0, 'quantity' => 20, 'reference' => 'SHIRT-' . $ipa, 'minimal_quantity' => 1, 'group_type' => 'select',
    ];
}

const PING = '/integrations/prestashop/ping';
const GRID = '/storefront-pricing/option-grid';

/** A ready module: grid on, key saved, TackQuote has the grid, product 7 with three combinations. */
function module(array $capabilities = ['option_grid'])
{
    foreach (glob(_PS_CACHE_DIR_ . 'tackquotes/*') ?: [] as $file) {
        unlink($file);
    }
    Configuration::reset();
    Configuration::$groupShowsPrices = true;
    Tools::reset();
    CartRule::$runs = 0;
    Product::$priceCalls = [];
    Product::$fields = [];
    Product::$taxExcluded = 0;
    Product::$rate = 1.0;
    Product::$rows = [
        row(11, 1, 'Size', 1, 'S'), row(12, 1, 'Size', 2, 'M'), row(13, 1, 'Size', 1, 'S'),
        row(11, 2, 'Color', 3, 'Navy', ['is_color_group' => 1, 'attribute_color' => '#000080']),
        row(12, 2, 'Color', 3, 'Navy', ['is_color_group' => 1, 'attribute_color' => '#000080']),
        row(13, 2, 'Color', 4, 'Sand', ['is_color_group' => 1, 'attribute_color' => 'url(x)']),
    ];
    foreach (['PS_TAX' => 1, 'PS_STOCK_MANAGEMENT' => 1, 'PS_DISPLAY_QTIES' => 1, 'PS_DISP_UNAVAILABLE_ATTR' => 1, 'PS_ROUND_TYPE' => 1, 'PS_CURRENCY_DEFAULT' => 1] as $key => $value) {
        Configuration::updateValue($key, $value);
    }
    Configuration::updateValue(TackQuotes::CONFIG_API_KEY, 'sk_test');
    Configuration::updateValue(TackQuotes::CONFIG_ENABLE_WIDGET, 1);
    Configuration::updateValue(TackOptionGrid::CONFIG_ENABLED, 1);
    Configuration::updateValue(TackOptionGrid::CONFIG_VISITOR_PRICES, 1);
    $m = new GridTackQuotes();
    $m->context->cart = new StubCart();
    $m->context->cookie = new StubCookie();
    $m->context->link = new GridLink();
    $m->client = new GridClient('https://api.test/v1', 'sk_test', '1.6.0');
    $m->client->answers[PING] = [200, json_encode(['ok' => true, 'capabilities' => $capabilities])];
    $cell = function ($id, $row, $column) {
        return ['id' => $id, 'row' => $row, 'column' => $column, 'group' => null, 'label' => $id, 'min' => 1, 'step' => 1, 'max' => null, 'unitPrice' => 1.23];
    };
    $m->client->answers[GRID] = [200, json_encode(['status' => 'ok', 'grid' => [
        'kind' => 'grid', 'rowAxis' => 'Color', 'columnAxis' => 'Size', 'rows' => ['Navy', 'Sand'], 'columns' => ['S', 'M'],
        'groups' => [], 'cells' => [$cell('11', 0, 0), $cell('12', 0, 1), $cell('13', 1, 0)], 'breaks' => 'each',
    ]])];

    return $m;
}

class GridLink extends StubLink
{
    public function getImageLink($name, $ids, $type = null)
    {
        return 'https://shop.test/' . $ids . '-' . $type . '.jpg';
    }
}

function lines(array $units)
{
    $out = [];
    foreach ($units as $id => $quantity) {
        $out[] = ['id' => (string) $id, 'quantity' => $quantity];
    }

    return json_encode($out);
}

function mounted($m)
{
    return $m->hookDisplayFooterProduct(['product' => new ArrayObject(['id_product' => 7])]) !== '';
}

ob_start(); // quoterequest.php sends a header.
echo "Where a grid appears\n";
check('a ready product gets the element', mounted(module()));
$m = module();
Configuration::updateValue(TackOptionGrid::CONFIG_ENABLED, 0);
check('switched off: nothing, and TackQuote is not asked', !mounted($m) && !$m->client->calls);
$m = module();
Configuration::deleteByName(TackOptionGrid::CONFIG_ENABLED);
check('never set (files copied over an older version): nothing', !mounted($m));
$m = module(['quote_requests']);
check('an older TackQuote without option_grid: nothing', !mounted($m));
mounted($m);
check('the answer is kept, not asked on every page', $m->client->count(PING) === 1);
$m = module();
unset($m->client->answers[PING]);
check('TackQuote away: nothing', !mounted($m));
check('asked again after half an hour', abs(Configuration::get(TackOptionGrid::CONFIG_SUPPORTED_UNTIL) - time() - 1800) < 5);
$m = module();
Configuration::updateValue(TackQuotes::CONFIG_API_KEY, '');
check('no API key: nothing', !mounted($m));
$m = module();
Product::$fields = ['customizable' => 1];
check('a product with customization fields: nothing', !mounted($m));
$m = module();
Product::$fields = ['active' => 0];
check('a disabled product: nothing', !mounted($m));

echo "What is asked and drawn\n";
$m = module();
list($status, $body) = $m->answerOptionGrid('grid', 7, false, '');
$grid = $body['data']['grid'];
$sent = json_decode(json_encode($m->client->calls[1][1]), true);
check('the grid is answered', $status === 200 && $body['data']['status'] === 'ok');
check('five seconds at most for TackQuote', $m->client->calls[1][2] === 5);
check('options and values in the merchant\'s order', $sent['options'] === [['name' => 'Size', 'values' => ['S', 'M']], ['name' => 'Color', 'values' => ['Navy', 'Sand']]]);
check('each combination with its id, reference and values', $sent['variants'][1] === ['id' => '12', 'name' => 'Size: M, Color: Navy', 'values' => ['M', 'Navy'], 'sku' => 'SHIRT-12']);
check('only the fields the route takes', array_keys($sent) === ['options', 'variants']);
check('the shop\'s price with tax, never TackQuote\'s', $grid['cells'][0]['unitPrice'] === 12.0);
check('prices are asked without a cart id', Product::$priceCalls[0]['cart'] === null);
check('visitors see store prices', $body['data']['prices'] === 'store');
check('the shop\'s stock', $grid['cells'][0]['left'] === 20);
check('one picture for each row', $grid['images'] === ['https://shop.test/7-101-small_default.jpg', 'https://shop.test/7-102-small_default.jpg']);
check('only a real color becomes a swatch', (array) $body['data']['swatches'] === ['Navy' => '#000080']);
check('money as the shop writes it', $body['data']['money'] === '$1,234.56');
$m->answerOptionGrid('grid', 7, false, '');
check('the layout is kept for the next shopper', $m->client->count(GRID) === 1);
$m = module();
Product::$taxExcluded = 1;
$body = $m->answerOptionGrid('grid', 7, false, '')[1];
check('a group that sees prices without tax', $body['data']['grid']['cells'][0]['unitPrice'] === 10.0);
$m = module();
$m->client->answers[GRID] = [200, json_encode(['status' => 'none'])];
check('TackQuote says no grid', $m->answerOptionGrid('grid', 7, false, '')[1]['data'] === ['status' => 'none']);
$m = module();
$m->client->answers[GRID] = [403, json_encode(['message' => 'Missing scope storefront:read'])];
$body = $m->answerOptionGrid('grid', 7, false, '')[1];
check('a key without the permission: no grid, and no word of it to the shopper', $body === ['success' => true, 'data' => ['status' => 'none']]);
$m = module();
Product::$rows[0]['reference'] = Product::$rows[3]['reference'] = 'SHIRT';
$m->answerOptionGrid('grid', 7, false, '');
check('the product\'s own reference is not a combination\'s SKU', !isset($m->client->calls[1][1]['variants'][0]['sku']));
$m = module();
Product::$rows = [row(11, 1, 'Size', 1, 'S'), row(12, 1, 'Size', 2, 'S')];
check('two values that read the same: no grid', $m->answerOptionGrid('grid', 7, false, '')[1]['data'] === ['status' => 'none']);
$m = module();
Configuration::updateValue('PS_DISP_UNAVAILABLE_ATTR', 0);
Product::$rows[0]['quantity'] = Product::$rows[3]['quantity'] = 0;
$m->answerOptionGrid('grid', 7, false, '');
check('sold out combinations the theme hides stay out', array_column($m->client->calls[1][1]['variants'], 'id') === ['12', '13']);

echo "The visitor price switch\n";
$m = module();
Configuration::updateValue(TackOptionGrid::CONFIG_VISITOR_PRICES, 0);
$data = $m->answerOptionGrid('grid', 7, false, '')[1]['data'];
check('off: no price anywhere', $data['prices'] === null && !isset($data['grid']['cells'][0]['unitPrice']) && !isset($data['grid']['breaks']) && $data['money'] === '');
$data = $m->answerOptionGrid('check', 7, lines([11 => 12]), '')[1]['data'];
check('off: none when quantities are typed either', !isset($data['lines'][0]['unitPrice']) && !isset($data['total']));
$m->context->customer->stubLogged = true;
check('off: a signed-in customer still sees them', $m->answerOptionGrid('grid', 7, false, '')[1]['data']['prices'] === 'store');
$m = module();
Configuration::deleteByName(TackOptionGrid::CONFIG_VISITOR_PRICES);
check('on when it was never set', $m->answerOptionGrid('grid', 7, false, '')[1]['data']['prices'] === 'store');
$m = module();
Configuration::$groupShowsPrices = false;
$data = $m->answerOptionGrid('grid', 7, false, '')[1]['data'];
check('a group that may not see prices sees none and cannot buy', $data['prices'] === null && $data['cart'] === false);

echo "Quantity discounts follow the shop's setting\n";
foreach ([[0, 'together', [9.0, 9.0], 'products'], [1, 'each', [10.0, 10.0], 'combinations']] as $case) {
    $m = module();
    Product::$taxExcluded = 1;
    Configuration::updateValue('PS_QTY_DISCOUNT_ON_COMBINATION', $case[0]);
    check('based on ' . $case[3] . ': said so', $m->answerOptionGrid('grid', 7, false, '')[1]['data']['grid']['breaks'] === $case[1]);
    $data = $m->answerOptionGrid('check', 7, lines([11 => 6, 12 => 6]), '')[1]['data'];
    check('based on ' . $case[3] . ': 6 + 6 units', array_column($data['lines'], 'unitPrice') === $case[2]);
}
$m = module();
Product::$taxExcluded = 1;
Configuration::updateValue('PS_QTY_DISCOUNT_ON_COMBINATION', 1);
$m->context->cart->id = 5;
$m->context->cart->units = [11 => 6];
$data = $m->answerOptionGrid('check', 7, lines([11 => 6, 12 => 6]), '')[1]['data'];
check('units already in the cart count', array_column($data['lines'], 'unitPrice') === [9.0, 10.0]);
check('another product\'s units do not', $data['cart']['count'] === 6);
check('the total', $data['total'] === 114.0);

echo "The shop's own limits\n";
$m = module();
$m->context->cart->id = 5;
$m->context->cart->units = [11 => 15];
$data = $m->answerOptionGrid('check', 7, lines([11 => 6]), '')[1]['data'];
check('stock counts what the cart holds', $data['problems'][0]['code'] === 'INSUFFICIENT_STOCK' && $data['problems'][0]['limit'] === 5 && $data['problems'][0]['blocks'] === 'cart');
Configuration::updateValue('PS_DISPLAY_QTIES', 0);
$data = $m->answerOptionGrid('check', 7, lines([11 => 6]), '')[1]['data'];
check('no number where the shop hides quantities', !isset($data['problems'][0]['limit']));
$m = module();
Product::$fields = ['out_of_stock' => 1];
check('back orders allowed: no stock problem', $m->answerOptionGrid('check', 7, lines([11 => 600]), '')[1]['data']['problems'] === []);
$m = module();
Product::$rows[0]['minimal_quantity'] = Product::$rows[3]['minimal_quantity'] = 5;
$data = $m->answerOptionGrid('check', 7, lines([11 => 2]), '')[1]['data'];
check('the combination\'s minimum', $data['problems'][0]['code'] === 'MIN_ORDER_QTY' && $data['problems'][0]['use'] === 5);
$m = module();
$data = $m->answerOptionGrid('check', 7, lines([99 => 2]), '')[1]['data'];
check('another product\'s combination blocks everything', $data['problems'][0]['code'] === 'NOT_AVAILABLE' && $data['problems'][0]['blocks'] === 'all');
$m = module();
Configuration::set('PS_CATALOG_MODE', 1);
$data = $m->answerOptionGrid('check', 7, lines([11 => 2]), '')[1]['data'];
check('catalog and quote-only mode: quote only', $data['problems'][0]['code'] === 'CART_NOT_AVAILABLE');
$m = module();
rules($m, ['min' => 6, 'step' => 6, 'max' => 24]);
Product::$rows[0]['quantity'] = Product::$rows[3]['quantity'] = 0;
$m->answerOptionGrid('grid', 7, false, '');
$data = $m->answerOptionGrid('check', 7, lines([11 => 2]), '')[1]['data'];
check('the seller\'s rule first, one sentence for a box', array_column($data['problems'], 'code') === ['ORDER_MULTIPLE']);
$m = module();
Product::$rows[0]['quantity'] = Product::$rows[3]['quantity'] = 0;
unset($m->client->answers[GRID]);
$data = $m->answerOptionGrid('check', 7, lines([11 => 2]), '')[1]['data'];
check('TackQuote away: the shop\'s prices and rules still answer', $data['lines'][0]['unitPrice'] === 12.0 && $data['problems'][0]['code'] === 'SOLD_OUT');
$m = module();
$many = array_fill(1, 101, 1);
$data = $m->answerOptionGrid('check', 7, lines($many), '')[1]['data'];
check('more than 100 boxes are told so, not cut off', $data['problems'][0]['code'] === 'TOO_MANY_LINES' && $m->client->count(GRID) === 0);

echo "What TackQuote is asked\n";
/** Give combination 11, or the whole grid, the seller's rules. */
function rules($m, array $cell, array $grid = [])
{
    $answer = json_decode($m->client->answers[GRID][1], true);
    $answer['grid'] = $grid + $answer['grid'];
    $answer['grid']['cells'][0] = $cell + $answer['grid']['cells'][0];
    $m->client->answers[GRID][1] = json_encode($answer);
}
function told($m, array $units)
{
    return array_map(function ($p) {
        return [$p['id'], $p['code'], isset($p['limit']) ? $p['limit'] : null, isset($p['use']) ? $p['use'] : null];
    }, $m->answerOptionGrid('check', 7, lines($units), '')[1]['data']['problems']);
}
/** Every kept layout is past its time. */
function expire()
{
    foreach (glob(_PS_CACHE_DIR_ . 'tackquotes/grid-*') as $file) {
        file_put_contents($file, json_encode(['until' => 1] + json_decode(file_get_contents($file), true)));
    }
}
$m = module();
rules($m, ['min' => 12, 'step' => 6, 'max' => 18]);
$m->answerOptionGrid('grid', 7, false, '');
check('the layout holds the seller\'s rules', told($m, [11 => 5]) === [['11', 'ORDER_MULTIPLE', 6, 12]]
    && told($m, [11 => 6]) === [['11', 'MIN_ORDER_QTY', 12, 12]] && told($m, [11 => 12]) === [] && told($m, [12 => 1]) === []);
Product::$fields = ['out_of_stock' => 1];
check('and its largest number', told($m, [11 => 24]) === [['11', 'MAX_ORDER_QTY', 18, 18]] && told($m, [11 => 20]) === [['11', 'ORDER_MULTIPLE', 6, 18]]);
$m = module();
rules($m, [], ['minTotal' => 4, 'maxTotal' => 10]);
$m->answerOptionGrid('grid', 7, false, '');
check('and the totals across all options', told($m, [11 => 1, 12 => 2]) === [[null, 'MIN_PARENT_QTY', 4, null]]
    && told($m, [11 => 6, 12 => 6]) === [[null, 'MAX_PARENT_QTY', 10, null]] && told($m, [11 => 2, 12 => 2]) === []);
expire();
for ($i = 1; $i < 60; ++$i) {
    told($m, [11 => $i]);
}
check('typed numbers never reach TackQuote, an old layout still speaks', $m->client->count(GRID) === 1 && told($m, [11 => 1])[0][1] === 'MIN_PARENT_QTY');
$m = module();
told($m, [11 => 1]);
check('not without a layout either', $m->client->count(GRID) === 0);
$m = module();
$m->client->answers[GRID] = [500, ''];
for ($i = 0; $i < 5; ++$i) {
    $m->answerOptionGrid('grid', 7, false, '');
}
check('no answer: not asked again on the next page', $m->client->count(GRID) === 1);
$m = module();
for ($i = 0; $i < 90; ++$i) {
    Product::$rows[0]['attribute_name'] = Product::$rows[2]['attribute_name'] = 'S' . $i;
    $m->answerOptionGrid('grid', 7, false, '');
}
check('a robot walking through products stops at 60 calls in five minutes', $m->client->count(GRID) === 60);
$m = module();
$m->answerOptionGrid('grid', 7, false, '');
expire();
file_put_contents(glob(_PS_CACHE_DIR_ . 'tackquotes/asked-*')[0], json_encode(['until' => time() + 60, 'asked' => 60]));
check('and shoppers keep the layouts there are', $m->answerOptionGrid('grid', 7, false, '')[1]['data']['status'] === 'ok' && $m->client->count(GRID) === 1);
file_put_contents(glob(_PS_CACHE_DIR_ . 'tackquotes/asked-*')[0], json_encode(['until' => time(), 'asked' => 60]));
$m->answerOptionGrid('grid', 7, false, '');
check('until the five minutes are over', $m->client->count(GRID) === 2);
$kept = json_decode(file_get_contents(glob(_PS_CACHE_DIR_ . 'tackquotes/grid-*')[0]), true);
check('a layout is kept 30 minutes', abs($kept['until'] - time() - 1800) < 5);
expire();
Configuration::updateValue(TackOptionGrid::CONFIG_SUPPORTED_UNTIL, '1');
$m->client->answers = [];
$asked = [$m->client->count(PING), $m->client->count(GRID)];
for ($i = 0; $i < 3; ++$i) {
    $got = $m->answerOptionGrid('grid', 7, false, '')[1];
}
check('TackQuote away: the old layout stays in use, and is asked for once', isset($got['data']['status']) && $got['data']['status'] === 'ok'
    && [$m->client->count(PING), $m->client->count(GRID)] === [$asked[0] + 1, $asked[1] + 1]);

echo "Adding to the cart\n";
$m = module();
check('a wrong token adds nothing', $m->answerOptionGrid('add', 7, lines([11 => 2]), 'x')[0] === 403 && !$m->context->cart->units);
$m->context->cookie->here = false;
check('a visitor without a cookie (a robot) gets no cart', $m->answerOptionGrid('add', 7, lines([11 => 2]), 'front-token')[0] === 403 && !$m->context->cart->id);
$m->context->cookie->here = true;
$m->context->cart->answers = [12 => -1, 13 => false];
$data = $m->answerOptionGrid('add', 7, lines([11 => 2, 12 => 3, 13 => 1]), 'front-token')[1]['data'];
check('only what the cart took is called added', $data['added'] === ['11'] && $data['refused'] === ['12', '13'] && $m->context->cart->units === [11 => 2]);
check('each refusal has a plain reason', count((array) $data['reasons']) === 2 && strpos(implode('', (array) $data['reasons']), '-1') === false);
check('a reason is a whole sentence', array_filter((array) $data['reasons'], function ($said) {
    return substr($said, -1) !== '.';
}) === []);
check('a new cart is remembered', $m->context->cookie->id_cart === 5);
check('cart rules run once for the whole press', CartRule::$runs === 2);
$m = module();
Configuration::set('PS_CATALOG_MODE', 1);
$data = $m->answerOptionGrid('add', 7, lines([11 => 2]), 'front-token')[1]['data'];
check('catalog and quote-only mode: nothing is added', $data['added'] === [] && !$m->context->cart->id);

echo "The quote request\n";
$m = module();
$got = $m->optionGridQuoteLines(7, lines([11 => 6, 12 => 6]));
check('a line for each combination, options in the name', $got[0]['name'] === 'Work shirt (Size: S, Color: Navy)' && $got[0]['sku'] === 'SHIRT-11' && $got[0]['quantity'] === 6);
check('the shop\'s price without tax at that quantity', $got[0]['unitPrice'] === 9.0);
check('no product id: TackQuote would overwrite the synced product', !isset($got[0]['externalProductId']));
check('another product\'s combination is refused', $m->optionGridQuoteLines(7, lines([11 => 1, 99 => 1])) === []);
Configuration::updateValue(TackOptionGrid::CONFIG_ENABLED, 0);
check('grid off: refused', $m->optionGridQuoteLines(7, lines([11 => 1])) === []);

echo "A second currency\n";
class ModuleFrontController
{
    public $module;
    public $context;
}
require_once __DIR__ . '/../controllers/front/quoterequest.php';
class SingleProductRequest extends TackQuotesQuoteRequestModuleFrontController
{
    public $error;

    public function line($m, $quantity = 1)
    {
        $this->module = $m;
        $this->context = $m->context;
        $this->context->language = (object) ['id' => 1];
        $lines = $this->buildLineItems(7, $quantity);

        return $lines === null ? null : $lines[0];
    }

    public function post($m)
    {
        $this->module = $m;
        $this->context = $m->context;
        $this->error = null;
        Tools::$request += ['ajax' => '1', 'email' => 'a@b.test', 'product_id' => '7', 'quantity' => '1'];
        $this->postProcess();

        return $this->error;
    }

    public function ajaxRender()
    {
    }

    protected function jsonError($message, $httpCode = 400)
    {
        $this->error = [$httpCode, $message];
    }
}
$m = module();
Product::$rows = [];
$got = (new SingleProductRequest())->line($m);
check('the shop\'s own currency: the product id goes with the price', $got['unitPrice'] === 10.0 && $got['externalProductId'] === '7');
$m = module();
Product::$rows = [];
$m->context->currency = (object) ['id' => 2, 'iso_code' => 'EUR'];
Product::$rate = 0.5;
$got = (new SingleProductRequest())->line($m);
check('another currency: its price, and the synced product keeps its own', $got['unitPrice'] === 5.0 && $got['sku'] === 'SHIRT' && !isset($got['externalProductId']));
$m = module();
$m->context->currency = (object) ['id' => 2, 'iso_code' => 'EUR'];
Product::$rate = 0.5;
check('the grid sends the same currency', $m->optionGridQuoteLines(7, lines([11 => 1]))[0]['unitPrice'] === 5.0);

echo "The product's own button, with combinations\n";
$chosen = function ($group, $quantity = 1, $rows = null) {
    $m = module();
    Configuration::updateValue(TackOptionGrid::CONFIG_ENABLED, 0);
    Product::$rows = $rows === null ? Product::$rows : $rows;
    Tools::$request = ['group' => $group];

    return (new SingleProductRequest())->line($m, $quantity);
};
check('the chosen combination: its SKU and its options, grid on or off',
    $chosen(['2' => '4', '1' => '1']) === ['name' => 'Work shirt (Size: S, Color: Sand)', 'quantity' => 1, 'unitPrice' => 10.0, 'sku' => 'SHIRT-13']);
$chosen(['1' => '2', '2' => '3'], 12);
$call = end(Product::$priceCalls);
check('its own price, at this quantity', $call['ipa'] === 12 && $call['quantity'] === 12 && $chosen(['1' => '2', '2' => '3'], 12)['unitPrice'] === 9.0);
check('no product id, as the grid', !isset($chosen(['1' => '1', '2' => '3'])['externalProductId']));
check('the product\'s own reference is no combination\'s', !isset($chosen(['1' => '1'], 1, [row(11, 1, 'Size', 1, 'S', ['reference' => 'SHIRT'])])['sku']));
foreach (['nothing' => false, 'one of two' => ['1' => '1'], 'not a pair of this product' => ['1' => '2', '2' => '4'], 'junk' => ['1' => ['1'], '2' => '3']] as $what => $group) {
    check($what . ' chosen: no line', $chosen($group) === null);
}
$m = module();
Tools::$request = ['group' => ['1' => '1']];
check('and the shopper is asked to choose', (new SingleProductRequest())->post($m) === [400, 'Choose the options of this product first.']);
Tools::reset();

echo "Posted lines\n";
check('junk is dropped, repeats add up', TackOptionGrid::parseLines('[{"id":"11","quantity":2},{"id":"11","quantity":3},{"id":"x","quantity":1},{"id":"12","quantity":-4},7]') === [11 => 5]);
check('not JSON', TackOptionGrid::parseLines('lines') === [] && TackOptionGrid::parseLines(['a']) === []);
check('an oversized body', TackOptionGrid::parseLines('[' . str_repeat(' ', 70000) . ']') === []);

echo "Scripts and styles of this version, not of the one before\n";
define('_PS_THEME_DIR_', _PS_CACHE_DIR_ . 'theme/');
define('_PS_PARENT_THEME_DIR_', '');
/** What the product page registers: [style, form script, grid script], each [path, params]. */
function assets($core, array $settings = [], $rtl = false)
{
    $m = module();
    GridTackQuotes::$core = $core;
    foreach ($settings as $name => $value) {
        Configuration::updateValue($name, $value);
    }
    $m->context->language = (object) ['id' => 1, 'is_rtl' => $rtl];
    $m->context->controller = new ProductController();
    $m->hookDisplayHeader([]);

    return array_values($m->context->controller->assets);
}
/** The file names registered on a page of this kind. */
function assetsOn($page, $auth = false, $ready = true)
{
    $m = module();
    if (!$ready) {
        Configuration::updateValue(TackQuotes::CONFIG_API_KEY, '');
    }
    $m->context->language = (object) ['id' => 1, 'is_rtl' => false];
    $m->context->controller = new StubFrontController($page);
    $m->context->controller->auth = $auth;
    $m->hookDisplayHeader([]);

    return array_map(function ($asset) {
        return basename($asset[0]);
    }, array_values($m->context->controller->assets));
}
foreach (['category', 'search', 'index', 'cms', 'cart', ''] as $page) {
    check('a quick view on ' . ($page ?: 'a module page') . ' has the button\'s style and script, not the grid\'s', assetsOn($page) === ['tackquotes.css', 'tackquotes.js']);
}
check('checkout and account pages carry nothing', assetsOn('order') === [] && assetsOn('authentication') === [] && assetsOn('my-account', true) === []);
check('nor do lists of a shop without the button', assetsOn('category', false, false) === []);
$version = module()->version;
$files = ['css/tackquotes.css', 'js/tackquotes.js', 'js/option-grid.js'];
$plain = array_map(function ($file) {
    return ['modules/tackquotes/views/' . $file, []];
}, $files);
$option = array_map(function ($file) use ($version) {
    return ['modules/tackquotes/views/' . $file, ['version' => $version]];
}, $files);
$address = array_map(function ($file) use ($version) {
    return [module()->getPathUri() . 'views/' . $file . '?v=' . $version, ['server' => 'remote']];
}, $files);
foreach (['8.0.0', '8.2.7', '9.2.2'] as $core) {
    check($core . ': every file with the version option', assets($core) === $option);
}
foreach (['1.7.5.0', '1.7.8.11'] as $core) {
    check($core . ', without that option: every file by its versioned address', assets($core) === $address);
}
foreach (['1.7.8.11', '8.0.0', '9.2.2'] as $core) {
    check($core . ', combined files: the plain path, which PrestaShop can read', assets($core, ['PS_JS_THEME_CACHE' => 1, 'PS_CSS_THEME_CACHE' => 1]) === $plain);
    $got = assets($core, ['PS_JS_THEME_CACHE' => 1]);
    check($core . ', only scripts combined: the style keeps its version', $got[0] !== $plain[0] && $got[1] === $plain[1] && $got[2] === $plain[2]);
}
$got = assets('1.7.8.11', [], true);
check('1.7, right to left: PrestaShop picks the mirrored style itself', $got[0] === $plain[0] && $got[1] === $address[1]);
mkdir(_PS_THEME_DIR_ . 'modules/tackquotes/views/js', 0777, true);
touch(_PS_THEME_DIR_ . 'modules/tackquotes/views/js/tackquotes.js');
$got = assets('1.7.8.11');
check("1.7: a theme's own copy of a file is still used", $got[0] === $address[0] && $got[1] === $plain[1] && $got[2] === $address[2]);
unlink(_PS_THEME_DIR_ . 'modules/tackquotes/views/js/tackquotes.js');
foreach (['modules/tackquotes/views/js', 'modules/tackquotes/views', 'modules/tackquotes', 'modules', ''] as $dir) {
    rmdir(_PS_THEME_DIR_ . $dir);
}
mounted($m = module());
check('the shared grid file too', substr($m->context->smarty->assigned['tackquotes_grid_script'], -strlen($version) - 3) === '?v=' . $version);
// PrestaShop runs the scripts of the versions in between only, so each release brings its own.
require_once __DIR__ . '/../upgrade/upgrade-' . $version . '.php';
$upgrade = 'upgrade_module_' . str_replace('.', '_', $version);
check('the update makes PrestaShop combine its files again', $upgrade($m) === true && Media::$cleared === 1);

echo "The grid's text in the grid's color\n";
$css = file_get_contents(__DIR__ . '/../views/css/tackquotes.css');
preg_match('/^(\S+) p(:not[^{]*)\{\s*color: inherit;/m', $css, $m);
check('a theme that colors paragraphs does not color the grid, but messages keep their color', isset($m[2])
    && trim($m[2]) === ':not(.tq-og__bad):not(.tq-og__good):not(.tq-og__warn)');
// The shared script sets host.className when it draws, so only an attribute of our element survives.
$drawn = file_get_contents(__DIR__ . '/../views/js/shared/option-grid.js');
$element = file_get_contents(__DIR__ . '/../views/templates/hook/option_grid.tpl');
check('the rule still finds the grid after the script has drawn it', strpos($drawn, "host.className = 'tq-og';") !== false
    && preg_match('/^\[(data-[a-z-]+)\]$/', $m[1] ?? '', $by) === 1
    && strpos($element, $by[1] . '=') !== false
    && strpos($drawn, "removeAttribute('" . $by[1]) === false);

echo "The shared grid file\n";
$shared = file_get_contents(__DIR__ . '/../views/js/shared/option-grid.js');
// The same bytes as TackQuote's packages/widget/src/platforms/bigcommerce-option-grid.js.
// Never edit the copy: copy the file again and put its new hash here.
check('byte for byte the shared grid', hash('sha256', $shared) === 'a0ca72f042a1ba00f5c6c2509b7284047933db645749f546473c0dade7d3203f');
$m = module();
$text = $m->optionGrid()->text();
preg_match_all('/tackquote\.widget\.[a-z_]+/', $shared, $keys);
$missing = array_diff(array_unique($keys[0]), array_keys($text));
check('every sentence the grid asks for is here' . ($missing ? ': ' . implode(', ', $missing) : ''), !$missing);
check('no sentence nobody asks for', !array_diff(array_keys($text), $keys[0]));
check('plain words: no long dashes', !preg_match('/\x{2013}|\x{2014}/u', implode('', $text)));

echo "The key is all that is missing\n";
function settingsPage($m)
{
    $page = $m->getContent();
    return [strpos($page, 'WARN:The size and color grid is switched on') !== false, $page];
}
$m = module(['lifecycle', 'option_grid_needs_key']);
check('no grid on the product page', !mounted($m));
list($told, $page) = settingsPage($m);
check('the settings page says to make a new key, with both permissions', $told
    && strpos($page, 'create a new key with the permissions &quot;Quotes: Write&quot; and &quot;Storefront: Read&quot;') !== false);
check('it does not name Connect, which PrestaShop does not have', strpos($page, 'press Connect') === false);
check('TackQuote was asked once for both', $m->client->count(PING) === 1);
$m->client->answers[PING] = [200, json_encode(['ok' => true, 'capabilities' => ['option_grid']])];
Tools::$request = ['submitTackQuotesTestConnection' => 1];
check('Test connection asks again: a key that may use it ends the message', !settingsPage($m)[0] && mounted($m));
foreach (['the grid works' => ['option_grid'], 'an older TackQuote, or an ended subscription' => ['lifecycle']] as $label => $capabilities) {
    check('nothing is said: ' . $label, !settingsPage(module($capabilities))[0]);
}
$m = module(['option_grid_needs_key']);
$m->client->answers = [];
check('nothing is said: TackQuote is away', !settingsPage($m)[0]);
$m = module(['option_grid_needs_key']);
settingsPage($m);
$m->client->answers = [];
Configuration::updateValue(TackOptionGrid::CONFIG_SUPPORTED_UNTIL, '1');
check('nothing is said: TackQuote went away since', !settingsPage($m)[0] && !mounted($m));
$m = module(['option_grid_needs_key']);
Configuration::updateValue(TackOptionGrid::CONFIG_ENABLED, 0);
check('nothing is said while the grid is off', !settingsPage($m)[0] && $m->client->count(PING) === 0);
$m = module(['option_grid_needs_key']);
Configuration::updateValue(TackQuotes::CONFIG_API_KEY, '');
check('nothing is said without a key', !settingsPage($m)[0] && $m->client->count(PING) === 0);

echo "Install, settings, upgrade\n";
require_once __DIR__ . '/../upgrade/upgrade-1.7.0.php';
Configuration::reset();
$m = new GridTackQuotes();
check('an upgrade leaves the grid off and prices on', upgrade_module_1_7_0($m) && in_array('displayFooterProduct', $m->registeredHooks, true)
    && !TackOptionGrid::isEnabled() && Configuration::get(TackOptionGrid::CONFIG_VISITOR_PRICES) === 1);
$source = file_get_contents(__DIR__ . '/../tackquotes.php');
check('uninstall removes every setting', substr_count($source, 'deleteByName(TackOptionGrid::') === 4);

foreach (glob(_PS_CACHE_DIR_ . 'tackquotes/*') ?: [] as $file) {
    unlink($file);
}
@rmdir(_PS_CACHE_DIR_ . 'tackquotes');
@rmdir(_PS_CACHE_DIR_);
echo PHP_EOL . $passed . ' passed, ' . count($failures) . ' failed' . PHP_EOL;
exit($failures ? 1 : 0);
