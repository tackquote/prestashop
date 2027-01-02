<?php

/**
 * Behavioural tests for quote-only / B2B catalog mode.
 *
 * Run: docker run --rm -v "$PWD":/p -w /p php:8.3-cli \
 *          php tests/QuoteOnlyModeTest.php
 *
 * These load the REAL TackQuotes class against the stubs in stubs.php and call the
 * real guard, rather than asserting on the text of the source. A grep-shaped test
 * would keep passing with the enforcement deleted as long as the words survived in
 * a comment; these do not.
 *
 * @license GPL-2.0-or-later
 */

require_once __DIR__ . '/stubs.php';
require_once __DIR__ . '/../tackquotes.php';

/** Exposes the two protected flags the hooks coordinate through. */
class TestableTackQuotes extends TackQuotes
{
    public function isQuoteOnlyRequest()
    {
        return $this->quoteOnlyRequest;
    }

    public function isWidgetRendered()
    {
        return $this->quoteWidgetRendered;
    }

    /** @var string|null pretend to run on this PrestaShop version instead of _PS_VERSION_ */
    public $fakePrestaShopVersion = null;

    protected function runningPrestaShopVersion()
    {
        return $this->fakePrestaShopVersion !== null
            ? $this->fakePrestaShopVersion
            : parent::runningPrestaShopVersion();
    }

    public function exposedConfigureUrl()
    {
        return $this->configureUrl();
    }
}

// ---------------------------------------------------------------------------
// tiny assertion harness
// ---------------------------------------------------------------------------
$passed = 0;
$failures = [];

function check($label, $condition)
{
    global $passed, $failures;
    if ($condition) {
        ++$passed;
    } else {
        $failures[] = $label;
    }
}

/**
 * Build a module with a given configuration and visitor.
 *
 * @return TestableTackQuotes
 */
function makeModule(array $config = [], array $visitor = [])
{
    Configuration::reset();
    Tools::reset();
    Customer::$groupsByCustomer = [];

    Configuration::updateValue('TACKQUOTES_API_URL', 'https://api.tackquote.com/v1');
    Configuration::updateValue('TACKQUOTES_API_KEY', 'live_key');
    Configuration::updateValue('TACKQUOTES_BUTTON_LABEL', 'Request a Quote');
    Configuration::updateValue('TACKQUOTES_ENABLE_WIDGET', 1);
    Configuration::updateValue('TACKQUOTES_QUOTE_ONLY', 0);
    Configuration::updateValue('TACKQUOTES_QUOTE_ONLY_SCOPE', 'everyone');
    Configuration::updateValue('TACKQUOTES_QUOTE_ONLY_GROUPS', '');
    Configuration::updateValue('TACKQUOTES_QUOTE_ONLY_PRICES', 1);

    foreach ($config as $key => $value) {
        Configuration::updateValue($key, $value);
    }

    $module = new TestableTackQuotes();
    $module->context->customer->id = isset($visitor['id']) ? (int) $visitor['id'] : 0;
    $module->context->customer->stubLogged = !empty($visitor['logged']);
    if (isset($visitor['groups'])) {
        Customer::$groupsByCustomer[(int) $module->context->customer->id] = $visitor['groups'];
    }

    return $module;
}

/**
 * Run the guard. Returns 'refused' if the cart mutation was rejected.
 *
 * @return string 'refused'|'allowed'
 */
function runGuard(TestableTackQuotes $module, $phpSelf, array $get = [], array $post = [])
{
    $_GET = $get;
    $_POST = $post;

    try {
        $module->hookActionFrontControllerInitBefore([
            'controller' => new StubFrontController($phpSelf),
        ]);
    } catch (StubRedirect $e) {
        return 'refused';
    }

    return 'allowed';
}

$ON = ['TACKQUOTES_QUOTE_ONLY' => 1];

// ---------------------------------------------------------------------------
// 1. The guard refuses a crafted add-to-cart request.
// ---------------------------------------------------------------------------
check(
    'quote-only OFF: add-to-cart is allowed through',
    runGuard(makeModule(), 'cart', [], ['add' => 1, 'id_product' => 7]) === 'allowed'
);

check(
    'quote-only ON: POSTed add-to-cart is refused',
    runGuard(makeModule($ON), 'cart', [], ['add' => 1, 'id_product' => 7]) === 'refused'
);

check(
    'quote-only ON: GET add-to-cart is refused',
    runGuard(makeModule($ON), 'cart', ['add' => 1, 'id_product' => 7]) === 'refused'
);

check(
    'quote-only ON: cart quantity update is refused',
    runGuard(makeModule($ON), 'cart', [], ['update' => 1, 'op' => 'up', 'id_product' => 7]) === 'refused'
);

check(
    'quote-only ON: removing a product from an existing cart is still allowed',
    runGuard(makeModule($ON), 'cart', [], ['delete' => 1, 'id_product' => 7]) === 'allowed'
);

$module = makeModule($ON);
runGuard($module, 'cart', [], ['add' => 1, 'id_product' => 7]);
check(
    'refusal redirects back to the product it refused',
    Tools::$redirectedTo === 'https://shop.test/product/7'
);

