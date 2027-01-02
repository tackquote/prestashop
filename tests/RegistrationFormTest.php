<?php

/**
 * Lane n10 (GAPS 2026-12-24): the registration policy form (G3), the fixed shopper error
 * line (G4), the revoked-key flag (G5) and the lifecycle notices (G2).
 *
 * Runs the REAL TackApiClient, TackQuotesRegistrationForm and TackQuotes against the stubs
 * in stubs.php; only the raw cURL call (TackApiClient::transport()) is scripted.
 *
 * Mutations, each turns a check here red:
 *   P1 TackQuotesRegistrationForm::shopperError(): drop the status check, return $message at the
 *      end, or drop `$fields ||`.
 *   P7 TackApiClient::refusedFields(): return [].
 *   P8 quoterequest.php: drop the addLog() line.
 *   P2 TackQuotesRegistrationForm::collect(): read every posted key, not only the policy's.
 *   P3 TackApiClient::exchange(): stop recording `code` in lastFailure.
 *   P4 TackApiClient::notifyLifecycle(): drop the capability check.
 *   P5 TackQuotes::disable(): stop calling sendLifecycle('deactivated').
 *   P6 TackQuotes::isQuoteCtaReady(): drop the isKeyRevoked() check.
 *
 * Run: php tests/RegistrationFormTest.php   (exit 0 = all passed)
 */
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

class RegScriptedClient extends TackApiClient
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
}

/** The module with its client seam pointed at a scripted client. */
class RegTackQuotes extends TackQuotes
{
    public $client;

    protected function connectionClient()
    {
        return $this->client;
    }

    public function getTranslator()
    {
        return $this->context->getTranslator();
    }

    public function ctaReady()
    {
        return $this->isQuoteCtaReady();
    }
}

$policy = [
    'mode' => 'both',
    'allowCompany' => true,
    'requiredCompanyFields' => ['taxRegistrationNumber'],
    'companyFieldLabels' => ['taxRegistrationNumber' => 'Tax / VAT registration number'],
    'customFields' => [
        ['key' => 'industry', 'label' => 'Industry <b>', 'type' => 'select', 'required' => true, 'options' => ['Retail', 'Trade'], 'appliesTo' => 'both'],
        ['key' => 'terms', 'label' => 'I accept', 'type' => 'checkbox', 'required' => true, 'options' => [], 'appliesTo' => 'company'],
    ],
];

// G3
check('no policy (older TackQuote): no fields, nothing sent', TackQuotesRegistrationForm::html(null) === ''
    && TackQuotesRegistrationForm::collect(null, [], ['industry' => 'Retail'], false) === []);
check('labels are escaped', strpos(TackQuotesRegistrationForm::html($policy), 'Industry &lt;b&gt;') !== false);
check('an individual request sends only the policy\'s answers',
    TackQuotesRegistrationForm::collect($policy, [], ['industry' => ' Trade ', 'injected' => 'x'], false) === ['customFields' => ['industry' => 'Trade']]);

Configuration::reset();
Configuration::updateValue(TackQuotes::CONFIG_API_KEY, 'sk_live');
Configuration::updateValue(TackQuotes::CONFIG_ENABLE_WIDGET, 1);
$m = new RegTackQuotes();
$m->client = new RegScriptedClient('https://api.tackquote.com/v1', 'sk_live', '1.6.0');
$m->client->answers['/integrations/prestashop/registration-config'] = [200, json_encode($policy)];
$individual = $m->individualRegistrationPolicy();
check('the storefront drops company-only questions and company details', $individual['requiredCompanyFields'] === []
    && count($individual['customFields']) === 1 && $individual['customFields'][0]['key'] === 'industry');
$m->client->calls = [];
$m->registrationPolicy();
check('the policy is kept for the TTL (no second fetch)', $m->client->calls === []);

// G4
$say = ['unavailable' => 'Later.', 'email' => 'Email?', 'check' => 'Check: %s.', 'company_only' => 'Company?', 'work_email' => 'Work email?',
    'labels' => ['note' => 'Note', 'company' => 'Details', 'customFields' => 'Details']];
