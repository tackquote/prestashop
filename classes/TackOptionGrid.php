<?php

/**
 * The size and color grid on the product page: a quantity for each combination, then all
 * of them into the cart, or into one quote request, at once.
 *
 * Who answers what. PrestaShop answers everything about money: its cart charges its own
 * prices, so the grid shows those and TackQuote is never asked for one (no buyer email is
 * sent, and without it the route returns no price). TackQuote
 * (`POST /storefront-pricing/option-grid`) says how the combinations lie in a grid and the
 * seller's smallest quantity, step and largest.
 *
 * Quantity discounts follow Shop Parameters > Product Settings > "Quantity discounts based
 * on" (PS_QTY_DISCOUNT_ON_COMBINATION): products = every combination in the cart counts
 * together, combinations = each on its own (SpecificPrice::getSpecificPrice(), the same in
 * 1.7.5.0, 8.2.0 and 9.0.0).
 *
 * `views/js/shared/option-grid.js` is a byte for byte copy of the grid TackQuote's other
 * storefronts use (tests/OptionGridTest.php pins its hash); `views/js/option-grid.js` hands
 * it this shop's data. Nothing is asked until the shopper is about to see the grid, and if
 * anything is missing the page stays as it was.
 *
 * @license GPL-2.0-or-later
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class TackOptionGrid
{
    /** Show the grid on products with combinations. Default off. */
    const CONFIG_ENABLED = 'TACKQUOTES_OPTION_GRID';
    /** Show the shop's prices in the grid to visitors who are not signed in. Default on. */
    const CONFIG_VISITOR_PRICES = 'TACKQUOTES_GRID_VISITOR_PRICES';
    /** The last answer to "does this TackQuote have the grid" (1 or 0) and its expiry. */
    const CONFIG_SUPPORTED = 'TACKQUOTES_GRID_SUPPORTED';
    const CONFIG_SUPPORTED_UNTIL = 'TACKQUOTES_GRID_SUPPORTED_UNTIL';

    const CAPABILITY = 'option_grid';

    /** Listed instead of CAPABILITY when only the API key is in the way: it lacks `storefront:read`. */
    const CAPABILITY_NEEDS_KEY = 'option_grid_needs_key';

    /** What CONFIG_SUPPORTED holds: no grid, the grid, or a grid this key may not use. */
    const SUPPORT_NO = 0;
    const SUPPORT_YES = 1;
    const SUPPORT_NEEDS_KEY = 2;
    const PATH = '/storefront-pricing/option-grid';
    const TIMEOUT = 5;

    /** The route's own bounds. */
    const MIN_VARIANTS = 2;
    const MAX_VARIANTS = 500;
    const MAX_OPTIONS = 10;
    const MAX_LINES = 100;
    const MAX_QUANTITY = 100000;

    /**
     * Any visitor can open the grid, so TackQuote is asked about the PRODUCT, never about what
     * a shopper types. A product changed here is asked
     * about again at once; a rule changed in TackQuote shows within TTL_LAYOUT.
     */
    const TTL_SUPPORTED = 3600;
    const TTL_LAYOUT = 1800;
    /** Seconds until asking again: after "no grid route here", and after no answer. */
    const TTL_UNSUPPORTED = 1800;
    const TTL_FAILED = 300;
    /** Layouts the whole store may ask for, whoever causes it, in so many seconds. */
    const ASKS = 60;
    const ASKS_SECONDS = 300;

    /** @var Context */
    private $context;

    /** @var TackApiClient */
    private $client;

    /**
     * @param Context $context
     * @param TackApiClient $client
     */
    public function __construct($context, $client)
    {
        $this->context = $context;
        $this->client = $client;
    }

    /** @return bool */
    public static function isEnabled()
    {
        return (bool) (int) Configuration::get(self::CONFIG_ENABLED);
    }

    /**
     * Does this TackQuote have the grid route? Its ping says so. Asked once an hour,
     * and every half hour while it is not there. No answer at all changes nothing: a grid
     * that was there stays.
     *
     * @return bool
     */
    public function isSupported()
    {
        return $this->support() === self::SUPPORT_YES;
    }

    /**
     * Is the API key all that is missing? True only when TackQuote says so, never for no
     * answer. For the settings page; the storefront shows no grid then.
     *
     * @return bool
     */
    public function needsKey()
    {
        return $this->support() === self::SUPPORT_NEEDS_KEY;
    }

    /** @return int one of the SUPPORT_ values */
    private function support()
    {
        $kept = (int) Configuration::get(self::CONFIG_SUPPORTED);
        if ((int) Configuration::get(self::CONFIG_SUPPORTED_UNTIL) > time()) {
            return $kept;
        }
        $capabilities = $this->client->capabilities();
        if (!is_array($capabilities)) {
            $support = $kept === self::SUPPORT_YES ? self::SUPPORT_YES : self::SUPPORT_NO;
        } elseif (in_array(self::CAPABILITY, $capabilities, true)) {
            $support = self::SUPPORT_YES;
        } else {
            $support = in_array(self::CAPABILITY_NEEDS_KEY, $capabilities, true) ? self::SUPPORT_NEEDS_KEY : self::SUPPORT_NO;
        }
        Configuration::updateValue(self::CONFIG_SUPPORTED, $support);
        Configuration::updateValue(
            self::CONFIG_SUPPORTED_UNTIL,
            (string) (time() + (is_array($capabilities) && $support === self::SUPPORT_YES ? self::TTL_SUPPORTED : self::TTL_UNSUPPORTED))
        );

        return $support;
    }

    /** Ask again on the next page: the key or the address changed. */
    public static function forgetSupport()
    {
        Configuration::updateValue(self::CONFIG_SUPPORTED_UNTIL, '0');
    }

    /**
     * The product, when this visitor may have a grid for it.
     *
     * @param int $idProduct
     *
     * @return Product|null
     */
    public function product($idProduct)
    {
        $idProduct = (int) $idProduct;
        if ($idProduct < 1) {
            return null;
        }
        $product = new Product($idProduct, true, (int) $this->context->language->id);

        return $this->possible($product) ? $product : null;
    }

    /**
     * Combinations are always chosen from lists (dropdown, radio, color), so each is one
     * box. A product that also takes the shopper's own text or file (`customizable`), and
     * a pack, keep the theme's form.
     *
     * @param Product $product
     *
     * @return bool
     */
    private function possible($product)
    {
        return Validate::isLoadedObject($product)
            && (bool) $product->active
            && $product->checkAccess((int) $this->customerId())
            && !(int) $product->customizable
            && !Pack::isPack((int) $product->id);
    }

    // ── The three questions ─────────────────────────────────────────────────

    /**
     * Everything the script needs to draw the grid, or null for no grid.
     *
     * @param Product $product
     *
     * @return array|null
     */
    public function describe($product)
    {
        $options = $this->optionsOf($product);
        if ($options === null) {
            return null;
        }
        $answer = $this->layout((int) $product->id, $options);
        if (!isset($answer['grid']['cells']) || !is_array($answer['grid']['cells']) || !$answer['grid']['cells']) {
            return null;
        }

        $grid = $answer['grid'];
        $shown = $this->pricesShown($product);
        foreach ($grid['cells'] as $i => $cell) {
            $id = isset($cell['id']) ? (int) $cell['id'] : 0;
            if (!isset($options['combinations'][$id])) {
                return null;
            }
            $combination = $options['combinations'][$id];
            // TackQuote is not asked for a price; should one ever come, it is not this shop's.
            unset($cell['unitPrice'], $cell['accountPrice']);
            $cell['sku'] = $combination['reference'];
            $price = $shown ? $this->priceOf($product, $id, 1, $this->pricesWithTax()) : null;
            if ($price !== null) {
                $cell['unitPrice'] = $price;
            }
            $grid['cells'][$i] = array_merge($cell, $this->stockShown($product, $combination['stock']));
        }
        unset($grid['breaks']);
        if ($shown && $this->hasQuantityDiscounts($product)) {
            $grid['breaks'] = $this->countsTogether() ? 'together' : 'each';
        }
        $grid['currency'] = (string) $this->context->currency->iso_code;
        $images = $this->imagesOf($product, $grid);
        if ($images) {
            $grid['images'] = $images;
        }

        return [
            'status' => 'ok',
            'grid' => $grid,
            'name' => (string) $product->name,
            'prices' => $shown ? 'store' : null,
            'noPrice' => $this->isSignedIn() || self::visitorPrices() ? 'quote' : 'sign_in',
            'cart' => $this->canBuy($product),
            'swatches' => $options['swatches'],
            'money' => $shown ? $this->formatPrice(1234.56) : '',
            'token' => (string) Tools::getToken(false),
            'text' => $this->text(),
        ];
    }

    /**
     * The typed boxes priced and checked. Adds nothing anywhere. The shop's own prices and
     * rules still answer while TackQuote is away.
     *
     * @param Product $product
     * @param array<int, int> $lines combination id => units
     *
     * @return array|null null when the product no longer has a grid
     */
    public function evaluate($product, array $lines)
    {
        $inCart = $this->cartUnits($product);
        $out = ['lines' => [], 'problems' => [], 'notes' => [], 'cart' => self::cartAnswer($inCart)];
        if (!$lines) {
            return $out;
        }
        if (count($lines) > self::MAX_LINES) {
            foreach ($lines as $id => $quantity) {
                $out['lines'][] = ['id' => (string) $id, 'quantity' => $quantity];
            }
            $out['problems'][] = [
                'id' => null,
                'code' => 'TOO_MANY_LINES',
                'message' => strtr($this->say($this->trans('Fill in at most {count} options at a time.', [], 'Modules.Tackquotes.Shop')), ['{count}' => (string) self::MAX_LINES]),
                'blocks' => 'all',
            ];

            return $out;
        }
        $options = $this->optionsOf($product);
        if ($options === null) {
            return null;
        }

        $layout = $this->layout((int) $product->id, $options, false);
        if (isset($layout['status']) && $layout['status'] === 'none') {
            return null;
        }
        $problems = isset($layout['grid']) && is_array($layout['grid']) ? $this->rulesBroken($layout['grid'], $lines) : [];
        $judged = array_filter(array_column($problems, 'id'));

        $shown = $this->pricesShown($product);
        $withTax = $this->pricesWithTax();
        $total = 0.0;
        $unpriced = 0;
        foreach ($lines as $id => $quantity) {
            $line = ['id' => (string) $id, 'quantity' => $quantity];
            $price = $shown && isset($options['combinations'][$id])
                ? $this->priceOf($product, $id, $this->countedUnits($id, $lines, $inCart), $withTax)
                : null;
            if ($price !== null) {
                $line['unitPrice'] = $price;
                $line['lineTotal'] = $this->lineTotal($price, $quantity);
                $total += $line['lineTotal'];
            } else {
                ++$unpriced;
            }
            $out['lines'][] = $line;
        }
        foreach ($this->storeProblems($product, $lines, $options['combinations'], $inCart) as $problem) {
            // One sentence for a box: the seller's rule first.
            if (!in_array($problem['id'], $judged, true)) {
                $problems[] = $problem;
            }
        }
        $out['problems'] = $problems;
        if ($shown) {
            $out['unpriced'] = $unpriced;
            if ($unpriced === 0) {
                $out['total'] = $total;
            }
        }

        return $out;
    }

    /**
     * Put the lines in the shop's cart, with the checks CartController makes for one
     * product: the combination's stock, then its minimum counting what the cart holds.
     *
     * @param Product $product
     * @param array<int, int> $lines combination id => units
     *
     * @return array{added: string[], refused: string[], reasons: array<string, string>, cart: array}
     */
    public function add($product, array $lines)
    {
        $out = ['added' => [], 'refused' => [], 'reasons' => []];
        $options = $this->optionsOf($product);
        $combinations = $options === null ? [] : $options['combinations'];
        $problems = [];
        foreach ($this->storeProblems($product, $lines, $combinations, $this->cartUnits($product)) as $problem) {
            $problems[(int) $problem['id']] = $problem;
        }
        $cart = $this->context->cart;
        foreach ($lines as $id => $quantity) {
            if (!isset($problems[$id])) {
                if (!$cart->id) {
                    $cart->add();
                    if ($cart->id) {
                        $this->context->cookie->id_cart = (int) $cart->id;
                    }
                }
                // Cart::updateQty(): true, false (refused) or -1 (below the minimum). Its own
                // stock check stays on; cart rules are applied once, below.
                if ($cart->id && $cart->updateQty($quantity, (int) $product->id, $id, false, 'up', 0, null, false) === true) {
                    $out['added'][] = (string) $id;
                    continue;
                }
            }
            $out['refused'][] = (string) $id;
            $out['reasons'][(string) $id] = $this->reason(isset($problems[$id]) ? $problems[$id] : null);
        }
        if ($out['added']) {
            CartRule::autoRemoveFromCart($this->context);
            CartRule::autoAddToCart($this->context);
        }
        $out['reasons'] = (object) $out['reasons'];
        $out['cart'] = self::cartAnswer($this->cartUnits($product));

        return $out;
    }

    /**
     * Lines for one TackQuote quote request. The price is the shop's own, without tax, at
     * the quantity this request reaches.
     *
     * No `externalProductId`: TackQuote would take the line for the product itself and
     * write this line's name and price over the synced one. The product's own reference is
     * not a combination's SKU either, so it is only in the name when that is all there is.
     *
     * @param Product $product
     * @param array<int, int> $lines combination id => units
     *
     * @return array empty when a line is not one of this product's combinations
     */
    public function quoteLines($product, array $lines)
    {
        $options = $this->optionsOf($product);
        if ($options === null || !$lines || count($lines) > self::MAX_VARIANTS) {
            return [];
        }
        $out = [];
        foreach ($lines as $id => $quantity) {
            if (!isset($options['combinations'][$id])) {
                return [];
            }
            $combination = $options['combinations'][$id];
            $line = [
                'name' => self::cut($product->name . ' (' . $combination['name'] . ')', 500),
                'quantity' => $quantity,
                'unitPrice' => (float) $this->priceOf($product, $id, $this->countedUnits($id, $lines, []), false),
            ];
            if ($combination['reference'] !== '' && $combination['reference'] !== (string) $product->reference) {
                $line['sku'] = $combination['reference'];
            }
            $out[] = $line;
        }

        return $out;
    }

    /**
     * The quote line of the combination chosen on the product page: its own SKU, its own
     * price at this quantity, and its options in the name, as quoteLines() writes them.
     *
     * Unlike the grid this asks nothing of the product (a pack, or one that takes a text, has
     * this button too), and a sold out combination can be quoted.
     *
     * @param Product $product
     * @param mixed $chosen the theme's `group` fields: attribute group id => attribute id
     * @param int $quantity
     *
     * @return array|false|null null for a product without combinations, false when these
     *                          options are not one of its combinations
     */
    public function chosenLine($product, $chosen, $quantity)
    {
        $rows = $product->getAttributesGroups((int) $this->context->language->id);
        if (!is_array($rows) || !$rows) {
            return null;
        }
        $wanted = [];
        foreach (is_array($chosen) ? $chosen : [] as $group => $value) {
            if (is_scalar($value) && (int) $value > 0) {
                $wanted[(int) $group] = (int) $value;
            }
        }
        $found = [];
        foreach ($rows as $row) {
            $id = (int) $row['id_product_attribute'];
            $found[$id]['values'][(int) $row['id_attribute_group']] = (int) $row['id_attribute'];
            $found[$id]['words'][] = $row['public_group_name'] . ': ' . $row['attribute_name'];
            $found[$id]['reference'] = trim((string) $row['reference']);
        }
        ksort($wanted);
        foreach ($found as $id => $combination) {
            ksort($combination['values']);
            if ($combination['values'] !== $wanted) {
                continue;
            }
            $line = [
                'name' => self::cut($product->name . ' (' . implode(', ', $combination['words']) . ')', 500),
                'quantity' => $quantity,
                'unitPrice' => (float) $this->priceOf($product, $id, $quantity, false),
            ];
            if ($combination['reference'] !== '' && $combination['reference'] !== (string) $product->reference) {
                $line['sku'] = $combination['reference'];
            }

            return $line;
        }

        return false;
    }

    /**
     * The posted `[{id, quantity}]` JSON as combination id => units. One line more than
     * allowed is kept, so the shopper can be told instead of losing some without a word.
     *
     * @param mixed $json
     * @param int $most a quote request takes every combination, the grid 100 at a time
     *
     * @return array<int, int>
     */
    public static function parseLines($json, $most = self::MAX_LINES)
    {
        $rows = is_string($json) && strlen($json) <= 65536 ? json_decode($json, true) : null;
        $lines = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = is_array($row) && isset($row['id']) && is_scalar($row['id']) ? (int) $row['id'] : 0;
            $quantity = is_array($row) && isset($row['quantity']) && is_numeric($row['quantity']) ? (int) $row['quantity'] : 0;
            if ($id < 1 || $quantity < 1) {
                continue;
            }
            $lines[$id] = min(self::MAX_QUANTITY, (isset($lines[$id]) ? $lines[$id] : 0) + $quantity);
            if (count($lines) > $most) {
                break;
            }
        }

        return $lines;
    }

    // ── TackQuote ───────────────────────────────────────────────────────────

    /**
     * The laid out grid with the seller's quantity rules, kept in PrestaShop's own cache
     * directory: one file for each product, language and shop, cleared with the shop's
     * cache. It holds no price, stock or person. An old one stays in use while TackQuote
     * is away or was asked often enough just now.
     *
     * @param int $idProduct
     * @param array $options
     * @param bool $mayAsk false: only what is kept, TackQuote is never asked
     *
     * @return array|null null when there is nothing to go by
     */
    private function layout($idProduct, array $options, $mayAsk = true)
    {
        $file = $this->cacheFile('grid-' . (int) $this->context->shop->id . '-' . (int) $this->context->language->id . '-' . (int) $idProduct);
        $account = sha1(Configuration::get(TackQuotes::CONFIG_API_URL)
            . '|' . TackQuotesRegistrationForm::revokedMarker((string) Configuration::get(TackQuotes::CONFIG_API_KEY)));
        $asked = sha1((string) json_encode([$options['options'], $options['variants'], $account]));
        $kept = $file !== '' && is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $kept = is_array($kept) && isset($kept['asked'], $kept['until']) && $kept['asked'] === $asked ? $kept : null;
        $old = isset($kept['answer']) && is_array($kept['answer']) ? $kept['answer'] : null;
        if (!$mayAsk || ($kept !== null && $kept['until'] > time())
            || !self::countAsk($this->cacheFile('asked-' . substr($account, 0, 16)))) {
            return $old;
        }
        $answer = $this->ask($options);
        $failed = !is_array($answer);
        if ($failed) {
            $answer = $old;
        }
        @file_put_contents($file, (string) json_encode([
            'asked' => $asked,
            'until' => time() + ($failed ? self::TTL_FAILED : self::TTL_LAYOUT),
            'answer' => $answer,
        ]), LOCK_EX);

        return $answer;
    }

    /**
     * Count one more question to TackQuote, or refuse it: a robot walking through every
     * product must not flood it. Locked, so that many requests at once
     * are still counted one by one. Nowhere to count means not asking.
     *
     * @param string $file
     *
     * @return bool
     */
    private static function countAsk($file)
    {
        $handle = $file === '' ? false : @fopen($file, 'c+');
        if (!$handle) {
            return false;
        }
        flock($handle, LOCK_EX);
        $kept = json_decode((string) stream_get_contents($handle), true);
        if (!is_array($kept) || !isset($kept['until'], $kept['asked']) || (int) $kept['until'] <= time()) {
            $kept = ['until' => time() + self::ASKS_SECONDS, 'asked' => 0];
        }
        $may = (int) $kept['asked'] < self::ASKS;
        if ($may) {
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode(['until' => $kept['until'], 'asked' => $kept['asked'] + 1]));
        }
        fclose($handle);

        return $may;
    }

    /**
     * The seller's rules the typed units break, read from the kept layout. A box's `min` is
     * already a multiple of its `step`, which joins the pack size and the order multiple.
     * What the cart holds is not counted, as in TackQuote.
     *
     * @param array $grid
     * @param array<int, int> $lines combination id => units
     *
     * @return array
     */
    private function rulesBroken(array $grid, array $lines)
    {
        $problems = [];
        $total = 0;
        foreach (isset($grid['cells']) && is_array($grid['cells']) ? $grid['cells'] : [] as $cell) {
            $id = isset($cell['id']) ? (string) $cell['id'] : '';
            if (!isset($lines[$id])) {
                continue;
            }
            $quantity = (int) $lines[$id];
            $total += $quantity;
            $step = max(1, isset($cell['step']) ? (int) $cell['step'] : 1);
            $min = max(1, isset($cell['min']) ? (int) $cell['min'] : 1);
            $max = isset($cell['max']) && is_numeric($cell['max']) ? (int) floor($cell['max']) : null;
            if ($quantity % $step !== 0) {
                $broken = ['ORDER_MULTIPLE', $step];
            } elseif ($quantity < $min) {
                $broken = ['MIN_ORDER_QTY', $min];
            } elseif ($max !== null && $quantity > $max) {
                $broken = ['MAX_ORDER_QTY', $max];
            } else {
                continue;
            }
            $use = max($min, (int) ceil($quantity / $step) * $step);
            if ($max !== null && $use > $max) {
                $use = (int) floor($max / $step) * $step;
            }
            $problems[] = $this->problem($id, $broken[0], 'all', ['limit' => $broken[1]] + ($use >= $min ? ['use' => $use] : []));
        }
        foreach (['minTotal' => 'MIN_PARENT_QTY', 'maxTotal' => 'MAX_PARENT_QTY'] as $key => $code) {
            $limit = isset($grid[$key]) && is_numeric($grid[$key]) ? $grid[$key] + 0 : null;
            if ($total > 0 && $limit !== null && ($key === 'minTotal' ? $total < $limit : $total > $limit)) {
                $problems[] = $this->problem(null, $code, 'all', ['limit' => $limit, 'actual' => $total]);
            }
        }

        return $problems;
    }

    /**
     * @param string $name
     *
     * @return string '' when nothing can be kept
     */
    private function cacheFile($name)
    {
        if (!defined('_PS_CACHE_DIR_')) {
            return '';
        }
        $dir = rtrim(_PS_CACHE_DIR_, '/\\') . '/tackquotes';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return '';
        }

        return $dir . '/' . $name . '.json';
    }

    /**
     * @param array $options optionsOf()
     *
     * @return array|string TackQuote's answer, or an error message for the log only
     */
    private function ask(array $options)
    {
        return $this->client->requestWithin(self::TIMEOUT, 'POST', self::PATH, [
            'options' => $options['options'],
            'variants' => $options['variants'],
        ]);
    }

    // ── What the shop knows ─────────────────────────────────────────────────

    /**
     * The product's attribute groups and combinations as TackQuote takes them, in the
     * order the merchant gave them, or null when they cannot be one grid.
     *
     * @param Product $product
     *
     * @return array{options: array, variants: array, combinations: array, swatches: array}|null
     */
    private function optionsOf($product)
    {
        // One row for each group of each combination, ordered by group and value position.
        $rows = $product->getAttributesGroups((int) $this->context->language->id);
        $groups = [];
        $found = [];
        $swatches = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $group = (int) $row['id_attribute_group'];
            $value = self::cut($row['attribute_name'], 255);
            if (!isset($groups[$group])) {
                $groups[$group] = ['name' => self::cut($row['public_group_name'], 255), 'values' => []];
            }
            $groups[$group]['values'][(int) $row['id_attribute']] = $value;
            $id = (int) $row['id_product_attribute'];
            $found[$id]['values'][$group] = $value;
            $found[$id]['reference'] = trim((string) $row['reference']);
            $found[$id]['minimum'] = max(1, (int) $row['minimal_quantity']);
            $found[$id]['stock'] = (int) $row['quantity'];
            if ((int) $row['is_color_group'] && preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', (string) $row['attribute_color'])) {
                $swatches[$value] = (string) $row['attribute_color'];
            }
        }
        if (!$groups || count($groups) > self::MAX_OPTIONS || count($found) > self::MAX_VARIANTS) {
            return null;
        }
        $names = array_column($groups, 'name');
        if (in_array('', $names, true) || count(array_unique($names)) !== count($names)) {
            return null;
        }
        foreach ($groups as $group) {
            // Two values that read the same would be one box for two combinations.
            if (count(array_unique($group['values'])) !== count($group['values'])) {
                return null;
            }
        }

        // The theme leaves these out too (ProductController::assignAttributesGroups()).
        $hideSoldOut = !(int) Configuration::get('PS_DISP_UNAVAILABLE_ATTR')
            && !Product::isAvailableWhenOutOfStock((int) $product->out_of_stock);
        $variants = [];
        $combinations = [];
        foreach ($found as $id => $combination) {
            if ($hideSoldOut && $combination['stock'] <= 0) {
                continue;
            }
            $values = [];
            $words = [];
            foreach ($groups as $group => $option) {
                $value = isset($combination['values'][$group]) ? $combination['values'][$group] : '';
                $values[] = $value;
                if ($value !== '') {
                    $words[] = $option['name'] . ': ' . $value;
                }
            }
            $combination['name'] = implode(', ', $words);
            $combinations[$id] = $combination;
            $variant = ['id' => (string) $id, 'name' => self::cut($combination['name'], 500), 'values' => $values];
            // A combination without its own reference has no SKU: the product's is not it.
            if ($combination['reference'] !== '' && $combination['reference'] !== (string) $product->reference
                && strlen($combination['reference']) <= 128) {
                $variant['sku'] = $combination['reference'];
            }
            $variants[] = $variant;
        }
        if (count($variants) < self::MIN_VARIANTS) {
            return null;
        }

        return [
            'options' => array_map(function ($group) {
                return ['name' => $group['name'], 'values' => array_values($group['values'])];
            }, array_values($groups)),
            'variants' => $variants,
            'combinations' => $combinations,
            'swatches' => (object) $swatches,
        ];
    }

    /**
     * The shop's price of one unit, or null without one.
     *
     * No cart id: with one, getPriceStatic() counts what the cart holds now, not what it
     * will hold after the press. Without one it uses the quantity given
     * (SpecificPrice::getSpecificPrice()), which countedUnits() works out the shop's way.
     *
     * @param Product $product
     * @param int $id combination
     * @param int $counted units the quantity discount is judged on
     * @param bool $withTax
     *
     * @return float|null
     */
    private function priceOf($product, $id, $counted, $withTax)
    {
        $price = Product::getPriceStatic((int) $product->id, (bool) $withTax, (int) $id, 6, null, false, true, (int) $counted);

        return is_numeric($price) ? (float) $price : null;
    }

    /**
     * @param int $id combination
     * @param array<int, int> $lines typed units
     * @param array<int, int> $inCart units already in the cart
     *
     * @return int
     */
    private function countedUnits($id, array $lines, array $inCart)
    {
        if ($this->countsTogether()) {
            return array_sum($lines) + array_sum($inCart);
        }

        return $lines[$id] + (isset($inCart[$id]) ? $inCart[$id] : 0);
    }

    /** @return bool every combination of the product counts toward one quantity discount */
    private function countsTogether()
    {
        return !(int) Configuration::get('PS_QTY_DISCOUNT_ON_COMBINATION');
    }

    /**
     * @param Product $product
     *
     * @return bool
     */
    private function hasQuantityDiscounts($product)
    {
        $rows = SpecificPrice::getQuantityDiscounts(
            (int) $product->id,
            (int) $this->context->shop->id,
            (int) $this->context->currency->id,
            (int) $this->context->country->id,
            (int) Group::getCurrent()->id,
            null,
            true,
            $this->customerId()
        );
        foreach (is_array($rows) ? $rows : [] as $row) {
            if ((int) $row['from_quantity'] > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * A line's total, rounded where the shop rounds (Cart::applyProductCalculations()):
     * PS_ROUND_TYPE 1 = each item, 2 = each line, 3 = only the order's total.
     *
     * @param float $unit
     * @param int $quantity
     *
     * @return float
     */
    private function lineTotal($unit, $quantity)
    {
        $digits = method_exists($this->context, 'getComputingPrecision')
            ? (int) $this->context->getComputingPrecision()
            : (defined('_PS_PRICE_COMPUTE_PRECISION_') ? (int) _PS_PRICE_COMPUTE_PRECISION_ : 2);
        $type = (int) Configuration::get('PS_ROUND_TYPE');
        if ($type === 3) {
            return $unit * $quantity;
        }

        return $type === 2
            ? (float) Tools::ps_round($unit * $quantity, $digits)
            : (float) Tools::ps_round($unit, $digits) * $quantity;
    }

    /** @return bool prices with tax, as TaxConfiguration::includeTaxes() decides it */
    private function pricesWithTax()
    {
        return (bool) Configuration::get('PS_TAX') && !Product::getTaxCalculationMethod($this->customerId());
    }

    /** @return bool the seller's switch for visitors who are not signed in */
    private static function visitorPrices()
    {
        $value = Configuration::get(self::CONFIG_VISITOR_PRICES);

        return $value === false || $value === null || (bool) (int) $value;
    }

    /**
     * May this visitor see prices in the grid? Never where the shop's own page would hide
     * them (ProductPresentationSettings::shouldShowPrice()).
     *
     * @param Product $product
     *
     * @return bool
     */
    private function pricesShown($product)
    {
        return ($this->isSignedIn() || self::visitorPrices())
            && Configuration::showPrices()
            && (!Configuration::isCatalogMode() || (bool) (int) Configuration::get('PS_CATALOG_MODE_WITH_PRICES'))
            && (bool) $product->show_price;
    }

    /**
     * @param Product $product
     *
     * @return bool
     */
    private function canBuy($product)
    {
        return (bool) $product->available_for_order && (bool) $product->show_price && !Configuration::isCatalogMode();
    }

    /**
     * What the page may say about a combination's stock: a number only where the shop
     * shows quantities (PS_DISPLAY_QTIES).
     *
     * @param Product $product
     * @param int $stock
     *
     * @return array
     */
    private function stockShown($product, $stock)
    {
        if (!(int) Configuration::get('PS_STOCK_MANAGEMENT')) {
            return [];
        }
        if ($stock <= 0) {
            return ['stock' => Product::isAvailableWhenOutOfStock((int) $product->out_of_stock) ? 'backorder' : 'sold_out'];
        }

        return (int) Configuration::get('PS_DISPLAY_QTIES') ? ['left' => $stock] : [];
    }

    /**
     * What the shop's cart would refuse, as CartController decides it. None of it stops a
     * quote request, except an option that is gone.
     *
     * @param Product $product
     * @param array<int, int> $lines
     * @param array $combinations
     * @param array<int, int> $inCart
     *
     * @return array
     */
    private function storeProblems($product, array $lines, array $combinations, array $inCart)
    {
        $limited = !Product::isAvailableWhenOutOfStock((int) $product->out_of_stock);
        $canBuy = $this->canBuy($product);
        $tellsStock = (bool) (int) Configuration::get('PS_DISPLAY_QTIES');
        $problems = [];
        foreach ($lines as $id => $quantity) {
            if (!isset($combinations[$id])) {
                $problems[] = $this->problem($id, 'NOT_AVAILABLE', 'all');
                continue;
            }
            if (!$canBuy) {
                $problems[] = $this->problem($id, 'CART_NOT_AVAILABLE');
                continue;
            }
            $held = isset($inCart[$id]) ? $inCart[$id] : 0;
            $stock = $combinations[$id]['stock'];
            if ($limited && $stock <= 0) {
                $problems[] = $this->problem($id, 'SOLD_OUT');
                continue;
            }
            if ($limited && $held + $quantity > $stock) {
                $fits = $stock - $held;
                $problems[] = $this->problem($id, 'INSUFFICIENT_STOCK', 'cart', $tellsStock && $fits > 0 ? ['limit' => $fits, 'use' => $fits] : []);
                continue;
            }
            $least = $combinations[$id]['minimum'] - $held;
            if ($quantity < $least) {
                $problems[] = $this->problem($id, 'MIN_ORDER_QTY', 'cart', ['limit' => $least, 'use' => $least]);
            }
        }

        return $problems;
    }

    /**
     * One problem in the shape the grid reads; the grid has its own sentence for each code.
     *
     * @param int $id
     * @param string $code
     * @param string $blocks 'cart', or 'all' when it cannot be quoted either
     * @param array $more `limit`, `use`
     *
     * @return array
     */
    private function problem($id, $code, $blocks = 'cart', array $more = [])
    {
        return ['id' => $id === null ? null : (string) $id, 'code' => $code, 'message' => $this->reason(null), 'blocks' => $blocks] + $more;
    }

    /**
     * Why a box was not added, in one sentence.
     *
     * @param array|null $problem
     *
     * @return string
     */
    private function reason($problem)
    {
        $text = $this->text();
        $keys = [
            'NOT_AVAILABLE' => 'grid_problem_gone',
            'CART_NOT_AVAILABLE' => 'grid_problem_quote_only',
            'SOLD_OUT' => 'grid_sold_out',
            'INSUFFICIENT_STOCK' => 'grid_problem_stock',
            'MIN_ORDER_QTY' => 'grid_problem_min',
        ];
        $code = $problem === null ? '' : $problem['code'];
        $sentence = $text['tackquote.widget.' . (isset($keys[$code]) ? $keys[$code] : 'grid_problem_store_refused')];

        return strtr($sentence, ['{limit}' => isset($problem['limit']) ? (string) $problem['limit'] : '']);
    }

    /**
     * One small picture beside each row, when the rows have different ones.
     *
     * @param Product $product
     * @param array $grid
     *
     * @return array row (or list entry) => URL or null; empty without pictures
     */
    private function imagesOf($product, array $grid)
    {
        $images = $product->getCombinationImages((int) $this->context->language->id);
        if (!is_array($images)) {
            return [];
        }
        $ofRow = [];
        foreach (array_values($grid['cells']) as $i => $cell) {
            $id = (int) $cell['id'];
            $image = isset($images[$id][0]['id_image']) ? (int) $images[$id][0]['id_image'] : 0;
            $row = isset($cell['row']) ? (int) $cell['row'] : $i;
            if (!isset($ofRow[$row])) {
                $ofRow[$row] = $image;
            } elseif ($ofRow[$row] !== $image) {
                return []; // The picture belongs to the other option.
            }
        }
        if (count(array_unique(array_filter($ofRow))) < 2) {
            return [];
        }
        ksort($ofRow);
        $urls = [];
        foreach ($ofRow as $image) {
            $urls[] = $image > 0
                ? (string) $this->context->link->getImageLink($product->link_rewrite, (int) $product->id . '-' . $image, ImageType::getFormattedName('small'))
                : null;
        }

        return $urls;
    }

    /**
     * Units of this product in the shopper's cart, by combination.
     *
     * @param Product $product
     *
     * @return array<int, int>
     */
    private function cartUnits($product)
    {
        $cart = $this->context->cart;
        $units = [];
        if (!is_object($cart) || !$cart->id) {
            return $units;
        }
        foreach ((array) $cart->getProducts() as $row) {
            if ((int) $row['id_product'] === (int) $product->id && (int) $row['id_product_attribute'] > 0) {
                $id = (int) $row['id_product_attribute'];
                $units[$id] = (isset($units[$id]) ? $units[$id] : 0) + (int) $row['cart_quantity'];
            }
        }

        return $units;
    }

    /**
     * @param array<int, int> $units
     *
     * @return array
     */
    private static function cartAnswer(array $units)
    {
        return ['units' => (object) $units, 'count' => array_sum($units)];
    }

    /**
     * An amount as this shop writes money. Tools::displayPrice() is gone in PrestaShop 9
     * and getContextLocale() is missing from the oldest 1.7 this module runs on.
     *
     * @param float $amount
     *
     * @return string
     */
    private function formatPrice($amount)
    {
        if (method_exists('Tools', 'getContextLocale')) {
            return (string) Tools::getContextLocale($this->context)->formatPrice($amount, $this->context->currency->iso_code);
        }

        return (string) Tools::displayPrice($amount, $this->context->currency);
    }

    /** @return int */
    private function customerId()
    {
        return is_object($this->context->customer) ? (int) $this->context->customer->id : 0;
    }

    /** @return bool */
    private function isSignedIn()
    {
        return is_object($this->context->customer) && (bool) $this->context->customer->isLogged();
    }

    /**
     * At most `$max` characters of plain text.
     *
     * @param mixed $text
     * @param int $max
     *
     * @return string
     */
    private static function cut($text, $max)
    {
        $text = trim((string) $text);

        return function_exists('mb_substr') ? mb_substr($text, 0, $max, 'UTF-8') : substr($text, 0, $max);
    }

    // ── Words ───────────────────────────────────────────────────────────────

    /**
     * @param string $id
     * @param array $parameters
     * @param string $domain
     *
     * @return string
     */
    private function trans($id, array $parameters, $domain)
    {
        return $this->context->getTranslator()->trans($id, $parameters, $domain);
    }

    /**
     * Plain text on every PrestaShop version (see TackQuotes::generalFormsErrorMessage()).
     *
     * @param string $translated
     *
     * @return string
     */
    private function say($translated)
    {
        return htmlspecialchars_decode((string) $translated, ENT_NOQUOTES);
    }

    /**
     * The grid's text in the shopper's language, by the shared grid's own keys. `{name}` is
     * filled in by the script, so a translation must keep it.
     *
     * @return array<string, string>
     */
    public function text()
    {
        return array_map([$this, 'say'], [
            'tackquote.widget.grid_add_all' => $this->trans('Add all to cart', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_added' => $this->trans('Added to your cart: {options}.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_adding' => $this->trans('Adding', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_ask_price' => $this->trans('Request a quote to get your price.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_backorder' => $this->trans('Back order', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_box_name' => $this->trans('{option}, quantity', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_breaks_axes' => $this->trans('Price breaks count per {row} and {column}.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_breaks_each' => $this->trans('Price breaks count for each option on its own.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_breaks_together' => $this->trans('All options count together toward a price break.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_cart_unsure' => $this->trans('We could not confirm your cart. Check it before you add these again.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_clear' => $this->trans('Clear', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_cleared' => $this->trans('All quantities cleared.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_empty' => $this->trans('No quantities yet', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_estimated' => $this->trans('Estimated total', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_find' => $this->trans('Find an option', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_intro_between' => $this->trans('Order between {min} and {max} in total, in any mix.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_intro_max' => $this->trans('Order {max} at most in total, in any mix.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_intro_min' => $this->trans('Order at least {min} in total, in any mix.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_intro_quote_price' => $this->trans('Prices are quote prices for one unit.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_intro_store_price' => $this->trans('The price of one unit is shown.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_intro_your_price' => $this->trans('Your price is shown for one unit.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_left' => $this->trans('{count} left', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_low_stock' => $this->trans('Low stock', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_more' => $this->trans('Show more', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_more_to_check' => $this->trans('{count} more to check.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_not_accepted' => $this->trans('The store did not accept: {refused}.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_not_made' => $this->trans('Not made', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_nothing_added' => $this->trans('Nothing was added yet. {reason}', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_options_many' => $this->trans('{count} options', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_options_one' => $this->trans('{count} option', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_paste_ignored' => $this->trans('Left out: {count}. These were not whole numbers, or were outside the grid.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_pasted' => $this->trans('Quantities pasted: {count}.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_preorder' => $this->trans('Pre-order', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_price_failed' => $this->trans('Prices could not be updated. Please try again.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_problem_gone' => $this->trans('This option is no longer available.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_problem_max' => $this->trans('Order {limit} at most.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_problem_max_total' => $this->trans('Order {limit} at most in total across all options. You have {count}.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_problem_min' => $this->trans('Order at least {limit}.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_problem_min_total' => $this->trans('Order at least {limit} in total across all options. You have {count}.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_problem_multiple' => $this->trans('Order in multiples of {limit}.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_problem_only_left' => $this->trans('Only {limit} left.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_problem_pack' => $this->trans('Sold in packs of {limit}.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_problem_quote_only' => $this->trans('This option can be quoted, but not added to the cart.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_problem_stock' => $this->trans('Not enough in stock for this quantity.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_problem_store_refused' => $this->trans('The store did not accept this quantity.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_quote' => $this->trans('Request a quote', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_quote_total' => $this->trans('Quote total', [], 'Modules.Tackquotes.Shop'),
            // This module has one request form, not a list to come back to: the form opens.
            'tackquote.widget.grid_quoted' => $this->trans('In your quote request: {options}. It is sent when you press "Send request".', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_refused_all' => $this->trans('The store did not accept: {refused}. Nothing was added.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_remove' => $this->trans('Remove', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_row_total' => $this->trans('Units and total', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_sign_in' => $this->trans('Sign in to see your price, or request a quote.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_sold_out' => $this->trans('Sold out', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_still_quote' => $this->trans('You can still request a quote.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_title' => $this->trans('Order by {row} and {column}', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_title_list' => $this->trans('Order several at once', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_total_includes' => $this->trans('including {options} to check', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_type_first' => $this->trans('Type a quantity in at least one box first.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_undo' => $this->trans('Undo', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_units' => $this->trans('Units', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_units_many' => $this->trans('{count} units', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_units_one' => $this->trans('{count} unit', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_unpriced' => $this->trans('Some options have no price yet. Request a quote to get one.', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_use' => $this->trans('Use {count}', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.grid_view_cart' => $this->trans('View cart', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.price_on_request' => $this->trans('Price on request', [], 'Modules.Tackquotes.Shop'),
            'tackquote.widget.view_quote_cart' => $this->trans('Open the quote request', [], 'Modules.Tackquotes.Shop'),
        ]);
    }
}