// ---------------------------------------------------------------------------
// 2. Core catalog mode is engaged for the request, never persisted.
// ---------------------------------------------------------------------------
$module = makeModule($ON);
runGuard($module, 'product', ['id_product' => 7]);
check('quote-only ON: request flagged quote-only', $module->isQuoteOnlyRequest() === true);
check('quote-only ON: PS_CATALOG_MODE engaged for the request', Configuration::$temporary['PS_CATALOG_MODE'] == 1);
check(
    'quote-only ON: the merchant PS_CATALOG_MODE row is NOT written',
    !array_key_exists('PS_CATALOG_MODE', Configuration::$persisted)
);
check(
    'keep-prices ON: PS_CATALOG_MODE_WITH_PRICES engaged',
    Configuration::$temporary['PS_CATALOG_MODE_WITH_PRICES'] == 1
);

$module = makeModule($ON + ['TACKQUOTES_QUOTE_ONLY_PRICES' => 0]);
runGuard($module, 'product', ['id_product' => 7]);
check(
    'keep-prices OFF: PS_CATALOG_MODE_WITH_PRICES stays off',
    Configuration::$temporary['PS_CATALOG_MODE_WITH_PRICES'] == 0
);

$module = makeModule();
runGuard($module, 'product', ['id_product' => 7]);
check(
    'quote-only OFF: catalog mode is never touched',
    !array_key_exists('PS_CATALOG_MODE', Configuration::$temporary)
);

// ---------------------------------------------------------------------------
// 3. Post-purchase pages keep working.
// ---------------------------------------------------------------------------
foreach (['history', 'order-detail', 'order-follow', 'order-slip', 'order-return'] as $page) {
    $module = makeModule($ON);
    runGuard($module, $page);
    check(
        'quote-only ON: ' . $page . ' is left alone so past orders stay reachable',
        !array_key_exists('PS_CATALOG_MODE', Configuration::$temporary)
    );
}

// ---------------------------------------------------------------------------
// 4. Employee preview stays exempt.
// ---------------------------------------------------------------------------
$goodToken = Tools::getAdminToken('AdminProducts' . 42 . 3);

$module = makeModule($ON);
Tools::$request = ['preview' => '1', 'adtoken' => $goodToken, 'id_employee' => 3];
check(
    'employee preview: add-to-cart is NOT refused',
    runGuard($module, 'cart', [], ['add' => 1, 'id_product' => 7]) === 'allowed'
);
check('employee preview: catalog mode not engaged', !array_key_exists('PS_CATALOG_MODE', Configuration::$temporary));

$module = makeModule($ON);
Tools::$request = ['preview' => '1', 'adtoken' => 'forged', 'id_employee' => 3];
check(
    'forged preview token: add-to-cart is still refused',
    runGuard($module, 'cart', [], ['add' => 1, 'id_product' => 7]) === 'refused'
);

// PrestaShop 9 validates preview tokens with LegacyAdminTokenValidator (a Symfony CSRF
// token in the employee's session), which the 1.7/8 hash can never reproduce, and its
// Tools::getAdminToken() is not documented as safe from the front office. On 9.x the
// exemption must fail CLOSED and must not reach Tools::getAdminToken() at all, even with
// a token that the 1.7/8 rule would have accepted.
foreach (['9.0.0', '9.2.0'] as $ps9) {
    $module = makeModule($ON);
    $module->fakePrestaShopVersion = $ps9;
    Tools::$request = ['preview' => '1', 'adtoken' => $goodToken, 'id_employee' => 3];
    Tools::$adminTokenCalls = 0;
    check(
        'PrestaShop ' . $ps9 . ': preview with a 1.7/8-valid token is still refused the cart',
        runGuard($module, 'cart', [], ['add' => 1, 'id_product' => 7]) === 'refused'
    );
    check(
        'PrestaShop ' . $ps9 . ': the preview check never calls Tools::getAdminToken()',
        Tools::$adminTokenCalls === 0
    );
}

$module = makeModule($ON);
$module->fakePrestaShopVersion = '8.2.8';
Tools::$request = ['preview' => '1', 'adtoken' => $goodToken, 'id_employee' => 3];
check(
    'PrestaShop 8.2.8: the 1.7/8 preview exemption is unchanged',
    runGuard($module, 'cart', [], ['add' => 1, 'id_product' => 7]) === 'allowed'
);

// ---------------------------------------------------------------------------
// 4b. The Configure page posts back to the page that runs getContent().
//
// PrestaShop 9 deleted the legacy AdminModulesController; getContent() runs inside the
// Symfony ModuleController, so the form action has to come from Link::getAdminLink().
// 1.7/8 keep the AdminController::$currentIndex path they have always used.
// ---------------------------------------------------------------------------
foreach (['1.7.0.0', '1.7.8.11', '8.2.8'] as $legacyVersion) {
    $module = makeModule();
    $module->fakePrestaShopVersion = $legacyVersion;
    check(
        'PrestaShop ' . $legacyVersion . ': Configure URL is the legacy AdminModules index',
        $module->exposedConfigureUrl() === 'index.php?controller=AdminModules&configure=tackquotes'
            && $module->context->link->adminLinkCalls === []
    );
}

foreach (['9.0.0', '9.2.0'] as $ps9) {
    $module = makeModule();
    $module->fakePrestaShopVersion = $ps9;
    $url = $module->exposedConfigureUrl();
    $call = isset($module->context->link->adminLinkCalls[0]) ? $module->context->link->adminLinkCalls[0] : [];
    check(
        'PrestaShop ' . $ps9 . ': Configure URL comes from Link::getAdminLink(AdminModules, no token, configure=tackquotes)',
        count($module->context->link->adminLinkCalls) === 1
            && $call[0] === 'AdminModules'
            && $call[1] === false
            && isset($call[3]['configure']) && $call[3]['configure'] === 'tackquotes'
            && isset($call[3]['module_name']) && $call[3]['module_name'] === 'tackquotes'
    );
    check(
        'PrestaShop ' . $ps9 . ': Configure URL carries a query string, so "&token=" appends cleanly',
        strpos($url, '?') !== false && strpos($url, 'index.php?controller=AdminModules') === false
    );
}

