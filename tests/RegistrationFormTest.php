<?php

/**
 * Lane n10 (GAPS 2026-12-24): the registration policy form (G3), the fixed shopper error
 * line (G4), the revoked-key flag (G5) and the lifecycle notices (G2).
 *
 * Runs the REAL TackApiClient, TackQuotesRegistrationForm and TackQuotes against the stubs
 * in stubs.php; only the raw cURL call (TackApiClient::transport()) is scripted.
 *
 * Mutations, each turns a check here red:
 *   P1 TackQuotesRegistrationForm::shopperError(): pass the server message for every status.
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
$fixed = 'We could not send your quote request right now.';
check('422 passes the server message', TackQuotesRegistrationForm::shopperError(['status' => 422, 'code' => ''], 'Industry is required.', $fixed) === 'Industry is required.');
$allFixed = true;
foreach ([0, 401, 403, 404, 500, 503] as $status) {
    $allFixed = $allFixed && TackQuotesRegistrationForm::shopperError(['status' => $status, 'code' => ''], 'Plan limit reached', $fixed) === $fixed;
}
check('401/403/404/5xx/no answer show the fixed line', $allFixed);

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