$shown = function ($status, $text, $fields = []) use ($say) {
    return TackQuotesRegistrationForm::shopperError(['status' => $status, 'code' => '', 'fields' => $fields], $text, $say);
};
foreach ([400, 422] as $status) {
    check($status . ' says which fields, in the store\'s words', $shown($status, 'buyerEmail must be an email', ['buyerEmail']) === 'Email?'
        && $shown($status, 'x', ['customFields', 'lineItems.0.name', 'note', 'company.city']) === 'Check: Note, Details.');
    $raw = [$shown($status, 'lineItems.0.name must be shorter than or equal to 500 characters', ['lineItems.0.name']), $shown($status, 'The widget is required.', ['lineItems'])];
    foreach (['buyerEmail is required', 'Invalid tenant', 'Plan limit reached', '', str_repeat('Industry is required. ', 60)] as $text) {
        $raw[] = $shown($status, $text);
    }
    check($status . ' never shows raw server text', array_unique($raw) === ['Later.']);
    $own = true;
    foreach (['Industry is required.', 'Industry is required. Terms must be accepted.', 'Size must be one of: 1, 2.5.'] as $text) {
        $own = $own && $shown($status, $text) === $text;
    }
    check($status . ' shows what the seller asks for', $own && $shown($status, 'A company name is required to register, this store sells to businesses only.') === 'Company?'
        && $shown($status, 'Please register with your company email address. Personal and temporary email providers are not accepted for company accounts.') === 'Work email?');
}
$allFixed = TackQuotesRegistrationForm::shopperError(null, 'Industry is required.', $say) === 'Later.';
foreach ([0, 401, 403, 404, 500, 503] as $status) {
    $allFixed = $allFixed && $shown($status, 'Industry is required.', ['buyerEmail']) === 'Later.';
}
check('401/403/404/5xx/no answer show the fixed line', $allFixed);
$c = new RegScriptedClient('https://api.tackquote.com/v1', 'sk_live', '1.8.1');
$fields = function ($answer) use ($c) {
    $c->answers['/integrations/prestashop/quote-requests'] = [400, json_encode($answer)];
    $c->createQuoteRequest([]);

    return $c->lastFailure['fields'];
};
$texts = ['buyerEmail must be an email', 'lineItems.0.name must be shorter than or equal to 500 characters'];
check('an answer tells which fields it refuses, an older TackQuote\'s too', $fields(['message' => $texts]) === ['buyerEmail', 'lineItems.0.name']
    && $fields(['message' => $texts, 'fields' => [['field' => 'phone', 'message' => 'x']]]) === ['phone']
    && $fields(['message' => 'Industry is required.']) === []);


class ModuleFrontController
{
    public $module;
    public $context;
}
ob_start(); // quoterequest.php sends a header.
require_once __DIR__ . '/../controllers/front/quoterequest.php';
ob_end_clean();
class RefusedRequest extends TackQuotesQuoteRequestModuleFrontController
{
    public $error;

    protected function buildLineItems($productId, $quantity)
    {
        return [['name' => 'A', 'quantity' => 1, 'unitPrice' => 1.0]];
    }

    protected function newClient($apiUrl, $apiKey)
    {
        $client = new RegScriptedClient($apiUrl, $apiKey, '1.8.1');
        $client->answers['/integrations/prestashop/quote-requests'] = [400, json_encode([
            'message' => ['note must be shorter than or equal to 5 characters', 'lineItems.0.name = <b>{x}</b> is too long'],
        ])];

        return $client;
    }

    protected function jsonError($message, $httpCode = 400)
    {
        $this->error = [$httpCode, $message];
    }

    public function ajaxRender()
    {
    }
}
$request = new RefusedRequest();
$request->module = $m;
$request->context = new StubContext();
Tools::$request = ['ajax' => '1', 'email' => 'a@example.com', 'product_id' => '7'];
@$request->postProcess(); // It sends a header, and this script has printed already.
Tools::reset();
check('the shopper reads the store\'s words and the shop\'s log has the original',
    $request->error === [422, 'Please check these details. They may be missing, too long or not valid: Note.']
    && PrestaShopLogger::$lines === ['TackQuote: a quote request was not taken (HTTP 400): note must be shorter than or equal to 5 characters, lineItems.0.name b x /b is too long']);

// G5
$c = new RegScriptedClient('https://api.tackquote.com/v1', 'sk_live', '1.6.0');
$c->answers['/integrations/prestashop/quote-requests'] = [401, '{"statusCode":401,"code":"api_key_invalid","message":"Invalid API key"}'];
check('a 401 api_key_invalid is recognised as a revoked key', is_string($c->createQuoteRequest(['buyerEmail' => 'b@example.com']))
    && TackQuotesRegistrationForm::isKeyRevoked($c->lastFailure));
check('the button shows before the key is refused', $m->ctaReady());
$m->markKeyRevoked('sk_live');
check('a refused key hides the button', !$m->ctaReady());
Configuration::updateValue(TackQuotes::CONFIG_API_KEY, 'sk_new');
check('a newly saved key starts clean', $m->ctaReady());

// G2
$m->client = new RegScriptedClient('https://api.tackquote.com/v1', 'sk_new', '1.6.0');
$m->client->answers['/integrations/prestashop/ping'] = [200, '{"ok":true,"capabilities":["lifecycle"]}'];
$m->client->answers['/integrations/prestashop/plugin-lifecycle'] = [200, '{"ok":true}'];
$m->disable();
$posts = array_values(array_filter($m->client->calls, function ($call) {
    return $call[0] === 'POST /integrations/prestashop/plugin-lifecycle';
}));
check('disable sends deactivated with the module version and a 3 s timeout', count($posts) === 1
    && $posts[0][1] === ['event' => 'deactivated', 'pluginVersion' => '1.6.0'] && $posts[0][2] === 3);
$m->client->calls = [];
$m->client->answers['/integrations/prestashop/ping'] = [200, '{"ok":true,"capabilities":["quotes"]}'];
$m->enable();
check('an older TackQuote (no lifecycle capability) is not sent the notice', count($m->client->calls) === 1);

echo 'passed: ' . $passed . ', failed: ' . count($failures) . PHP_EOL;
exit(empty($failures) ? 0 : 1);