// ---------------------------------------------------------------------------
// 5. Customer-group scoping.
// ---------------------------------------------------------------------------
$guestsOnly = $ON + ['TACKQUOTES_QUOTE_ONLY_SCOPE' => 'guests'];

check(
    'scope=guests: an anonymous visitor is refused the cart',
    runGuard(makeModule($guestsOnly), 'cart', [], ['add' => 1]) === 'refused'
);
check(
    'scope=guests: a signed-in B2B customer keeps the cart',
    runGuard(
        makeModule($guestsOnly, ['id' => 11, 'logged' => true, 'groups' => [3]]),
        'cart',
        [],
        ['add' => 1]
    ) === 'allowed'
);

$wholesale = $ON + ['TACKQUOTES_QUOTE_ONLY_SCOPE' => 'groups', 'TACKQUOTES_QUOTE_ONLY_GROUPS' => '4'];

check(
    'scope=groups: a member of a selected group is refused the cart',
    runGuard(
        makeModule($wholesale, ['id' => 12, 'logged' => true, 'groups' => [3, 4]]),
        'cart',
        [],
        ['add' => 1]
    ) === 'refused'
);
check(
    'scope=groups: a customer outside the selected groups keeps the cart',
    runGuard(
        makeModule($wholesale, ['id' => 13, 'logged' => true, 'groups' => [3]]),
        'cart',
        [],
        ['add' => 1]
    ) === 'allowed'
);
check(
    'scope=groups with nothing selected: mode does not engage',
    runGuard(
        makeModule($ON + ['TACKQUOTES_QUOTE_ONLY_SCOPE' => 'groups', 'TACKQUOTES_QUOTE_ONLY_GROUPS' => '']),
        'cart',
        [],
        ['add' => 1]
    ) === 'allowed'
);

// ---------------------------------------------------------------------------
// 6. The store is never left unable to transact.
// ---------------------------------------------------------------------------
check(
    'no API key: quote-only refuses to engage, cart keeps working',
    runGuard(makeModule($ON + ['TACKQUOTES_API_KEY' => '']), 'cart', [], ['add' => 1]) === 'allowed'
);
check(
    'quote button switched off: quote-only refuses to engage, cart keeps working',
    runGuard(makeModule($ON + ['TACKQUOTES_ENABLE_WIDGET' => 0]), 'cart', [], ['add' => 1]) === 'allowed'
);

// ---------------------------------------------------------------------------
// 7. The quote CTA survives the cart being disabled.
// ---------------------------------------------------------------------------
$product = ['product' => ['id_product' => 7]];

$module = makeModule();
runGuard($module, 'product', ['id_product' => 7]);
check(
    'normal mode: CTA renders on displayProductActions',
    $module->hookDisplayProductActions($product) !== ''
);
$module2 = makeModule();
runGuard($module2, 'product', ['id_product' => 7]);
check(
    'normal mode: CTA does NOT render on displayProductAdditionalInfo',
    $module2->hookDisplayProductAdditionalInfo($product) === ''
);

$module = makeModule($ON);
runGuard($module, 'product', ['id_product' => 7]);
check(
    'quote-only: displayProductActions stays silent (theme no longer calls it anyway)',
    $module->hookDisplayProductActions($product) === ''
);
check(
    'quote-only: CTA renders on displayProductAdditionalInfo',
    $module->hookDisplayProductAdditionalInfo($product) !== ''
);
check('quote-only: CTA marked as quote-only in the template vars', !empty($module->context->smarty->assigned['tackquotes_quote_only']));
$uids = [];
foreach ([1, 2] as $time) {
    $form = makeModule();
    runGuard($form, 'product', ['id_product' => 7]);
    $form->hookDisplayProductActions($product);
    $uids[] = $form->context->smarty->assigned['tackquotes_uid'] ?? '';
}
check('the form of the page and the one of a quick view have ids of their own', $uids[0] !== '' && $uids[1] !== '' && $uids[0] !== $uids[1]);

// The two messages the script shows are handed over as plain text and escaped once by
// the template: {l} returns its translation unescaped (smartyTranslate, 8.2.0 and 9.0.0),
// and the old `d='…'|escape` escaped the domain name, not the output.
class EscapingTransWidgetModule extends TestableTackQuotes
{
    public function trans($id, array $parameters = [], $domain = null, $locale = null)
    {
        return htmlspecialchars('"' . $id . '" & <more>', ENT_NOQUOTES);
    }
}
makeModule();
$escWidget = new EscapingTransWidgetModule();
runGuard($escWidget, 'product', ['id_product' => 7]);
$escWidget->hookDisplayProductActions($product);
check('CTA messages reach the template as plain text even when trans() escapes (8.x)',
    ($escWidget->context->smarty->assigned['tackquotes_msg_success'] ?? null) === '"Quote request sent. Check your email for a link to the quote." & <more>'
        && ($escWidget->context->smarty->assigned['tackquotes_msg_network_error'] ?? null) === '"Could not reach TackQuote. Please try again." & <more>');
