<?php

/**
 * Tests for the TackQuote General forms embed (1.5.0).
 *
 * Run: docker run --rm -v "$PWD":/p -w /p php:8.3-cli php tests/GeneralFormsTest.php
 *
 * Pinned:
 *   - only a link of exactly TackQuote's shape is framed (accept/refuse table);
 *   - the storefront renders only a form in the SAVED list, by slug, its link checked again
 *     against the current API URL, and never asks TackQuote;
 *   - the list is asked from /integrations/prestashop/general-forms, kept five minutes, and a
 *     failure keeps the saved list and is not cached;
 *   - the listener checks origin, source, type and a finite number, and clamps;
 *   - the template carries the contract's iframe attributes and escapes every value;
 *   - a CMS `[tackquote_form slug="…"]` becomes the form, or nothing;
 *   - the module registers the two hooks on install and in upgrade-1.5.0.php.
 *
 * Mutations (applied, red, restored):
 *   G1  isAllowedHost() returns true          -> accept/refuse table
 *   G2  `e.source!==f.contentWindow` removed   -> listener checks
 *   G3  findSaved() skips the second validate -> "a saved link that no longer passes"
 *   G4  refresh() ignores the freshness time  -> "kept five minutes"
 *
 * @license GPL-2.0-or-later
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
    } else {
        $failures[] = $label;
    }
}

$api = 'https://api.tackquote.com/v1';
$ok = 'https://tackquote.com/f/acme/contact-us?embed=1';

// --- accept / refuse ---------------------------------------------------------
$cases = [
    [$ok, $api, $ok],
    ['https://TackQuote.com/f/acme/contact-us?embed=1', $api, $ok],
    ['https://tackquote.com/f/Old_Slug-2/form1?embed=1', $api, 'https://tackquote.com/f/Old_Slug-2/form1?embed=1'],
    ['http://tackquote.com/f/acme/contact-us?embed=1', $api, ''],
    ['https://evil.example/f/acme/contact-us?embed=1', $api, ''],
    ['https://tackquote.com.evil.example/f/acme/contact-us?embed=1', $api, ''],
    ['https://app.tackquote.com/f/acme/contact-us?embed=1', $api, ''],
    ['https://tackquote.com:8443/f/acme/contact-us?embed=1', $api, ''],
    ['https://u:p@tackquote.com/f/acme/contact-us?embed=1', $api, ''],
    ['https://tackquote.com/f/acme/contact-us?embed=1#x', $api, ''],
    ['https://tackquote.com/f/acme/contact-us?embed=1&x=2', $api, ''],
    ['https://tackquote.com/f/acme/contact-us?embed=0', $api, ''],
    ['https://tackquote.com/f/acme/contact-us', $api, ''],
    ['https://tackquote.com/f/acme/contact-us/?embed=1', $api, ''],
    ['https://tackquote.com/f/acme/Contact?embed=1', $api, ''],
    ['https://tackquote.com/f/acme/a--b?embed=1', $api, ''],
    ['https://tackquote.com/f/acme/x/y?embed=1', $api, ''],
    ['https://tackquote.com/f/../admin?embed=1', $api, ''],
    ['https://tackquote.com/g/acme/contact-us?embed=1', $api, ''],
    ['https://tackquote.com/f/acme/contact%2Dus?embed=1', $api, ''],
    [$ok . "\n", $api, ''],
    [' ' . $ok, $api, ''],
    ['https://tackquote.com\\@evil.example/f/acme/contact-us?embed=1', $api, ''],
    ['https:/tackquote.com/f/acme/contact-us?embed=1', $api, ''],
    ['//tackquote.com/f/acme/contact-us?embed=1', $api, ''],
    ['javascript:alert(1)//tackquote.com/f/a/b?embed=1', $api, ''],
    ['https://tackquote.com/f/acme/' . str_repeat('a', 121) . '?embed=1', $api, ''],
    ['', $api, ''],
    [['x'], $api, ''],
    ['https://example.org/f/acme/contact-us?embed=1', 'https://api.example.org/v1', 'https://example.org/f/acme/contact-us?embed=1'],
    [$ok, 'https://api.example.org/v1', ''],
    [$ok, 'http://localhost:3001/v1', $ok],
    ['https://staging.tackquote.com/f/acme/contact-us?embed=1', 'http://localhost:3001/v1', 'https://staging.tackquote.com/f/acme/contact-us?embed=1'],
    ['https://nottackquote.com/f/acme/contact-us?embed=1', 'http://localhost:3001/v1', ''],
];
foreach ($cases as $i => $c) {
    $got = TackGeneralForms::validateEmbedUrl($c[0], $c[1]);
    check('link case ' . $i . ' ' . json_encode($c[0]) . ' => ' . json_encode($c[2]) . ' (got ' . json_encode($got) . ')', $got === $c[2]);
}
check('website host is the API host without api.', TackGeneralForms::embedHostForApi($api) === 'tackquote.com');

// --- the list: route, cleaning, five minutes, failures ------------------------
class GeneralFormsTestClient extends TackApiClient
{
    public $calls = [];
    public $answer;

    protected function exchange($method, $path, $body = null, $base = null)
    {
        $this->calls[] = $method . ' ' . $path;

        return $this->answer;
    }
}

Configuration::reset();
$client = new GeneralFormsTestClient($api, 'key', '1.5.0');
$client->answer = ['status' => 200, 'error' => null, 'data' => ['forms' => [
    ['id' => '0F8FAD5B-D9CB-469F-A165-70867728950E', 'name' => 'Contact <b>us</b>', 'slug' => 'contact-us', 'embedUrl' => $ok],
    ['id' => '7c9e6679-7425-40de-944b-e07fc1f90ae7', 'name' => 'Bad', 'embedUrl' => 'https://evil.example/f/acme/x?embed=1'],
    ['id' => 'nope', 'embedUrl' => 'https://tackquote.com/f/acme/y?embed=1'],
    'junk',
]]];
$r = TackGeneralForms::refresh($client, $api);
check('the list is asked from /integrations/prestashop/general-forms', $client->calls === ['GET /integrations/prestashop/general-forms']);
check('only entries with a valid id and link are kept', $r['ok'] && count($r['forms']) === 1 && $r['forms'][0]['id'] === '0f8fad5b-d9cb-469f-a165-70867728950e');
check('a kept entry has a tag-free name, slug and the rebuilt link', $r['forms'][0]['name'] === 'Contact us' && $r['forms'][0]['slug'] === 'contact-us' && $r['forms'][0]['embedUrl'] === $ok);
TackGeneralForms::refresh($client, $api);
check('kept five minutes: a second read does not ask again', count($client->calls) === 1);
TackGeneralForms::refresh($client, $api, true);
check('Refresh asks again', count($client->calls) === 2);

$client->answer = ['status' => 401, 'error' => 'Unauthorized', 'data' => []];
$fail = TackGeneralForms::refresh($client, $api, true);
check('a 401 is a failure with its status', $fail['ok'] === false && $fail['status'] === 401);
check('a failure keeps the saved list for the storefront', count($fail['forms']) === 1 && TackGeneralForms::findSaved('contact-us', $api) !== null);
Configuration::updateValue(TackGeneralForms::CONFIG_FORMS_UNTIL, 0);
TackGeneralForms::refresh($client, $api);
TackGeneralForms::refresh($client, $api);
check('a failure is not cached', count($client->calls) === 5);
$client->answer = ['status' => 200, 'error' => null, 'data' => ['unexpected' => true]];
check('an answer without a forms list is a failure', TackGeneralForms::refresh($client, $api, true)['ok'] === false);
$noKey = new TackApiClient($api, '', '1.5.0');
check('no API key: no request, a failure', $noKey->getGeneralForms()['error'] !== null);

$module = new TackQuotes();
check('a 401 reads like Test connection', strpos($module->generalFormsErrorMessage(401, 'x'), 'TackQuote rejected this API key') === 0);
check('a 404 says the server does not list forms yet', strpos($module->generalFormsErrorMessage(404, 'x'), 'does not list General forms yet') !== false);
check('TackQuote\'s message is stripped of markup', strpos($module->generalFormsErrorMessage(403, '<b>Plan</b> limit'), '<b>') === false);

// What the seller sees is the template's escape (|escape:'html':'UTF-8') of what
// generalFormsErrorMessage() returns, whatever core's Module::trans() does with the wording.
function tqRendered($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}
// 1.7.4 to 8.x: Module::trans() escapes with htmlspecialchars(…, ENT_NOQUOTES) (8.2.0 Module.php).
$escapingTrans = new class () extends TackQuotes {
    public $wording = null;

    public function trans($id, array $parameters = [], $domain = null, $locale = null)
    {
        return htmlspecialchars($this->wording !== null ? $this->wording : $id, ENT_NOQUOTES);
    }
};
// 9.0+ (and 1.7.0-1.7.3): Module::trans() returns the catalogue wording raw.
$rawTrans = new class () extends TackQuotes {
    public $wording = null;

    public function trans($id, array $parameters = [], $domain = null, $locale = null)
    {
        return $this->wording !== null ? $this->wording : $id;
    }
};
$shown = tqRendered($escapingTrans->generalFormsErrorMessage(401, 'x'));
check('8.x-style trans: "Settings > Developer" is shown escaped exactly once', strpos($shown, 'Settings &gt; Developer &gt; API keys') !== false && strpos($shown, '&amp;gt;') === false);
$shown = tqRendered($rawTrans->generalFormsErrorMessage(401, 'x'));
check('9.x-style trans: the same wording is shown escaped exactly once', strpos($shown, 'Settings &gt; Developer &gt; API keys') !== false && strpos($shown, '&amp;gt;') === false);
$rawTrans->wording = 'Clé refusée <script>alert(1)</script> & "voilà"';
$shown = tqRendered($rawTrans->generalFormsErrorMessage(401, 'x'));
check('9.x-style trans: a catalogue wording with <script> is shown as text, never markup', strpos($shown, '<') === false && strpos($shown, '&lt;script&gt;') !== false && strpos($shown, '&amp; &quot;voilà&quot;') !== false);
$rawTrans->wording = null;
foreach (['&lt;script&gt;alert(1)&lt;/script&gt; key refused', '<script>alert(1)</script> key refused'] as $hostileWording) {
    $escapingTrans->wording = $hostileWording;
    $shown = tqRendered($escapingTrans->generalFormsErrorMessage(401, 'x'));
    check('8.x-style trans: a hostile catalogue wording renders with no "<" (' . $hostileWording . ')', strpos($shown, '<') === false && strpos($shown, 'key refused') !== false);
}
$escapingTrans->wording = null;
foreach ([$escapingTrans, $rawTrans] as $tqStray) {
    $tqStray->wording = '100% sure TackQuote did not answer: %s';
    $shown = $tqStray->generalFormsErrorMessage(500, 'timeout');
    check('a translated format with a stray "%" does not throw and is filled (' . get_class($tqStray) . ')', $shown === '100% sure TackQuote did not answer: timeout');
    $tqStray->wording = 'Échec de la connexion (%1$s)';
    check('a translated %1$s format is filled (' . get_class($tqStray) . ')', $tqStray->generalFormsErrorMessage(500, 'timeout') === 'Échec de la connexion (timeout)');
    check('a value containing a literal %s is inserted once, not filled again (' . get_class($tqStray) . ')', $tqStray->generalFormsErrorMessage(500, 'got %s and %1$s') === 'Échec de la connexion (got %s and %1$s)');
    $tqStray->wording = null;
}
foreach ([$escapingTrans, $rawTrans] as $tqModule) {
    $shown = tqRendered($tqModule->generalFormsErrorMessage(500, '<script>alert(1)</script> Limit "A & B" <reached>'));
    check('a hostile TackQuote message is shown once-escaped with no markup (' . get_class($tqModule) . ')', strpos($shown, '<') === false && strpos($shown, '&quot;A &amp; B&quot;') !== false && strpos($shown, '&amp;amp;') === false && strpos($shown, 'Could not connect to TackQuote: ') === 0);
}

// --- storefront: saved list only, link re-checked ------------------------------
check('an unknown slug renders nothing', TackGeneralForms::findSaved('nope', $api) === null);
check('a malformed slug renders nothing', TackGeneralForms::findSaved('../x', $api) === null && TackGeneralForms::findSaved(['x'], $api) === null);
check('a saved form is found by slug', TackGeneralForms::findSaved('contact-us', $api)['embedUrl'] === $ok);
check('a saved link that no longer passes (API URL changed) renders nothing', TackGeneralForms::findSaved('contact-us', 'https://api.example.org/v1') === null);
Configuration::updateValue(TackGeneralForms::CONFIG_FORMS, json_encode([['id' => 'x', 'name' => 'Tampered', 'slug' => 'contact-us', 'embedUrl' => 'https://evil.example/f/acme/contact-us?embed=1']]));
check('a tampered saved link renders nothing', TackGeneralForms::findSaved('contact-us', $api) === null);
Configuration::updateValue(TackGeneralForms::CONFIG_FORMS, json_encode([['id' => 'x', 'name' => 'Other', 'slug' => 'contact-us', 'embedUrl' => 'https://tackquote.com/f/acme/other?embed=1']]));
check('a saved entry whose link names another form renders nothing', TackGeneralForms::findSaved('contact-us', $api) === null);

// --- listener and template ----------------------------------------------------
$vars = TackGeneralForms::frameVariables(['name' => 'Trade', 'slug' => 'contact-us', 'embedUrl' => $ok]);
check('frame id is tackquote-form-<slug>-<8 hex>', preg_match('/^tackquote-form-contact-us-[0-9a-f]{8}$/', $vars['frame_id']) === 1);
check('listener checks the link origin', strpos($vars['listener'], 'o="https:\/\/tackquote.com"') !== false && strpos($vars['listener'], 'e.origin!==o') !== false);
check('listener checks the source window', strpos($vars['listener'], 'e.source!==f.contentWindow') !== false);
check('listener checks the type', strpos($vars['listener'], 'd.type!=="tackquote:form-height"') !== false);
check('listener accepts only a finite number', strpos($vars['listener'], 'typeof h!=="number"||!isFinite(h)') !== false);
check('listener clamps to 100..10000', strpos($vars['listener'], 'Math.min(10000,Math.max(100,') !== false);
check('the first height message lifts the initial min-height, so a short form can shrink below it',
    strpos($vars['listener'], 'f.style.minHeight="0";f.style.height=Math.min(10000,Math.max(100,') !== false
        && strpos($vars['listener'], 'f.style.minHeight="0"') > strpos($vars['listener'], 'typeof h!=="number"||!isFinite(h)'));
check('listener cannot end its script element', strpos($vars['listener'], '</') === false);

$tpl = file_get_contents(__DIR__ . '/../views/templates/hook/general_form.tpl');
check('template: sandbox exactly as the contract says', strpos($tpl, 'sandbox="allow-scripts allow-forms allow-same-origin allow-popups"') !== false);
check('template: referrer policy and lazy loading', strpos($tpl, 'referrerpolicy="strict-origin-when-cross-origin"') !== false && strpos($tpl, 'loading="lazy"') !== false);
check('template: src, id and title escaped', strpos($tpl, "{\$tq_form.embed_url|escape:'html':'UTF-8'}") !== false
    && strpos($tpl, "{\$tq_form.frame_id|escape:'html':'UTF-8'}") !== false
    && strpos($tpl, "{\$tq_form.title|escape:'html':'UTF-8'}") !== false);
check('template: only the listener is unfiltered', substr_count($tpl, 'nofilter') === 1 && strpos($tpl, '{$tq_form.listener nofilter}') !== false);
$adminTpl = file_get_contents(__DIR__ . '/../views/templates/admin/general_forms.tpl');
preg_match_all('/\{\$[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)?(?!\|)[^}]*\}/', $adminTpl, $outputs);
$unescaped = array_filter($outputs[0], function ($o) {
    return strpos($o, '|escape:') === false;
});
check('admin template escapes every output', $unescaped === []);

// --- widget, hook and CMS shortcode -------------------------------------------
Configuration::updateValue(TackGeneralForms::CONFIG_FORMS, json_encode([['id' => 'x', 'name' => 'Contact', 'slug' => 'contact-us', 'embedUrl' => $ok]]));
Configuration::updateValue(TackQuotes::CONFIG_API_URL, $api);
$module = new TackQuotes();
check('widget with a saved form renders the template', $module->renderWidget(null, ['form' => 'contact-us']) === '<!--tackquotes-widget-->'
    && end($module->fetched) === 'module:tackquotes/views/templates/hook/general_form.tpl'
    && $module->context->smarty->assigned['tq_form']['embed_url'] === $ok);
$before = count($module->fetched);
check('widget with no form (a registered, unimplemented hook) renders nothing', $module->renderWidget('displayNav1', []) === '' && count($module->fetched) === $before);
check('widget with an unknown form renders nothing', $module->renderWidget(null, ['form' => 'other']) === '');
check('displayTackQuoteForm renders the named form', $module->hookDisplayTackQuoteForm(['form' => 'contact-us']) === '<!--tackquotes-widget-->');
$cms = $module->hookFilterCmsContent(['object' => ['id' => 4, 'content' => '<p>Hi</p><p>[tackquote_form slug=&quot;contact-us&quot;]</p><p>[tackquote_form slug="missing"]</p>']]);
check('CMS shortcode becomes the form, an unknown one becomes nothing', $cms['object']['content'] === '<p>Hi</p><p><!--tackquotes-widget--></p><p></p>');
$limit = ini_get('pcre.backtrack_limit');
$jit = ini_get('pcre.jit');
// JIT ignores the backtrack limit, so it is switched off for this one case. Restored in
// `finally`, so a throw here cannot leave the rest of the run with a 1-step PCRE limit.
// ini_get() answers false for pcre.jit on a PHP built without PCRE JIT: then there is no
// JIT to switch off or restore, and the JIT half of the checks is skipped.
try {
    if ($jit !== false) {
        ini_set('pcre.jit', '0');
    }
    ini_set('pcre.backtrack_limit', '1');
    $pcreFail = ['object' => ['content' => '<p>[tackquote_form slug="contact-us"]</p>']];
    $pcreKept = $module->hookFilterCmsContent($pcreFail);
    check('the PCRE failure really happened (the case below is not vacuous)', preg_last_error() !== PREG_NO_ERROR);
    check('a PCRE failure keeps the CMS content as it was', $pcreKept === $pcreFail);
} finally {
    ini_set('pcre.backtrack_limit', (string) $limit);
    if ($jit !== false) {
        ini_set('pcre.jit', $jit);
    }
}
check('the PCRE settings are restored after the failure case', ini_get('pcre.backtrack_limit') === $limit && ini_get('pcre.jit') === $jit);
$plain = ['object' => ['content' => '<p>No code here</p>']];
check('CMS content without the shortcode is untouched', $module->hookFilterCmsContent($plain) === $plain);
check('unexpected CMS params are passed through', $module->hookFilterCmsContent(['x' => 1]) === ['x' => 1]);

$fresh = new TackQuotes();
$fresh->install();
check('install registers displayTackQuoteForm and filterCmsContent', in_array('displayTackQuoteForm', $fresh->registeredHooks, true) && in_array('filterCmsContent', $fresh->registeredHooks, true));
require_once __DIR__ . '/../upgrade/upgrade-1.5.0.php';
$upgraded = new TackQuotes();
check('upgrade-1.5.0 registers both hooks', upgrade_module_1_5_0($upgraded) === true && $upgraded->registeredHooks === ['displayTackQuoteForm', 'filterCmsContent']);
$gone = new TackQuotes();
$gone->uninstall();
check('uninstall removes the saved list', Configuration::get(TackGeneralForms::CONFIG_FORMS) === false || Configuration::get(TackGeneralForms::CONFIG_FORMS) === null);

$config = file_get_contents(__DIR__ . '/../config.xml');
check('config.xml version matches the module version', strpos($config, '<version><![CDATA[' . (new TackQuotes())->version . ']]></version>') !== false);

echo 'passed: ' . $passed . ', failed: ' . count($failures) . PHP_EOL;
foreach ($failures as $failure) {
    echo '  FAIL: ' . $failure . PHP_EOL;
}
exit(empty($failures) ? 0 : 1);