$buttonTpl = (string) file_get_contents(__DIR__ . '/../views/templates/hook/quote_button.tpl');
check('CTA template escapes both message attributes once, from variables, never an {l} inside an attribute',
    strpos($buttonTpl, 'data-msg-success="{$tackquotes_msg_success|escape:\'html\':\'UTF-8\'}"') !== false
        && strpos($buttonTpl, 'data-msg-network-error="{$tackquotes_msg_network_error|escape:\'html\':\'UTF-8\'}"') !== false
        && preg_match('/="[^"]*\{l /', $buttonTpl) === 0);
check(
    'quote-only: CTA is not emitted twice',
    $module->hookDisplayProductAdditionalInfo($product) === ''
);

// footer safety net
$module = makeModule($ON);
$module->context->controller = new ProductController('product');
runGuard($module, 'product', ['id_product' => 7]);
$_GET = ['id_product' => 7];
check(
    'quote-only: footer net renders the CTA when no product hook did',
    $module->hookDisplayFooter([]) !== ''
);

$module = makeModule($ON);
$module->context->controller = new ProductController('product');
runGuard($module, 'product', ['id_product' => 7]);
$module->hookDisplayProductAdditionalInfo($product);
check(
    'quote-only: footer net stays silent once the CTA rendered in place',
    $module->hookDisplayFooter([]) === ''
);

$module = makeModule();
$module->context->controller = new ProductController('product');
runGuard($module, 'product', ['id_product' => 7]);
check(
    'normal mode: footer net stays silent',
    $module->hookDisplayFooter([]) === ''
);

// ---------------------------------------------------------------------------
// 8. install() registers everything the above depends on.
// ---------------------------------------------------------------------------
$module = makeModule();
$module->install();
foreach ([
    'actionFrontControllerInitBefore',
    'displayProductActions',
    'displayProductAdditionalInfo',
    'displayFooter',
    'displayHeader',
] as $hook) {
    check('install() registers ' . $hook, in_array($hook, $module->registeredHooks, true));
}

// ---------------------------------------------------------------------------
// 9. TackQuoteOnlyMode pure logic.
// ---------------------------------------------------------------------------
check('normalizeScope: unknown value falls back to everyone', TackQuoteOnlyMode::normalizeScope('nonsense') === 'everyone');
check('normalizeScope: guests survives', TackQuoteOnlyMode::normalizeScope('GUESTS') === 'guests');
check('parseGroupIds: csv', TackQuoteOnlyMode::parseGroupIds('3, 4,4, 0,x') === [3, 4]);
check('parseGroupIds: empty', TackQuoteOnlyMode::parseGroupIds('') === []);
check('isCartMutationRequest: add in GET', TackQuoteOnlyMode::isCartMutationRequest(['add' => 1], []));
check('isCartMutationRequest: update in POST', TackQuoteOnlyMode::isCartMutationRequest([], ['update' => 1]));
check('isCartMutationRequest: delete is not a mutation we block', !TackQuoteOnlyMode::isCartMutationRequest([], ['delete' => 1]));
check('isCartMutationRequest: plain cart view', !TackQuoteOnlyMode::isCartMutationRequest(['action' => 'show'], []));

// ---------------------------------------------------------------------------
// 9b. TackApiClient raises no deprecation on the PHP it runs on.
//
// curl_close() is deprecated in PHP 8.5, which PrestaShop 9.1 recommends. A deprecation
// printed by a shop in debug mode lands in front of the quote-request JSON. This drives a
// REAL request through the real client with deprecations turned into exceptions, against
// 127.0.0.1:9 (discard port; connection refused at once, no network needed). It can only
// go red on PHP >= 8.5, so CI runs it on 8.5.
// ---------------------------------------------------------------------------
check('the curl extension is loaded (the client cannot run without it)', function_exists('curl_init'));

if (function_exists('curl_init')) {
    $deprecations = [];
    set_error_handler(function ($errno, $errstr) use (&$deprecations) {
        $deprecations[] = $errstr;

        throw new ErrorException($errstr, 0, $errno);
    }, E_DEPRECATED | E_USER_DEPRECATED);

    $clientThrew = null;
    $clientResult = null;
    try {
        $client = new TackApiClient('http://127.0.0.1:9', 'test_key', '1.3.1');
        $clientResult = $client->request('GET', '/integrations/prestashop/ping');
    } catch (ErrorException $e) {
        $clientThrew = $e->getMessage();
    }
    restore_error_handler();

    check(
        'TackApiClient::request() raises no deprecation on PHP ' . PHP_VERSION
            . ($clientThrew !== null ? ' (got: ' . $clientThrew . ')' : ''),
        $clientThrew === null && $deprecations === []
    );
    check(
        'TackApiClient::request() reports a refused connection as an error string, never success',
        is_string($clientResult) && strpos($clientResult, 'Connection error') === 0
    );
}

$uaClient = new TackApiClient('https://api.tackquote.com/v1', 'k', '1.3.1');
check('User-Agent carries the module version it was given', $uaClient->userAgent() === 'TackQuotes-PrestaShop/1.3.1');
$uaClient = new TackApiClient('https://api.tackquote.com/v1', 'k');
check('User-Agent claims no version when none was given', $uaClient->userAgent() === 'TackQuotes-PrestaShop');

// ---------------------------------------------------------------------------
// 9c. Test connection: what each ping status means.
//
// The ping used to fall back to /health on ANY failure, and /health answers 200 with no
// key, so a wrong or revoked key read "Connected". Only transport() (the raw cURL call)
// is scripted; JSON decoding, checkConnection() and processTestConnection() are real.
//
// Fixtures are real TackQuote answers: 401, 404 and /health captured from
// api.tackquote.com on 2026-11-27 (timestamps trimmed); the 403s are the bodies
// PlanGuard builds (apps/api/src/common/guards/plan.guard.ts).
// ---------------------------------------------------------------------------
$fix = [
    'ping_ok' => '{"ok":true,"tenantId":"00000000-0000-4000-8000-000000000001","capabilities":["lifecycle","lifecycle_feedback"]}',
    '401' => '{"statusCode":401,"code":"api_key_invalid","message":"Invalid API key","path":"/v1/integrations/prestashop/ping"}',
    '403_plan' => '{"error":"PLAN_LIMIT_EXCEEDED","resource":"apiCalls","limit":1000,"message":"You have reached your plan limit of 1000 API calls per month. Please upgrade your plan."}',
    '403_tenant' => '{"statusCode":403,"message":"Tenant not found for plan limit check","error":"Forbidden"}',
    '404' => '{"statusCode":404,"code":"NOTFOUND","message":"Cannot GET /v1/integrations/prestashop/ping","path":"/v1/integrations/prestashop/ping"}',
    '500' => '{"statusCode":500,"message":"Internal server error"}',
    '503' => '<html><body><h1>503 Service Unavailable</h1></body></html>',
    'html_200' => '<!doctype html><html><head><title>My shop</title></head><body>Welcome</body></html>',
    'health' => '{"status":"ok","database":"connected","redis":"writable","version":"unknown","uptime":51234.5,"timestamp":"2026-11-27T00:00:00.000Z"}',
    // Shapes that are NOT TackQuote's /health and must never count as reachable.
    'health_other' => '{"status":"ok"}',
    'health_404' => '{"statusCode":404,"code":"NOTFOUND","message":"Cannot GET /api/v1/health","path":"/api/v1/health"}',
    'evil_403' => '{"message":"<img src=x onerror=alert(1)>blocked"}',
];

class ScriptedTackApiClient extends TackApiClient
{
    public $answers = [];
    public $paths = [];

    protected function transport($method, $path, $body = null, $base = null)
    {
        // The configured API URL is recorded as the bare path, any other base in full.
        $key = ($base === null ? '' : $base) . $path;
        $this->paths[] = $method . ' ' . $key;

        // Anything not scripted gets no HTTP answer at all, as an unreachable host would.
        return isset($this->answers[$key]) ? $this->answers[$key] : rawAnswer(null);
    }
}

/** @param array|null $answer [status, body], or null for no HTTP answer at all */
function rawAnswer($answer)
{
    return $answer === null
        ? ['error' => 'Connection error: Operation timed out after 20001 milliseconds', 'status' => 0, 'body' => '']
        : ['error' => null, 'status' => $answer[0], 'body' => $answer[1]];
}

function scriptedClient($ping, $health = 'default', $baseUrl = 'https://api.tackquote.com/v1', $extra = [])
{
    global $fix;
    if ($health === 'default') {
        $health = [200, $fix['health']];
    }
    $client = new ScriptedTackApiClient($baseUrl, 'live_key', '1.4.1');
    $client->answers = [
        '/integrations/prestashop/ping' => rawAnswer($ping),
        '/health' => rawAnswer($health),
    ];
    foreach ($extra as $key => $answer) {
        $client->answers[$key] = rawAnswer($answer);
    }

    return $client;
}

class ProbeConnectionModule extends TestableTackQuotes
{
    public static $client;

    protected function connectionClient()
    {
        return self::$client;
    }

    public function runTestConnection()
    {
        return $this->processTestConnection();
    }

    public function runSettingsForm()
    {
        return $this->processSettingsForm();
    }
}

function adminTestConnection($ping, $health = 'default', $baseUrl = 'https://api.tackquote.com/v1')
{
    ProbeConnectionModule::$client = scriptedClient($ping, $health, $baseUrl);
    makeModule();
    $module = new ProbeConnectionModule();

    return $module->runTestConnection();
}

// displayError()/displayWarning()/displayConfirmation() print their argument as HTML
// without escaping (Module.php, 8.2.0 and 9.0.0): the wording must arrive escaped exactly
// once, whether core's trans() escaped it (1.7.4 to 8.x) or not (9.0+).
class EscapingTransProbe extends ProbeConnectionModule
{
    public static $wording = null;

    public function trans($id, array $parameters = [], $domain = null, $locale = null)
    {
        return htmlspecialchars(self::$wording !== null ? self::$wording : $id, ENT_NOQUOTES);
    }
}

class RawTransProbe extends ProbeConnectionModule
{
    public static $wording = null;

    public function trans($id, array $parameters = [], $domain = null, $locale = null)
    {
        return self::$wording !== null ? self::$wording : $id;
    }
}

function adminTestConnectionWith($class, $ping, $baseUrl = 'https://api.tackquote.com/v1')
{
    ProbeConnectionModule::$client = scriptedClient($ping, 'default', $baseUrl);
    makeModule();
    $module = new $class();

    return $module->runTestConnection();
}

$pingOnly = ['GET /integrations/prestashop/ping'];
$withHealth = ['GET /integrations/prestashop/ping', 'GET /health'];

$c = scriptedClient([200, $fix['ping_ok']]);
check('ping 200 {"ok":true} -> connected', $c->checkConnection()['result'] === TackApiClient::CONNECTION_OK && $c->paths === $pingOnly);
check('admin: ping 200 -> confirmation', strpos(adminTestConnection([200, $fix['ping_ok']]), 'OK:Connected') === 0);

$c = scriptedClient([200, $fix['html_200']]);
check('ping 200 HTML (wrong URL) -> failed, not connected, no fallback',
    $c->checkConnection()['result'] === TackApiClient::CONNECTION_FAILED && $c->paths === $pingOnly);
check('admin: ping 200 HTML -> error', strpos(adminTestConnection([200, $fix['html_200']]), 'ERROR:') === 0);
check('ping 200 {"ok":false} -> not connected', scriptedClient([200, '{"ok":false}'])->testConnection() !== true);

$c = scriptedClient([401, $fix['401']]);
check('ping 401 api_key_invalid -> key rejected, no /health fallback',
    $c->checkConnection()['result'] === TackApiClient::CONNECTION_KEY_REJECTED && $c->paths === $pingOnly);
$html = adminTestConnection([401, $fix['401']]);
check("admin: ping 401 -> rejected-key error, never 'Connected'",
    strpos($html, 'ERROR:TackQuote rejected this API key') === 0 && strpos($html, 'Connected') === false);
check('legacy testConnection() on 401 is not true', scriptedClient([401, $fix['401']])->testConnection() !== true);

foreach (['403_plan', '403_tenant'] as $k) {
    $c = scriptedClient([403, $fix[$k]]);
    $r = $c->checkConnection();
    check("ping $k comes with a VALID key -> failed with TackQuote's own message, no fallback",
        $r['result'] === TackApiClient::CONNECTION_FAILED && $c->paths === $pingOnly
            && $r['message'] === json_decode($fix[$k], true)['message']);
}
$html = adminTestConnection([403, $fix['403_plan']]);
check('admin: ping 403 plan limit -> the plan-limit sentence, not a key error',
    strpos($html, 'ERROR:Could not connect to TackQuote: You have reached your plan limit of 1000 API calls') === 0
        && strpos($html, 'rejected') === false);
$html = adminTestConnection([403, $fix['evil_403']]);
check('admin: TackQuote\'s message is escaped before displayError() prints it as HTML',
    strpos($html, '<img') === false && strpos($html, 'blocked') !== false);

foreach (['network' => null, '404' => [404, $fix['404']], '500' => [500, $fix['500']], '503' => [503, $fix['503']]] as $label => $ping) {
    $c = scriptedClient($ping);
    check("ping $label + /health 200 -> reachable, key unchecked",
        $c->checkConnection()['result'] === TackApiClient::CONNECTION_KEY_UNCHECKED && $c->paths === $withHealth);
    $html = adminTestConnection($ping);
    check("admin: ping $label + /health 200 -> warning, never 'Connected'",
        strpos($html, 'WARN:TackQuote is reachable, but the API key could not be checked') === 0
            && stripos($html, 'connected') === false);
    check("ping $label + /health down -> failed",
        scriptedClient($ping, null)->checkConnection()['result'] === TackApiClient::CONNECTION_FAILED);
    check("legacy testConnection() on $label is not true", scriptedClient($ping)->testConnection() !== true);
}

// Not TackQuote's /health: a generic {"status":"ok"} or a shop page proves nothing.
foreach (['network' => null, '500' => [500, $fix['500']], '404' => [404, $fix['404']]] as $label => $ping) {
    foreach (['health_other' => [200, $fix['health_other']], 'html_200' => [200, $fix['html_200']]] as $hl => $health) {
        check("ping $label + /health 200 $hl (not TackQuote's) -> failed, never reachable",
            scriptedClient($ping, $health)->checkConnection()['result'] === TackApiClient::CONNECTION_FAILED);
    }
}

// A 404 where TackQuote's /health answers means the API URL setting is wrong.
$wrongAddressText = 'TackQuote answered, but not at the API address: check the TackQuote API URL setting (it should end in /v1).';
$noV1 = 'https://api.tackquote.com';
$c = scriptedClient([404, $fix['404']], 'default', $noV1);
check('API URL without /v1: ping 404 + TackQuote /health -> wrong address, origin not probed twice',
    $c->checkConnection()['result'] === TackApiClient::CONNECTION_WRONG_ADDRESS && $c->paths === $withHealth);
check('wrong address -> legacy testConnection() names the API URL setting',
    scriptedClient([404, $fix['404']], 'default', $noV1)->testConnection() === $wrongAddressText);
$html = adminTestConnection([404, $fix['404']], 'default', $noV1);
check('admin: API URL without /v1 -> the "not at the API address" error, not "try again"',
    $html === 'ERROR:' . $wrongAddressText);

foreach (['EscapingTransProbe', 'RawTransProbe'] as $probe) {
    $html = adminTestConnectionWith($probe, [401, $fix['401']]);
    check("admin ($probe): the rejected-key wording is escaped exactly once",
        strpos($html, 'Settings &gt; Developer &gt; API keys') !== false && strpos($html, '&amp;gt;') === false);
    $probe::$wording = '<script>alert(1)</script> key refused';
    $html = adminTestConnectionWith($probe, [401, $fix['401']]);
    check("admin ($probe): a hostile catalogue wording is printed as text", strpos($html, '<script') === false && strpos($html, '&lt;script&gt;') !== false);
    $probe::$wording = '100% sure: %s';
    $html = adminTestConnectionWith($probe, [403, $fix['403_plan']]);
    check("admin ($probe): a stray \"%\" in the translated format does not throw", strpos($html, 'ERROR:100% sure: You have reached your plan limit') === 0);
    $probe::$wording = null;
}

// Every Test connection branch prints a hostile catalogue wording as text, under either trans().
$branches = [
    'ok' => [[200, $fix['ping_ok']], 'https://api.tackquote.com/v1'],
    'key unchecked' => [[500, $fix['500']], 'https://api.tackquote.com/v1'],
    'wrong address' => [[404, $fix['404']], 'https://api.tackquote.com'],
    'rejected' => [[401, $fix['401']], 'https://api.tackquote.com/v1'],
    'default' => [[403, $fix['403_plan']], 'https://api.tackquote.com/v1'],
];
foreach (['EscapingTransProbe', 'RawTransProbe'] as $probe) {
    $probe::$wording = '<script>alert(1)</script> "x" & y';
    foreach ($branches as $branch => $args) {
        $html = adminTestConnectionWith($probe, $args[0], $args[1]);
        check("admin ($probe, $branch): a hostile wording is escaped exactly once",
            strpos($html, '<script') === false && strpos($html, '&lt;script&gt;') !== false
                && strpos($html, '&quot;x&quot; &amp; y') !== false && strpos($html, '&amp;amp;') === false);
    }
    $probe::$wording = null;
}

// The settings form's four refusals at once, escaped exactly once under either trans().
foreach (['EscapingTransProbe', 'RawTransProbe'] as $probe) {
    makeModule();
    Tools::$request = [
        TackQuotes::CONFIG_API_URL => '',
        TackQuotes::CONFIG_API_KEY => '',
        TackQuotes::CONFIG_BUTTON_LABEL => '',
        TackQuotes::CONFIG_ENABLE_WIDGET => 0,
        TackQuotes::CONFIG_QUOTE_ONLY => 1,
        TackQuotes::CONFIG_QUOTE_ONLY_SCOPE => TackQuoteOnlyMode::SCOPE_GROUPS,
    ];
    $settings = (new $probe())->runSettingsForm();
    check("admin ($probe): all four settings refusals, joined by <br />", strpos($settings, 'ERROR:') === 0 && substr_count($settings, '<br />') === 3);
    check("admin ($probe): quotes in a refusal escaped exactly once", strpos($settings, '&quot;Everyone&quot;') !== false && strpos($settings, '&amp;quot;') === false);
}

$wrongPath = 'https://api.tackquote.com/api/v1';
$rootHealth = 'https://api.tackquote.com/health';
$c = scriptedClient([404, $fix['404']], [404, $fix['health_404']], $wrongPath, [$rootHealth => [200, $fix['health']]]);
check('wrong path ending in /v1: ping 404, /health 404, root /health TackQuote -> wrong address',
    $c->checkConnection()['result'] === TackApiClient::CONNECTION_WRONG_ADDRESS
        && $c->paths === ['GET /integrations/prestashop/ping', 'GET /health', 'GET ' . $rootHealth]);
$c = scriptedClient([404, $fix['404']], [404, $fix['health_404']], $wrongPath, [$rootHealth => [200, $fix['html_200']]]);
check('wrong path, root answers a web page -> failed', $c->checkConnection()['result'] === TackApiClient::CONNECTION_FAILED);
$c = scriptedClient([404, $fix['404']], [404, $fix['health_404']], $wrongPath, [$rootHealth => null]);
check('wrong path, root unreachable -> failed', $c->checkConnection()['result'] === TackApiClient::CONNECTION_FAILED);
$c = scriptedClient([404, $fix['404']], [200, $fix['html_200']], 'https://shop.example');
check('a bare origin answering a web page -> failed, origin not probed again',
    $c->checkConnection()['result'] === TackApiClient::CONNECTION_FAILED && $c->paths === $withHealth);

$c = scriptedClient([429, '{"statusCode":429,"message":"ThrottlerException: Too Many Requests"}']);
check('ping 429 -> failed, no /health fallback',
    $c->checkConnection()['result'] === TackApiClient::CONNECTION_FAILED && $c->paths === $pingOnly);

if (function_exists('curl_init')) {
    $real = (new TackApiClient('http://127.0.0.1:9', 'live_key', '1.4.1'))->checkConnection();
    check('real transport: refused connection -> failed with a Connection error',
        $real['result'] === TackApiClient::CONNECTION_FAILED && strpos($real['message'], 'Connection error') === 0);
}

// ---------------------------------------------------------------------------
// 10. The manifest and the documented contract.
//
// Added when this module was reconciled against the TackQuote monorepo copy before that
// copy was retired. None of these are behavioural, and that is the point: every defect
// they pin shipped happily past `php -l`, past the 49 tests above, and past a merchant
// clicking through the back office.
//
//   - `$this->version` sat at 1.0.0 through the v1.0.0 AND v1.1.0 releases. PrestaShop
//     keys upgrades off that value against `ps_module.version`, so merchants were never
//     offered an upgrade at all. Nothing in the module could notice.
//   - config.xml said `need_instance=0` while the class said 1. PrestaShop reads
//     config.xml for the module list, so the constructor never ran there and the
//     module's own "no API key is set" warning was unreachable: it installed, reported
//     itself active, rendered no button, and explained nothing.
//   - The description advertised order sync that does not exist — the module registers
//     display hooks and one front controller, and pushes no orders anywhere.
//
// The monorepo copy still carries all three. They are pinned here so a future sync from
// any source cannot quietly reintroduce them.
// ---------------------------------------------------------------------------
$moduleRoot = dirname(__DIR__);
$manifest = simplexml_load_file($moduleRoot . '/config.xml');
$moduleSource = file_get_contents($moduleRoot . '/tackquotes.php');

preg_match("/\\\$this->version\\s*=\\s*'([^']+)'/", $moduleSource, $versionMatch);
$classVersion = isset($versionMatch[1]) ? $versionMatch[1] : '';

check('config.xml parses', $manifest !== false);
check(
    'config.xml <version> matches $this->version (PrestaShop offers upgrades off this)',
    $manifest !== false && (string) $manifest->version === $classVersion && $classVersion !== ''
);
// Deliberately NOT basename($moduleRoot): the documented docker invocation mounts this
// module as the container root, where basename() is the mount point and not the module
// folder. `tackquotes` is asserted as a literal on both sides instead — PrestaShop
// requires <name>, $this->name and the folder to agree, and the folder name is fixed by
// the zip scripts/package.sh builds (its top-level directory), not by the checkout name.
preg_match("/\\\$this->name\\s*=\\s*'([^']+)'/", $moduleSource, $nameMatch);

check(
    'config.xml <name>, $this->name and the module folder all read tackquotes',
    $manifest !== false
        && (string) $manifest->name === 'tackquotes'
        && isset($nameMatch[1]) && $nameMatch[1] === 'tackquotes'
);
check(
    'config.xml need_instance is 1, so the no-API-key warning is reachable',
    $manifest !== false && (string) $manifest->need_instance === '1'
);
check(
    'the module description does not advertise order sync it cannot do',
    strpos($moduleSource, 'sync orders with') === false
);
check(
    'the class description matches the one merchants see in the module list',
    $manifest !== false
        && strpos($moduleSource, (string) $manifest->description) !== false
);

// ps_versions_compliancy. Module::checkCompliancy() (classes/module/Module.php:523-530,
// PrestaShop 9.2.0) is exactly this pair of version_compare calls, so evaluating them on
// the module's real bounds is what PrestaShop does when it decides "install" or refuse.
$probe = new TestableTackQuotes();
$compliancy = $probe->ps_versions_compliancy;
$compliant = function ($psVersion) use ($compliancy) {
    return !(version_compare($psVersion, $compliancy['min'], '<')
        || version_compare($psVersion, $compliancy['max'], '>'));
};
foreach (['1.7.5.0', '1.7.8.11', '8.0.0', '8.2.8', '9.0.0', '9.1.5', '9.2.0', '9.2.2'] as $supported) {
    check('ps_versions_compliancy accepts PrestaShop ' . $supported, $compliant($supported));
}
// 1.7.0-1.7.4 support PHP 7.1 at most, below this module's PHP 7.2.5 floor (1.5.1).
foreach (['1.6.1.24', '1.7.0.0', '1.7.4.4', '10.0.0'] as $unsupported) {
    check('ps_versions_compliancy refuses PrestaShop ' . $unsupported, !$compliant($unsupported));
}
check(
    // `'max' => _PS_VERSION_` compares the running version with itself and never fails.
    'ps_versions_compliancy max is a literal bound, not _PS_VERSION_',
    $compliancy['max'] !== _PS_VERSION_ && preg_match('/^\d+\.\d+\.\d+$/', $compliancy['max']) === 1
);

$readme = file_get_contents($moduleRoot . '/README.md');

// Everything from "## Changelog" down is a record of what was corrected, and it has to
// be able to NAME the retired paths in order to explain them. Only the live instructions
// above it are scanned.
$changelogAt = strpos($readme, '## Changelog');
$readmeInstructions = $changelogAt === false ? $readme : substr($readme, 0, $changelogAt);

check(
    'README links the release asset scripts/package.sh actually builds',
    strpos($readme, 'releases/latest/download/tack-prestashop.zip') !== false
);
check(
    // This module was split out of the hub monorepo, whose packager was
    // scripts/package-all.sh. Here it is scripts/package.sh; a reader who runs the old
    // name gets "No such file or directory".
    'README documents the packager this repository actually has (scripts/package.sh)',
    strpos($readmeInstructions, 'scripts/package.sh') !== false
        && strpos($readmeInstructions, 'scripts/package-all.sh') === false
);
check(
    'README does not pin a version tag that goes stale on any other platform release',
    preg_match('#releases/download/v[0-9.]+/tack-prestashop\.zip#', $readme) !== 1
);
check(
    // `integrations/` is the monorepo prefix; a reader who types it here gets nothing.
    'README does not document packaging paths from the retired monorepo',
    strpos($readmeInstructions, 'cd integrations/prestashop') === false
        && strpos($readmeInstructions, '`integrations/wordpress/') === false
        && strpos($readmeInstructions, 'cd prestashop/modules') === false
        && strpos($readmeInstructions, 'php prestashop/modules/tackquotes/') === false
);

// ---------------------------------------------------------------------------
echo 'passed: ' . $passed . ', failed: ' . count($failures) . PHP_EOL;
foreach ($failures as $failure) {
    echo '  FAIL: ' . $failure . PHP_EOL;
}
exit(empty($failures) ? 0 : 1);
