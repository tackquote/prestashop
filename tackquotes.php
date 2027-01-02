<?php

/**
 * TackQuote for PrestaShop
 *
 * Adds a "Request a Quote" button to product pages and connects this store to a
 * TackQuote B2B quoting account (API base URL + API key), mirroring the pattern
 * used by the TackQuote WooCommerce plugin (integrations/wordpress/tack-quotes/).
 *
 * @author    TackQuote
 * @copyright TackQuote
 * @license   GPL-2.0-or-later
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/TackApiClient.php';
require_once dirname(__FILE__) . '/classes/TackQuoteOnlyMode.php';
require_once dirname(__FILE__) . '/classes/TackGeneralForms.php';
require_once dirname(__FILE__) . '/classes/TackQuotesRegistrationForm.php';
require_once dirname(__FILE__) . '/classes/TackOptionGrid.php';

use PrestaShop\PrestaShop\Core\Module\WidgetInterface;

class TackQuotes extends Module implements WidgetInterface
{
    public const CONFIG_API_URL = 'TACKQUOTES_API_URL';
    public const CONFIG_API_KEY = 'TACKQUOTES_API_KEY';
    public const CONFIG_BUTTON_LABEL = 'TACKQUOTES_BUTTON_LABEL';
    public const CONFIG_ENABLE_WIDGET = 'TACKQUOTES_ENABLE_WIDGET';
    public const CONFIG_QUOTE_ONLY = 'TACKQUOTES_QUOTE_ONLY';
    public const CONFIG_QUOTE_ONLY_SCOPE = 'TACKQUOTES_QUOTE_ONLY_SCOPE';
    public const CONFIG_QUOTE_ONLY_GROUPS = 'TACKQUOTES_QUOTE_ONLY_GROUPS';
    public const CONFIG_QUOTE_ONLY_PRICES = 'TACKQUOTES_QUOTE_ONLY_PRICES';
    /** Lane n10: a hash of a key TackQuote refused (401 api_key_invalid); '' = none. */
    public const CONFIG_KEY_REVOKED = 'TACKQUOTES_KEY_REVOKED';
    /** Lane n10: the last registration-config answer (JSON, '' = none) and its expiry. */
    public const CONFIG_REGISTRATION_POLICY = 'TACKQUOTES_REGISTRATION_POLICY';
    public const CONFIG_REGISTRATION_UNTIL = 'TACKQUOTES_REGISTRATION_UNTIL';

    public const DEFAULT_API_URL = 'https://api.tackquote.com/v1';
    public const DEFAULT_BUTTON_LABEL = 'Request a Quote';

    /**
     * Front-office pages quote-only deliberately does NOT touch.
     *
     * Reusing core catalog mode (see hookActionFrontControllerInitBefore) buys us
     * core's own enforcement, but core also uses the same flag to bar the
     * post-purchase account pages: HistoryController.php:48,
     * OrderDetailController.php:157, OrderFollowController.php:105,
     * OrderSlipController.php:44 and OrderReturnController.php:87 all redirect
     * away under Configuration::isCatalogMode() (PrestaShop 8.2 line numbers).
     * Turning quote-only on must not retroactively hide the invoices and order
     * history of customers who bought while the shop was still selling, so the
     * request-scoped flag is simply not set on those pages. `php_self` is a class
     * property default on each controller, so it is readable before init() runs.
     */
    public const POST_PURCHASE_PAGES = [
        'history',
        'order-detail',
        'order-follow',
        'order-slip',
        'order-return',
    ];

    /**
     * True once hookActionFrontControllerInitBefore has decided this request is
     * quote-only. Hook::exec resolves a module through Module::getInstanceByName(),
     * which caches one instance per request, so every later hook on this page sees
     * the same value.
     *
     * @var bool
     */
    protected $quoteOnlyRequest = false;

    /**
     * True once the quote CTA has been emitted on this page. Guards against the
     * widget rendering twice (duplicate DOM ids would break the modal) and drives
     * the displayFooter safety net.
     *
     * @var bool
     */
    protected $quoteWidgetRendered = false;

    public function __construct()
    {
        $this->name = 'tackquotes';
        $this->tab = 'front_office_features';
        $this->version = '1.8.1';
        $this->author = 'TackQuote';
        // 1, not 0: PrestaShop skips constructing the module when rendering the Modules
        // page if this is 0, so `$this->warning` set in this constructor would never be
        // seen. The documented rule is "if your module needs to display a warning message
        // in the Modules page, then you must set this attribute to 1".
        $this->need_instance = 1;
        $this->bootstrap = true;
        // An explicit maximum. `'max' => _PS_VERSION_` is the version currently running,
        // so the compatibility test compares a version against itself and can never fail —
        // it declares compatibility with everything, including majors that do not exist
        // yet. Module::checkCompliancy() is a plain version_compare against both bounds
        // (classes/module/Module.php:523-530 in PrestaShop 9.2.0), so the previous
        // '8.99.99' refused every 9.x shop. '9.99.99' is the bound PrestaShop's own v9
        // module tutorial uses; 10.x stays refused until it has been audited.
        $this->ps_versions_compliancy = ['min' => '1.7.5.0', 'max' => '9.99.99'];

        parent::__construct();

        $this->displayName = $this->trans('TackQuote for PrestaShop', [], 'Modules.Tackquotes.Admin');
        $this->description = $this->trans(
            'Add a "Request a Quote" button to your product pages and connect this store to your TackQuote B2B quoting account.',
            [],
            'Modules.Tackquotes.Admin'
        );
        $this->confirmUninstall = $this->trans(
            'Are you sure you want to uninstall TackQuote? Your saved API URL and API key will be removed.',
            [],
            'Modules.Tackquotes.Admin'
        );

        // Tell the merchant WHY nothing is showing. The product-page button renders only
        // once an API key is saved, and previously it just returned an empty string — the
        // module installed, reported itself active, and produced no button and no
        // explanation. `$this->warning` is PrestaShop's own mechanism for this and puts
        // the message on the Modules page where the merchant already is.
        //
        // Guarded by need_instance below: PrestaShop only constructs the module for the
        // modules list when that is set, which is what makes this warning reachable.
        if (!Configuration::get(self::CONFIG_API_KEY)) {
            $this->warning = $this->trans(
                'No TackQuote API key is set. The "Request a Quote" button stays hidden until you add one in this module\'s configuration.',
                [],
                'Modules.Tackquotes.Admin'
            );
        }

        // Quote-only mode disables the cart. If the thing that replaces the cart
        // cannot render, TackQuoteOnlyMode::applies() refuses to engage the mode at
        // all (ctaReady) — the store keeps selling rather than becoming a store that
        // can do neither. Say so here, or the merchant sees a switch that is on and
        // a storefront that ignores it.
        if (Configuration::get(self::CONFIG_QUOTE_ONLY) && !$this->isQuoteCtaReady()) {
            $this->warning = $this->trans(
                'Quote-only mode is switched on but inactive: it needs both an API key and the "Request a Quote" button enabled, otherwise disabling the cart would leave shoppers with no way to transact.',
                [],
                'Modules.Tackquotes.Admin'
            );
        }
    }

    /**
     * Opt in to the 1.7.6+ translation system.
     *
     * Without this the module stays on the classic system and the `trans()` wordings
     * below are never discovered by International > Translations, so no catalogue can be
     * generated for them — converting the calls without declaring this would look correct
     * and translate nothing.
     *
     * @return bool
     */
    public function isUsingNewTranslationSystem()
    {
        return true;
    }

    /**
     * Module install: default config values + hook registration.
     *
     * @return bool
     */
    public function install()
    {
        if (!parent::install()) {
            return false;
        }

        return Configuration::updateValue(self::CONFIG_API_URL, self::DEFAULT_API_URL)
            && Configuration::updateValue(self::CONFIG_API_KEY, '')
            && Configuration::updateValue(self::CONFIG_BUTTON_LABEL, self::DEFAULT_BUTTON_LABEL)
            && Configuration::updateValue(self::CONFIG_ENABLE_WIDGET, 1)
            // Quote-only ships OFF. Installing a module must never change what a
            // storefront is allowed to do.
            && Configuration::updateValue(self::CONFIG_QUOTE_ONLY, 0)
            && Configuration::updateValue(self::CONFIG_QUOTE_ONLY_SCOPE, TackQuoteOnlyMode::SCOPE_EVERYONE)
            && Configuration::updateValue(self::CONFIG_QUOTE_ONLY_GROUPS, '')
            && Configuration::updateValue(self::CONFIG_QUOTE_ONLY_PRICES, 1)
            // The size and color grid ships OFF too; its prices for visitors ship on.
            && Configuration::updateValue(TackOptionGrid::CONFIG_ENABLED, 0)
            && Configuration::updateValue(TackOptionGrid::CONFIG_VISITOR_PRICES, 1)
            && $this->registerHook('displayProductActions')
            // The quote CTA's fallback homes. See hookDisplayProductAdditionalInfo()
            // for why displayProductActions alone is not survivable.
            && $this->registerHook('displayProductAdditionalInfo')
            && $this->registerHook('displayFooter')
            && $this->registerHook('actionFrontControllerInitBefore')
            && $this->registerHook('displayHeader')
            // 1.5.0: TackQuote General forms. A theme places one with
            // {hook h='displayTackQuoteForm' form='<slug>'} or {widget name='tackquotes' form='<slug>'};
            // a CMS page with [tackquote_form slug="<slug>"] (filterCmsContent).
            && $this->registerHook('displayTackQuoteForm')
            && $this->registerHook('filterCmsContent')
            // 1.7.0: the size and color grid, under the product (see hookDisplayFooterProduct()).
            && $this->registerHook('displayFooterProduct');
    }

    /**
     * Module uninstall: remove stored configuration.
     *
     * @return bool
     */
    public function uninstall()
    {
        // Lane n10 G2: tell TackQuote before the key is deleted (3 s, never blocks).
        $this->sendLifecycle('uninstalled');

        if (!parent::uninstall()) {
            return false;
        }

        // Only our own keys. PS_CATALOG_MODE is deliberately absent: this module
        // never writes it (see hookActionFrontControllerInitBefore), so deleting or
        // resetting it here would destroy a setting that belongs to the merchant.
        return Configuration::deleteByName(self::CONFIG_API_URL)
            && Configuration::deleteByName(self::CONFIG_API_KEY)
            && Configuration::deleteByName(self::CONFIG_BUTTON_LABEL)
            && Configuration::deleteByName(self::CONFIG_ENABLE_WIDGET)
            && Configuration::deleteByName(self::CONFIG_QUOTE_ONLY)
            && Configuration::deleteByName(self::CONFIG_QUOTE_ONLY_SCOPE)
            && Configuration::deleteByName(self::CONFIG_QUOTE_ONLY_GROUPS)
            && Configuration::deleteByName(self::CONFIG_QUOTE_ONLY_PRICES)
            && Configuration::deleteByName(TackGeneralForms::CONFIG_FORMS)
            && Configuration::deleteByName(TackGeneralForms::CONFIG_FORMS_UNTIL)
            && Configuration::deleteByName(self::CONFIG_KEY_REVOKED)
            && Configuration::deleteByName(self::CONFIG_REGISTRATION_POLICY)
            && Configuration::deleteByName(self::CONFIG_REGISTRATION_UNTIL)
            && Configuration::deleteByName(TackOptionGrid::CONFIG_ENABLED)
            && Configuration::deleteByName(TackOptionGrid::CONFIG_VISITOR_PRICES)
            && Configuration::deleteByName(TackOptionGrid::CONFIG_SUPPORTED)
            && Configuration::deleteByName(TackOptionGrid::CONFIG_SUPPORTED_UNTIL);
    }

    /**
     * Module enable (lane n10 G2): PrestaShop calls Module::enable() when the merchant
     * switches the module on (the documented override point, PrestaShop devdocs "tabs").
     *
     * @param bool $force_all
     *
     * @return bool
     */
    public function enable($force_all = false)
    {
        if (!parent::enable($force_all)) {
            return false;
        }
        $this->sendLifecycle('activated');

        return true;
    }

    /**
     * Module disable (lane n10 G2).
     *
     * @param bool $force_all
     *
     * @return bool
     */
    public function disable($force_all = false)
    {
        if (!parent::disable($force_all)) {
            return false;
        }
        $this->sendLifecycle('deactivated');

        return true;
    }

    /**
     * `POST /integrations/prestashop/plugin-lifecycle`, only when TackQuote's ping lists
     * `lifecycle`, 3 s per call, never throws: a slow or older TackQuote never stops the
     * merchant enabling, disabling or removing the module.
     *
     * @param string $event
     *
     * @return bool
     */
    protected function sendLifecycle($event)
    {
        if ((string) Configuration::get(self::CONFIG_API_KEY) === '') {
            return false;
        }
        try {
            $client = $this->connectionClient();

            return $client->notifyLifecycle($event, $client->capabilities());
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Whether TackQuote refused the saved key (lane n10 G5). The stored value is a hash,
     * so a newly saved key starts clean.
     *
     * @return bool
     */
    public function isKeyRevoked()
    {
        $marker = (string) Configuration::get(self::CONFIG_KEY_REVOKED);
        $key = (string) Configuration::get(self::CONFIG_API_KEY);

        return $marker !== '' && $key !== '' && hash_equals(TackQuotesRegistrationForm::revokedMarker($key), $marker);
    }

    /** @param string $apiKey */
    public function markKeyRevoked($apiKey)
    {
        Configuration::updateValue(self::CONFIG_KEY_REVOKED, TackQuotesRegistrationForm::revokedMarker((string) $apiKey));
    }

    /**
     * The seller's registration policy, fetched at most every TTL seconds; a failed fetch
     * is kept for the same time so a TackQuote that is down is not asked on every page.
     *
     * @return array|null
     */
    public function registrationPolicy()
    {
        if ((string) Configuration::get(self::CONFIG_API_KEY) === '') {
            return null;
        }
        if ((int) Configuration::get(self::CONFIG_REGISTRATION_UNTIL) > time()) {
            $saved = json_decode((string) Configuration::get(self::CONFIG_REGISTRATION_POLICY), true);

            return is_array($saved) ? $saved : null;
        }
        $policy = $this->connectionClient()->getRegistrationConfig();
        Configuration::updateValue(self::CONFIG_REGISTRATION_POLICY, is_array($policy) ? (string) json_encode($policy) : '');
        Configuration::updateValue(self::CONFIG_REGISTRATION_UNTIL, (string) (time() + TackQuotesRegistrationForm::TTL));

        return $policy;
    }

    /**
     * The policy as the quote form uses it: this form has no company input, so the
     * request is an individual one and company-only details are not asked.
     *
     * @return array|null
     */
    public function individualRegistrationPolicy()
    {
        $policy = $this->registrationPolicy();
        if (!is_array($policy)) {
            return null;
        }
        $policy['requiredCompanyFields'] = [];
        $policy['customFields'] = array_values(array_filter(
            isset($policy['customFields']) && is_array($policy['customFields']) ? $policy['customFields'] : [],
            function ($field) {
                return !is_array($field) || !isset($field['appliesTo']) || $field['appliesTo'] !== 'company';
            }
        ));

        return $policy;
    }

    /**
     * Admin "Configure" screen: connection settings + storefront button toggle,
     * plus a "Test connection" action. Mirrors Tack_Settings in the WooCommerce
     * plugin (includes/class-tack-settings.php).
     *
     * @return string
     */
    public function getContent()
    {
        $output = '';

        if (Tools::isSubmit('submitTackQuotesSettings')) {
            $output .= $this->processSettingsForm();
        } elseif (Tools::isSubmit('submitTackQuotesTestConnection')) {
            $output .= $this->processTestConnection();
        }

        return $output . $this->optionGridKeyNotice() . $this->renderForm() . $this->renderGeneralForms(Tools::isSubmit('submitTackQuotesRefreshForms'));
    }

    /**
     * The grid is switched on, and TackQuote says that only this API key keeps it hidden: a
     * key made before the grid has no `storefront:read`. Nothing is said for any other reason.
     *
     * @return string HTML notice, or ''
     */
    protected function optionGridKeyNotice()
    {
        if (!TackOptionGrid::isEnabled()
            || (string) Configuration::get(self::CONFIG_API_KEY) === ''
            || !(new TackOptionGrid($this->context, $this->connectionClient()))->needsKey()) {
            return '';
        }

        return $this->displayWarning($this->htmlText($this->trans(
            'The size and color grid is switched on, but shoppers do not see it because your API key does not have permission for it. In TackQuote, open Settings > Developer > API Keys, create a new key with the permissions "Quotes: Write" and "Storefront: Read", paste it into "TackQuote API key" below and save. Everything else keeps working.',
            [],
            'Modules.Tackquotes.Admin'
        )));
    }

    /**
     * The "TackQuote forms" panel (1.5.0): the seller's General forms with the snippet that
     * places each one. Asks TackQuote at most once in five minutes, or when "Refresh" is
     * pressed; a successful answer is what the storefront renders from.
     *
     * @param bool $force
     *
     * @return string
     */
    protected function renderGeneralForms($force = false)
    {
        $client = $this->connectionClient();
        $result = TackGeneralForms::refresh($client, $this->apiBaseUrl(), $force);
        $this->context->smarty->assign([
            'tq_forms' => $result['forms'],
            'tq_forms_error' => $result['ok'] ? '' : $this->generalFormsErrorMessage($result['status'], $result['message']),
            'tq_forms_refresh_url' => $this->configureUrl() . '&token=' . Tools::getAdminTokenLite('AdminModules'),
        ]);

        return $this->fetch('module:tackquotes/views/templates/admin/general_forms.tpl');
    }

    /**
     * Why the General forms list could not be read, in the wording "Test connection" uses.
     *
     * Returns PLAIN TEXT on every PrestaShop version; the template escapes it once.
     * Module::trans() escapes its wording on some versions and paths and not on others (classes/module/Module.php and PrestaShopTranslatorTrait, read at each tag):
     *   - 1.7.0.0: trans() returns the wording raw;
     *   - 1.7.1.0 to 8.0.1: trans() passes `legacy => htmlspecialchars` and the translator
     *     escapes with ENT_NOQUOTES, except on its legacy-system fallback for uncatalogued
     *     module wording, which returns before that escaping (raw);
     *   - 8.0.2 to 8.2.x: trans() wraps every answer in htmlspecialchars(…, ENT_NOQUOTES);
     *   - 9.0.0: trans() returns the wording raw.
     * So each wording goes through htmlspecialchars_decode(…, ENT_NOQUOTES): the exact
     * inverse where core escaped, a no-op where it did not. TackQuote's own message is stripped of markup. A translated
     * format is filled by fillFormat() (`%1$s` or `%s`), so a stray "%" in a translation
     * cannot throw.
     * Printing core's escaped wording through the template's escape showed
     * "Settings &gt; Developer"; printing it unescaped would trust the translation catalogue.
     *
     * @param int $status HTTP status, 0 when TackQuote did not answer
     * @param string $message TackQuote's own message
     *
     * @return string
     */
    public function generalFormsErrorMessage($status, $message)
    {
        if ($status === 401) {
            return $this->plainText($this->trans('TackQuote rejected this API key. Check it in TackQuote under Settings > Developer > API keys.', [], 'Modules.Tackquotes.Admin'));
        }
        if ($status === 404) {
            return $this->plainText($this->trans('This TackQuote server does not list General forms yet. Try again after TackQuote is updated.', [], 'Modules.Tackquotes.Admin'));
        }
        if ($message === 'shape') {
            return $this->plainText($this->trans('TackQuote answered the form list in a shape this module does not read. Update the module, or try again later.', [], 'Modules.Tackquotes.Admin'));
        }

        return $this->fillFormat(
            $this->plainText($this->trans('Could not connect to TackQuote: %s', [], 'Modules.Tackquotes.Admin')),
            strip_tags((string) $message)
        );
    }

    /**
     * A translated wording as plain text on every version (see generalFormsErrorMessage()):
     * undoes the ENT_NOQUOTES escaping Module::trans() adds where it escapes, a no-op where
     * it returns the wording raw (version ranges in generalFormsErrorMessage()). The literal
     * trans() calls stay in place for the translation extractor.
     *
     * @param string $translated
     *
     * @return string
     */
    protected function plainText($translated)
    {
        return htmlspecialchars_decode((string) $translated, ENT_NOQUOTES);
    }

    /**
     * A translated wording as HTML, escaped exactly once on every version: for
     * displayError()/displayWarning()/displayConfirmation(), which print their argument as
     * HTML without escaping it (classes/module/Module.php, 8.2.0 and 9.0.0).
     *
     * @param string $translated
     *
     * @return string
     */
    protected function htmlText($translated)
    {
        return htmlspecialchars($this->plainText($translated), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Fills the placeholder of a translated format, `%1$s` (a translator's positional form)
     * or `%s`, in one pass (strtr), so a `%s` inside the value is never filled again. Not
     * sprintf: a translation with a stray "%" (such as "100%") would make sprintf throw.
     *
     * @param string $format
     * @param string $value
     *
     * @return string
     */
    protected function fillFormat($format, $value)
    {
        return strtr((string) $format, ['%1$s' => (string) $value, '%s' => (string) $value]);
    }

    /**
     * The saved API base URL, or the default.
     *
     * @return string
     */
    protected function apiBaseUrl()
    {
        return rtrim((string) (Configuration::get(self::CONFIG_API_URL) ?: self::DEFAULT_API_URL), '/');
    }

    /**
     * WidgetInterface (1.5.0): one TackQuote General form, named by `form` (its slug).
     *
     * Renders only a form in the saved list (TackGeneralForms::findSaved(), link checked
     * again), and nothing otherwise: a hook this module is registered on but does not
     * implement also lands here, with no `form`, and must stay empty.
     *
     * @param string|null $hookName
     * @param array $configuration
     *
     * @return string
     */
    public function renderWidget($hookName, array $configuration)
    {
        $vars = $this->getWidgetVariables($hookName, $configuration);
        if ($vars === []) {
            return '';
        }
        $this->context->smarty->assign($vars);

        return $this->fetch('module:tackquotes/views/templates/hook/general_form.tpl');
    }

    /**
     * @param string|null $hookName
     * @param array $configuration
     *
     * @return array
     */
    public function getWidgetVariables($hookName, array $configuration)
    {
        $slug = isset($configuration['form']) ? $configuration['form'] : null;
        $form = TackGeneralForms::findSaved($slug, $this->apiBaseUrl());

        return $form === null ? [] : ['tq_form' => TackGeneralForms::frameVariables($form)];
    }

    /**
     * {hook h='displayTackQuoteForm' form='<slug>'}.
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayTackQuoteForm($params)
    {
        return $this->renderWidget('displayTackQuoteForm', is_array($params) ? $params : []);
    }

    /**
     * `[tackquote_form slug="<slug>"]` in a CMS page's content becomes that form.
     *
     * The core calls this with `['object' => <the CMS page as an array>]` and keeps the
     * `object` this returns (CmsController, filterCmsContent). A slug not in the saved list
     * is replaced with nothing, so a shopper never sees the raw code.
     *
     * @param array $params
     *
     * @return array
     */
    public function hookFilterCmsContent($params)
    {
        if (!is_array($params) || !isset($params['object']) || !is_array($params['object'])
            || !isset($params['object']['content']) || !is_string($params['object']['content'])
            || strpos($params['object']['content'], '[tackquote_form') === false) {
            return $params;
        }
        $replaced = preg_replace_callback(
            TackGeneralForms::SHORTCODE_PATTERN,
            function ($m) {
                return $this->renderWidget('filterCmsContent', ['form' => $m[1]]);
            },
            $params['object']['content']
        );
        // null is a PCRE failure (backtrack or recursion limit): keep the page as it was
        // rather than blanking it.
        if (is_string($replaced)) {
            $params['object']['content'] = $replaced;
        }

        return $params;
    }

    /**
     * Validate + persist the settings form.
     *
     * @return string HTML notice
     */
    protected function processSettingsForm()
    {
        $apiUrl = rtrim((string) Tools::getValue(self::CONFIG_API_URL), '/');
        $apiKey = trim((string) Tools::getValue(self::CONFIG_API_KEY));
        $buttonLabel = (string) Tools::getValue(self::CONFIG_BUTTON_LABEL);
        $enableWidget = (int) Tools::getValue(self::CONFIG_ENABLE_WIDGET);
        $quoteOnly = (int) Tools::getValue(self::CONFIG_QUOTE_ONLY);
        $quoteOnlyScope = TackQuoteOnlyMode::normalizeScope(Tools::getValue(self::CONFIG_QUOTE_ONLY_SCOPE));
        $quoteOnlyGroups = $this->submittedQuoteOnlyGroupIds();
        $quoteOnlyPrices = (int) Tools::getValue(self::CONFIG_QUOTE_ONLY_PRICES);
        $optionGrid = (int) Tools::getValue(TackOptionGrid::CONFIG_ENABLED);
        $gridVisitorPrices = (int) Tools::getValue(TackOptionGrid::CONFIG_VISITOR_PRICES);

        $errors = [];
        if ($apiUrl === '' || !Validate::isAbsoluteUrl($apiUrl)) {
            $errors[] = $this->htmlText($this->trans('Please enter a valid TackQuote API URL (e.g. https://api.tackquote.com/v1).', [], 'Modules.Tackquotes.Admin'));
        }
        if ($buttonLabel === '') {
            $errors[] = $this->htmlText($this->trans('Button label cannot be empty.', [], 'Modules.Tackquotes.Admin'));
        }

        // Refuse the combination rather than saving a switch that silently does
        // nothing. Quote-only removes "Add to cart"; if the quote button is off, or
        // no API key exists for it to post to, saving this would describe a store
        // where a shopper can neither buy nor ask.
        $keyAfterSave = ($apiKey !== '' && $apiKey !== $this->maskedApiKey())
            ? $apiKey
            : (string) Configuration::get(self::CONFIG_API_KEY);

        if ($quoteOnly && ($keyAfterSave === '' || !$enableWidget)) {
            $errors[] = $this->htmlText($this->trans(
                'Quote-only mode needs a saved TackQuote API key and the "Request a Quote" button switched on — otherwise disabling "Add to cart" would leave shoppers with no way to transact.',
                [],
                'Modules.Tackquotes.Admin'
            ));
        }

        // An empty group list under the "specific groups" scope is a half-finished
        // configuration, not "everyone". TackQuoteOnlyMode::applies() already refuses
        // to engage on it; say so at save time instead of letting it look applied.
        if ($quoteOnly && $quoteOnlyScope === TackQuoteOnlyMode::SCOPE_GROUPS && empty($quoteOnlyGroups)) {
            $errors[] = $this->htmlText($this->trans(
                'Select at least one customer group, or change the scope to "Everyone".',
                [],
                'Modules.Tackquotes.Admin'
            ));
        }

        if (!empty($errors)) {
            return $this->displayError(implode('<br />', $errors));
        }

        Configuration::updateValue(self::CONFIG_API_URL, $apiUrl);
        // Only overwrite the stored key if the field was actually changed
        // (the form re-renders a masked placeholder, never the real key).
        if ($apiKey !== '' && $apiKey !== $this->maskedApiKey()) {
            Configuration::updateValue(self::CONFIG_API_KEY, $apiKey);
        }
        Configuration::updateValue(self::CONFIG_BUTTON_LABEL, $buttonLabel);
        Configuration::updateValue(self::CONFIG_ENABLE_WIDGET, $enableWidget);
        Configuration::updateValue(self::CONFIG_QUOTE_ONLY, $quoteOnly);
        Configuration::updateValue(self::CONFIG_QUOTE_ONLY_SCOPE, $quoteOnlyScope);
        Configuration::updateValue(self::CONFIG_QUOTE_ONLY_GROUPS, implode(',', $quoteOnlyGroups));
        Configuration::updateValue(self::CONFIG_QUOTE_ONLY_PRICES, $quoteOnlyPrices);
        Configuration::updateValue(TackOptionGrid::CONFIG_ENABLED, $optionGrid);
        Configuration::updateValue(TackOptionGrid::CONFIG_VISITOR_PRICES, $gridVisitorPrices);
        TackOptionGrid::forgetSupport();

        return $this->displayConfirmation($this->htmlText($this->trans('TackQuote settings saved.', [], 'Modules.Tackquotes.Admin')));
    }

    /**
     * "Test connection" button handler — pings the Tack API with the saved key.
     *
     * @return string HTML notice
     */
    protected function processTestConnection()
    {
        $client = $this->connectionClient();

        // A rejected key and an unchecked key each get their own wording: the old check
        // fell back to /health on any failure, and /health answers 200 with no key, so a
        // wrong or revoked key used to read "Connected".
        $check = $client->checkConnection();

        switch ($check['result']) {
            case TackApiClient::CONNECTION_OK:
                // Lane n10 G5: TackQuote accepts the key again, so the hidden button returns.
                Configuration::updateValue(self::CONFIG_KEY_REVOKED, '');
                TackOptionGrid::forgetSupport();

                return $this->displayConfirmation($this->htmlText($this->trans('Connected to TackQuote successfully.', [], 'Modules.Tackquotes.Admin')));
            case TackApiClient::CONNECTION_KEY_REJECTED:
                return $this->displayError(
                    $this->htmlText($this->trans('TackQuote rejected this API key. Check it in TackQuote under Settings > Developer > API keys.', [], 'Modules.Tackquotes.Admin'))
                );
            case TackApiClient::CONNECTION_KEY_UNCHECKED:
                return $this->displayWarning(
                    $this->htmlText($this->trans('TackQuote is reachable, but the API key could not be checked. Try again in a few minutes.', [], 'Modules.Tackquotes.Admin'))
                );
            case TackApiClient::CONNECTION_WRONG_ADDRESS:
                // The ping 404'd and TackQuote's own /health answered at that host: the
                // API URL setting is wrong (usually missing /v1), so "try again" never helps.
                return $this->displayError(
                    $this->htmlText($this->trans('TackQuote answered, but not at the API address: check the TackQuote API URL setting (it should end in /v1).', [], 'Modules.Tackquotes.Admin'))
                );
            default:
                // displayError() prints its argument as HTML, and this text came from
                // whatever host the merchant typed into "TackQuote API URL" (or from a
                // TackQuote 403 such as the plan-limit sentence). Tools::safeOutput()
                // strips tags and HTML-escapes it (PrestaShop core, 1.7.0.0 through 9);
                // the wording is escaped once by htmlText().
                return $this->displayError(
                    $this->fillFormat(
                        $this->htmlText($this->trans('Could not connect to TackQuote: %s', [], 'Modules.Tackquotes.Admin')),
                        Tools::safeOutput($check['message'])
                    )
                );
        }
    }

    /**
     * The client processTestConnection() uses. A seam so the status-to-message mapping
     * can be tested without a network.
     *
     * @return TackApiClient
     */
    protected function connectionClient()
    {
        return new TackApiClient(
            Configuration::get(self::CONFIG_API_URL),
            Configuration::get(self::CONFIG_API_KEY),
            $this->version
        );
    }

    /**
     * @return string masked representation of the stored API key (for display only)
     */
    protected function maskedApiKey()
    {
        $key = (string) Configuration::get(self::CONFIG_API_KEY);
        if ($key === '') {
            return '';
        }

        return str_repeat('•', 8) . substr($key, -4);
    }

    /**
     * Build + render the settings form (HelperForm) and the "test connection" block.
     *
     * @return string
     */
    protected function renderForm()
    {
        $fieldsForm = [
            'form' => [
                'legend' => [
                    'title' => $this->trans('Connection', [], 'Modules.Tackquotes.Admin'),
                    'icon' => 'icon-cogs',
                ],
                'input' => [
                    [
                        'type' => 'text',
                        'label' => $this->trans('TackQuote API URL', [], 'Modules.Tackquotes.Admin'),
                        'name' => self::CONFIG_API_URL,
                        'desc' => $this->trans('Default is https://api.tackquote.com/v1. Change only if TackQuote support gives you a custom or staging API base URL (include the /v1 path, no trailing slash).', [], 'Modules.Tackquotes.Admin'),
                        'required' => true,
                    ],
                    [
                        'type' => 'password',
                        'label' => $this->trans('TackQuote API Key', [], 'Modules.Tackquotes.Admin'),
                        'name' => self::CONFIG_API_KEY,
                        'desc' => $this->maskedApiKey()
                            ? $this->fillFormat(
                                $this->htmlText($this->trans('Saved key: %s. Leave unchanged to keep it, or paste a new key to replace it.', [], 'Modules.Tackquotes.Admin')),
                                htmlspecialchars($this->maskedApiKey(), ENT_QUOTES, 'UTF-8')
                            )
                            : $this->htmlText($this->trans('Create an API key in TackQuote under Settings > Developer > API Keys.', [], 'Modules.Tackquotes.Admin')),
                        'required' => false,
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->trans('Show "Request a Quote" button on product pages', [], 'Modules.Tackquotes.Admin'),
                        'name' => self::CONFIG_ENABLE_WIDGET,
                        'is_bool' => true,
                        'values' => [
                            ['id' => 'active_on', 'value' => 1, 'label' => $this->trans('Yes', [], 'Modules.Tackquotes.Admin')],
                            ['id' => 'active_off', 'value' => 0, 'label' => $this->trans('No', [], 'Modules.Tackquotes.Admin')],
                        ],
                        'desc' => $this->trans('When enabled, shoppers see a "Request a Quote" button on product pages. Submitting it creates a quote request in TackQuote — it does not add to cart or affect checkout.', [], 'Modules.Tackquotes.Admin'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->trans('Button label', [], 'Modules.Tackquotes.Admin'),
                        'name' => self::CONFIG_BUTTON_LABEL,
                        'desc' => $this->trans('Text shown on the storefront button, e.g. "Request a Quote" or "Get a B2B quote".', [], 'Modules.Tackquotes.Admin'),
                        'required' => true,
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->trans('Quote-only (B2B catalog) mode', [], 'Modules.Tackquotes.Admin'),
                        'name' => self::CONFIG_QUOTE_ONLY,
                        'is_bool' => true,
                        'values' => [
                            ['id' => 'quote_only_on', 'value' => 1, 'label' => $this->trans('Yes', [], 'Modules.Tackquotes.Admin')],
                            ['id' => 'quote_only_off', 'value' => 0, 'label' => $this->trans('No', [], 'Modules.Tackquotes.Admin')],
                        ],
                        'desc' => $this->trans('Turns the storefront into a B2B catalog: "Add to cart" and checkout are refused by the server and shoppers request a quote instead. Your own Shop Parameters > Product Settings > Catalog mode setting is never written to — this applies per request, only to the shoppers selected below.', [], 'Modules.Tackquotes.Admin'),
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->trans('Apply quote-only to', [], 'Modules.Tackquotes.Admin'),
                        'name' => self::CONFIG_QUOTE_ONLY_SCOPE,
                        'options' => [
                            'query' => [
                                ['id' => TackQuoteOnlyMode::SCOPE_EVERYONE, 'name' => $this->trans('Everyone', [], 'Modules.Tackquotes.Admin')],
                                ['id' => TackQuoteOnlyMode::SCOPE_GUESTS, 'name' => $this->trans('Guests only (signed-in customers keep the cart)', [], 'Modules.Tackquotes.Admin')],
                                ['id' => TackQuoteOnlyMode::SCOPE_GROUPS, 'name' => $this->trans('Specific customer groups', [], 'Modules.Tackquotes.Admin')],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                        'desc' => $this->trans('"Guests only" is the usual B2B setup: approved buyers you have put in a group can still order, everyone else has to ask for a quote.', [], 'Modules.Tackquotes.Admin'),
                    ],
                    [
                        'type' => 'checkbox',
                        'label' => $this->trans('Customer groups', [], 'Modules.Tackquotes.Admin'),
                        'name' => self::CONFIG_QUOTE_ONLY_GROUPS,
                        'values' => [
                            'query' => $this->quoteOnlyGroupChoices(),
                            'id' => 'id_group',
                            'name' => 'name',
                        ],
                        'desc' => $this->trans('Only read when the scope above is "Specific customer groups". A visitor in any ticked group gets the quote-only storefront.', [], 'Modules.Tackquotes.Admin'),
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->trans('Keep prices visible in quote-only mode', [], 'Modules.Tackquotes.Admin'),
                        'name' => self::CONFIG_QUOTE_ONLY_PRICES,
                        'is_bool' => true,
                        'values' => [
                            ['id' => 'quote_only_prices_on', 'value' => 1, 'label' => $this->trans('Yes', [], 'Modules.Tackquotes.Admin')],
                            ['id' => 'quote_only_prices_off', 'value' => 0, 'label' => $this->trans('No', [], 'Modules.Tackquotes.Admin')],
                        ],
                        'desc' => $this->trans('PrestaShop hides prices whenever catalog mode is on unless "with prices" is also on. Leave this enabled to keep list prices on show; disable it for a price-on-request catalog.', [], 'Modules.Tackquotes.Admin'),
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->trans('Show a size and color grid', [], 'Modules.Tackquotes.Admin'),
                        'name' => TackOptionGrid::CONFIG_ENABLED,
                        'is_bool' => true,
                        'values' => [
                            ['id' => 'option_grid_on', 'value' => 1, 'label' => $this->trans('Yes', [], 'Modules.Tackquotes.Admin')],
                            ['id' => 'option_grid_off', 'value' => 0, 'label' => $this->trans('No', [], 'Modules.Tackquotes.Admin')],
                        ],
                        'desc' => $this->trans('On products with combinations, shoppers type a quantity for each size and color, then add them all to the cart or request one quote. It needs the "Request a Quote" button switched on. Products with customization fields and packs keep the normal form.', [], 'Modules.Tackquotes.Admin'),
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->trans('Show your prices in the grid to visitors', [], 'Modules.Tackquotes.Admin'),
                        'name' => TackOptionGrid::CONFIG_VISITOR_PRICES,
                        'is_bool' => true,
                        'values' => [
                            ['id' => 'grid_prices_on', 'value' => 1, 'label' => $this->trans('Yes', [], 'Modules.Tackquotes.Admin')],
                            ['id' => 'grid_prices_off', 'value' => 0, 'label' => $this->trans('No', [], 'Modules.Tackquotes.Admin')],
                        ],
                        'desc' => $this->trans('Visitors who are not signed in see the prices your store charges. Switch this off to show them no price in the grid. It does not change the rest of the product page.', [], 'Modules.Tackquotes.Admin'),
                    ],
                ],
                'submit' => [
                    'title' => $this->trans('Save', [], 'Modules.Tackquotes.Admin'),
                    'name' => 'submitTackQuotesSettings',
                ],
            ],
        ];

        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = (int) Context::getContext()->language->id;
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitTackQuotesSettings';
        $helper->currentIndex = $this->configureUrl();
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->fields_value = [
            self::CONFIG_API_URL => Configuration::get(self::CONFIG_API_URL) ?: self::DEFAULT_API_URL,
            self::CONFIG_API_KEY => '',
            self::CONFIG_BUTTON_LABEL => Configuration::get(self::CONFIG_BUTTON_LABEL) ?: self::DEFAULT_BUTTON_LABEL,
            self::CONFIG_ENABLE_WIDGET => (int) Configuration::get(self::CONFIG_ENABLE_WIDGET),
            self::CONFIG_QUOTE_ONLY => (int) Configuration::get(self::CONFIG_QUOTE_ONLY),
            self::CONFIG_QUOTE_ONLY_SCOPE => TackQuoteOnlyMode::normalizeScope(Configuration::get(self::CONFIG_QUOTE_ONLY_SCOPE)),
            self::CONFIG_QUOTE_ONLY_PRICES => (int) Configuration::get(self::CONFIG_QUOTE_ONLY_PRICES),
            TackOptionGrid::CONFIG_ENABLED => (int) Configuration::get(TackOptionGrid::CONFIG_ENABLED),
            TackOptionGrid::CONFIG_VISITOR_PRICES => (int) Configuration::get(TackOptionGrid::CONFIG_VISITOR_PRICES),
        ];

        // HelperForm renders a 'checkbox' input as one field per row named
        // "<input name>_<row id>" and reads its checked state from the matching
        // fields_value key (admin/themes/default/template/helpers/form/form.tpl:510-514
        // in PrestaShop 8.2). Nothing populates those keys automatically.
        $selectedGroups = TackQuoteOnlyMode::parseGroupIds(Configuration::get(self::CONFIG_QUOTE_ONLY_GROUPS));
        foreach ($this->quoteOnlyGroupChoices() as $group) {
            $helper->fields_value[self::CONFIG_QUOTE_ONLY_GROUPS . '_' . (int) $group['id_group']] =
                in_array((int) $group['id_group'], $selectedGroups, true) ? 1 : 0;
        }

        $formHtml = $helper->generateForm([$fieldsForm]);

        // "Test connection" block, appended below the HelperForm — mirrors the
        // WooCommerce plugin's separate "Test connection" form.
        $this->context->smarty->assign([
            'test_connection_url' => $this->configureUrl()
                . '&token=' . Tools::getAdminTokenLite('AdminModules'),
        ]);
        $testHtml = $this->fetch('module:tackquotes/views/templates/admin/configure.tpl');

        return $formHtml . $testHtml;
    }

    /**
     * The URL this module's Configure page posts back to, without a token.
     *
     * PrestaShop 1.7 and 8 render getContent() from the legacy AdminModulesController,
     * whose init() sets AdminController::$currentIndex to
     * "index.php?controller=AdminModules", so appending "&configure=<name>" is the
     * Configure URL. That is the path every installed copy of this module has used.
     *
     * PrestaShop 9 deleted controllers/admin/AdminModulesController.php. getContent() is
     * called from the Symfony ModuleController::configureModuleAction()
     * (src/PrestaShopBundle/Controller/Admin/Improve/ModuleController.php:102-135 in
     * 9.2.0), whose URL is a Symfony route, so a legacy "index.php?controller=..." form
     * action no longer points at the page that runs getContent(). The v9 docs ("Adding a
     * configuration page (Legacy architecture)") build it with Link::getAdminLink(), which
     * converts the legacy parameters to that route (classes/Link.php:754-838), and so do
     * PrestaShop's own native modules (ps_emailsubscription). `tab_module` is kept because
     * it is not a route parameter, so the URL always carries a query string for HelperForm
     * to append "&token=..." to (admin-dev/.../helpers/form/form.tpl:18). `module_name` is
     * kept for parity with ps_emailsubscription's call, which passes exactly these three.
     *
     * Not used on 1.7/8: Link::getAdminLink() only took ($controller, $withToken) before
     * 1.7.5, so the extra arguments would be ignored there and "&configure" lost.
     *
     * UNVERIFIED in a running PrestaShop 9 back office; derived from 9.2.0 source.
     *
     * @return string
     */
    protected function configureUrl()
    {
        if (version_compare($this->runningPrestaShopVersion(), '9.0.0', '>=')) {
            return $this->context->link->getAdminLink('AdminModules', false, [], [
                'configure' => $this->name,
                'tab_module' => $this->tab,
                'module_name' => $this->name,
            ]);
        }

        return AdminController::$currentIndex . '&configure=' . $this->name;
    }

    /**
     * The PrestaShop version this request is running on. A method so the version-guarded
     * paths can be exercised by tests/QuoteOnlyModeTest.php, where _PS_VERSION_ is fixed.
     *
     * @return string
     */
    protected function runningPrestaShopVersion()
    {
        return (string) _PS_VERSION_;
    }

    /**
     * Storefront "Request a Quote" button on the product page.
     * Hook: displayProductActions — the PS 1.7/8/9 hook for action
     * buttons near "Add to cart" on the product detail page.
     *
     * @param array $params hook params, includes 'product'
     *
     * @return string
     */
    public function hookDisplayProductActions($params)
    {
        // THE COUPLING THAT MUST NOT BITE US.
        //
        // In the classic theme this hook is called from
        // themes/classic/templates/catalog/_partials/product-add-to-cart.tpl:64,
        // and line 26 of that same file wraps everything from there down in
        // `{if !$configuration.is_catalog}`. So the moment the cart is disabled the
        // theme stops calling this hook at all — removing "Add to cart" would take
        // the quote button with it, exactly the way the WooCommerce plugin's button
        // hung off the add-to-cart form.
        //
        // The fix is not to render here anyway (a custom theme may well still call
        // this hook in catalog mode, and we would then emit the widget twice with
        // duplicate DOM ids). It is to publish the widget on a hook that survives:
        // hookDisplayProductAdditionalInfo() below, with hookDisplayFooter() as a
        // last-resort net. Exactly one of the three ever renders.
        if ($this->quoteOnlyRequest) {
            return '';
        }

        return $this->renderQuoteWidget($params);
    }

    /**
     * Storefront "Request a Quote" button in quote-only mode.
     *
     * Hook: displayProductAdditionalInfo — called from
     * themes/classic/templates/catalog/_partials/product-additional-info.tpl:26,
     * which product.tpl:126-128 includes INSIDE the add-to-cart <form> but OUTSIDE
     * the `{if !$configuration.is_catalog}` guard. That is what makes it the right
     * home for the CTA once the cart is gone: nothing in core suppresses it in
     * catalog mode. (Verified against PrestaShop 8.2 source, not against docs.)
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayProductAdditionalInfo($params)
    {
        if (!$this->quoteOnlyRequest) {
            return '';
        }

        return $this->renderQuoteWidget($params);
    }

    /**
     * Last-resort safety net for themes that render neither hook above.
     *
     * Both product-page hooks are emitted by TEMPLATES, so a theme is free not to
     * call them. If that theme also honours `$configuration.is_catalog` — which it
     * must, or the cart button stays visible — the shopper would be left with no
     * cart and no quote CTA. A footer button is poor placement, and that is the
     * point: it is the visible symptom of a theme that needs a template tweak, not
     * a silent dead end. Renders only if nothing else on this page already did.
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayFooter($params)
    {
        if (!$this->quoteOnlyRequest || $this->quoteWidgetRendered) {
            return '';
        }
        if (!($this->context->controller instanceof ProductController)) {
            return '';
        }

        // ProductController::$product is protected, so the id comes from the request
        // the same way ProductController::init() reads it
        // (controllers/front/ProductController.php:127).
        return $this->renderQuoteWidget(
            ['product' => ['id_product' => (int) Tools::getValue('id_product')]],
            true
        );
    }

    /**
     * Render the quote widget once per page.
     *
     * @param array $params hook params, includes 'product'
     * @param bool $isFallback rendered by the displayFooter net rather than in place
     *
     * @return string
     */
    protected function renderQuoteWidget($params, $isFallback = false)
    {
        if ($this->quoteWidgetRendered) {
            return '';
        }
        if (!$this->isQuoteCtaReady()) {
            return '';
        }

        $product = isset($params['product']) ? $params['product'] : null;
        $productId = 0;
        if (is_array($product) && isset($product['id_product'])) {
            $productId = (int) $product['id_product'];
        } elseif (is_object($product) && isset($product->id)) {
            $productId = (int) $product->id;
        }

        if (!$productId) {
            return '';
        }

        // Prefill the name fields for a signed-in customer from the shop's own record.
        // `$this->context->customer` is always a Customer object in a front-office
        // context, but it is only a REAL person once isLogged() is true — a guest gets an
        // empty object whose firstname/lastname would render as ''. Guests therefore get
        // empty inputs, which is the point: nothing about the buyer is guessed.
        $customerFirstName = '';
        $customerLastName = '';

        if (isset($this->context->customer) && $this->context->customer->isLogged()) {
            $customerFirstName = (string) $this->context->customer->firstname;
            $customerLastName = (string) $this->context->customer->lastname;
        }

        // A quick view has this form too, beside the page's own: no id may be on the page twice.
        $uid = 'tackquotes-' . bin2hex(random_bytes(4));
        $this->context->smarty->assign([
            'tackquotes_uid' => $uid,
            'tackquotes_product_id' => $productId,
            'tackquotes_button_label' => Configuration::get(self::CONFIG_BUTTON_LABEL) ?: self::DEFAULT_BUTTON_LABEL,
            // Plain text, escaped once by the template: {l} returns its translation unescaped
            // (smartyTranslate in config/smartyfront.config.inc.php, 8.2.0 and 9.0.0), and a
            // modifier on {l}'s d= parameter escapes the domain name, not the output.
            'tackquotes_msg_success' => $this->plainText($this->trans('Quote request sent. Check your email for a link to the quote.', [], 'Modules.Tackquotes.Shop')),
            'tackquotes_msg_network_error' => $this->plainText($this->trans('Could not reach TackQuote. Please try again.', [], 'Modules.Tackquotes.Shop')),
            'tackquotes_ajax_url' => $this->context->link->getModuleLink('tackquotes', 'quoterequest', [], true),
            'tackquotes_customer_firstname' => $customerFirstName,
            'tackquotes_customer_lastname' => $customerLastName,
            'tackquotes_quote_only' => (bool) $this->quoteOnlyRequest,
            'tackquotes_fallback_placement' => (bool) $isFallback,
            // Lane n10 G3: built and escaped by TackQuotesRegistrationForm::html(); '' when
            // TackQuote has no policy for this store (an older TackQuote answers 404).
            'tackquotes_registration_html' => TackQuotesRegistrationForm::html($this->individualRegistrationPolicy(), $uid . '-reg'),
        ]);

        $this->quoteWidgetRendered = true;

        return $this->fetch('module:tackquotes/views/templates/hook/quote_button.tpl');
    }

    /**
     * The size and color grid's empty element, under the product.
     *
     * Hook: displayFooterProduct, called once by product.tpl's product_footer block, full
     * width and outside everything a combination change replaces (classic theme, 8.2.9).
     * A theme that does not call it shows no grid and loses nothing.
     *
     * @param array $params hook params, includes 'product'
     *
     * @return string
     */
    public function hookDisplayFooterProduct($params)
    {
        if (!$this->isOptionGridReady()) {
            return '';
        }
        $product = is_array($params) && isset($params['product']) ? $params['product'] : null;
        $productId = is_object($product) && isset($product->id) ? (int) $product->id : 0;
        // A LazyArray on 1.7 and later: an object that is read like an array.
        if (!$productId && (is_array($product) || $product instanceof ArrayAccess) && isset($product['id_product'])) {
            $productId = (int) $product['id_product'];
        }
        if ($this->optionGrid()->product($productId) === null) {
            return '';
        }
        $this->context->smarty->assign([
            'tackquotes_grid_product' => $productId,
            'tackquotes_grid_url' => $this->context->link->getModuleLink('tackquotes', 'optiongrid', [], true),
            'tackquotes_grid_cart_url' => $this->context->link->getPageLink('cart', null, null, ['action' => 'show']),
            'tackquotes_grid_script' => $this->getPathUri() . 'views/js/shared/option-grid.js?v=' . $this->version,
        ]);

        return $this->fetch('module:tackquotes/views/templates/hook/option_grid.tpl');
    }

    /**
     * Can a grid be drawn at all? Its quote button uses the quote form, so it needs that
     * too, and a TackQuote that says it has the grid.
     *
     * @return bool
     */
    protected function isOptionGridReady()
    {
        return TackOptionGrid::isEnabled() && $this->isQuoteCtaReady() && $this->optionGrid()->isSupported();
    }

    /** @return TackOptionGrid */
    public function optionGrid()
    {
        return new TackOptionGrid($this->context, $this->connectionClient());
    }

    /**
     * The grid's lines of one quote request; empty when there is nothing to quote.
     *
     * @param int $productId
     * @param mixed $lines posted JSON
     *
     * @return array
     */
    public function optionGridQuoteLines($productId, $lines)
    {
        $grid = $this->optionGrid();
        $product = TackOptionGrid::isEnabled() ? $grid->product($productId) : null;

        return $product === null ? [] : $grid->quoteLines($product, TackOptionGrid::parseLines($lines, TackOptionGrid::MAX_VARIANTS));
    }

    /**
     * One request of the grid's script, as [HTTP status, body].
     *
     * @param string $do grid, check or add
     * @param int $productId
     * @param mixed $lines posted JSON
     * @param string $token the shop's front office token, needed to add
     *
     * @return array
     */
    public function answerOptionGrid($do, $productId, $lines, $token)
    {
        $unavailable = [503, ['success' => false, 'code' => 'unavailable']];
        if (!$this->isOptionGridReady()) {
            return $unavailable;
        }
        $grid = $this->optionGrid();
        $product = $grid->product($productId);
        $data = null;
        if ($do === 'grid') {
            $data = $product === null ? null : $grid->describe($product);
            if ($data === null) {
                $data = ['status' => 'none'];
            }
        } elseif ($product !== null && $do === 'check') {
            $data = $grid->evaluate($product, TackOptionGrid::parseLines($lines));
        } elseif ($product !== null && $do === 'add') {
            // CartController's own two conditions: a real visitor (no carts for robots),
            // and this shop's token.
            if (!$this->context->cookie->exists() || !hash_equals((string) Tools::getToken(false), (string) $token)) {
                return [403, ['success' => false, 'code' => 'token']];
            }
            $typed = TackOptionGrid::parseLines($lines);
            if ($typed && count($typed) <= TackOptionGrid::MAX_LINES) {
                $data = $grid->add($product, $typed);
            }
        }

        return $data === null ? $unavailable : [200, ['success' => true, 'data' => $data]];
    }

    /**
     * Enqueue the button's CSS/JS on product pages, and on every page that can open a product
     * in the theme's quick view: that view is the product's own templates, button included.
     *
     * @param array $params
     */
    public function hookDisplayHeader($params)
    {
        if (!(int) Configuration::get(self::CONFIG_ENABLE_WIDGET)) {
            return;
        }
        $isProduct = $this->context->controller instanceof ProductController;
        if (!$isProduct && !$this->canOpenQuickView()) {
            return;
        }

        $this->registerAsset('tackquotes-style', 'css/tackquotes.css');
        $this->registerAsset('tackquotes-script', 'js/tackquotes.js');
        if ($isProduct && $this->isOptionGridReady()) {
            $this->registerAsset('tackquotes-option-grid', 'js/option-grid.js');
        }
    }

    /**
     * Any page may list products (category, search, home, a CMS page with a product module), and
     * nothing says which does. Checkout and the customer's own pages do not. The shop's
     * PS_QUICK_VIEW setting is no answer: the classic theme prints its quick view link whatever
     * it says (8.2.9, catalog/_partials/miniatures/product.tpl).
     *
     * @return bool
     */
    private function canOpenQuickView()
    {
        $controller = $this->context->controller;
        $page = isset($controller->php_self) ? (string) $controller->php_self : '';

        return $this->isQuoteCtaReady()
            && empty($controller->auth)
            && !in_array($page, ['order', 'authentication', 'password', 'registration'], true);
    }

    /**
     * One of this module's own files, with the module's version in its address: a returning
     * shopper's browser would otherwise keep the file of the version before.
     *
     * - PrestaShop 8.0 and later: the `version` option (FrontController::registerJavascript()
     *   and registerStylesheet(); 1.7 ignores it).
     * - 1.7 looks for the file under the whole address, `?v=` included, and finds none. A
     *   `remote` file is printed as given. That skips a theme's own copy of the file, so a shop
     *   with one, or a right-to-left page, keeps the plain address.
     * - Combined files ("Smart cache"): no version. The joined file has its own name, renewed by
     *   the release's upgrade/upgrade-<version>.php, and PrestaShop 8.0.0 would look for a file
     *   called "...js?1.7.1" and put its path in the joined file instead of the script.
     *
     * @param string $id
     * @param string $file below views/
     */
    protected function registerAsset($id, $file)
    {
        $isCss = substr($file, -4) === '.css';
        $path = 'modules/' . $this->name . '/views/' . $file;
        $params = [];
        if (!Configuration::get($isCss ? 'PS_CSS_THEME_CACHE' : 'PS_JS_THEME_CACHE')) {
            if (version_compare($this->coreVersion(), '8.0.0', '>=')) {
                $params = ['version' => $this->version];
            } elseif (!$this->isThemeFile($path) && !($isCss && !empty($this->context->language->is_rtl))) {
                $path = $this->getPathUri() . 'views/' . $file . '?v=' . $this->version;
                $params = ['server' => 'remote'];
            }
        }
        if ($isCss) {
            $this->context->controller->registerStylesheet($id, $path, $params);
        } else {
            $this->context->controller->registerJavascript($id, $path, $params);
        }
    }

    /**
     * Does the theme, or the one it is based on, bring its own copy of this file?
     *
     * @param string $path
     *
     * @return bool
     */
    private function isThemeFile($path)
    {
        foreach (['_PS_THEME_DIR_', '_PS_PARENT_THEME_DIR_'] as $dir) {
            if (defined($dir) && constant($dir) && is_file(constant($dir) . $path)) {
                return true;
            }
        }

        return false;
    }

    /** @return string PrestaShop's version; a seam for the tests */
    protected function coreVersion()
    {
        return _PS_VERSION_;
    }

    /**
     * QUOTE-ONLY ENFORCEMENT. This is the guard.
     *
     * Hook: actionFrontControllerInitBefore — the first statement of
     * FrontController::init() (classes/controller/FrontController.php:264-269 in
     * PrestaShop 8.2), so it runs before any controller does its own work, and long
     * after config/config.inc.php:272 has put the visitor's Customer on the context.
     *
     * Two things happen here, in this order:
     *
     * 1. A cart-mutating request is REFUSED outright. This is the answer to a
     *    crafted POST/GET: the theme is irrelevant, hiding a button is irrelevant,
     *    the request dies here without CartController ever running updateCart().
     *
     * 2. PrestaShop's own catalog mode is switched on FOR THIS REQUEST ONLY, which
     *    hands us core's whole enforcement surface for free — Cart::updateQty()
     *    refusing at classes/Cart.php:1563-1569, Cart::checkQuantities() at
     *    classes/Cart.php:4120, CartController::initContent() redirecting the cart
     *    page at controllers/front/CartController.php:99, the ajax cart endpoints at
     *    :126 and :166, and checkout itself at
     *    controllers/front/OrderController.php:246.
     *
     * `Configuration::set()` is the right tool and not a hack: its own docblock
     * reads "Set TEMPORARY a single configuration value"
     * (classes/Configuration.php:369-376) and its body writes only the in-memory
     * caches — no Db call anywhere in classes/Configuration.php:377-406. The
     * persistent setting a merchant edits in Shop Parameters > Product Settings is
     * written by Configuration::updateValue(), which this module never calls for
     * PS_CATALOG_MODE. See the README for why driving the real setting was rejected.
     *
     * @param array $params hook params, includes 'controller'
     */
    public function hookActionFrontControllerInitBefore($params)
    {
        // Belt and braces: this hook is front-office only, but if it were ever
        // reached with the back office bootstrapped, flipping catalog mode in the
        // request that renders Shop Parameters would show the merchant a switch
        // position they never chose.
        if (defined('_PS_ADMIN_DIR_')) {
            return;
        }

        $controller = isset($params['controller']) ? $params['controller'] : null;
        if (!is_object($controller)) {
            return;
        }

        if (!$this->isQuoteOnlyActive()) {
            return;
        }

        $page = isset($controller->php_self) ? (string) $controller->php_self : '';
        if (in_array($page, self::POST_PURCHASE_PAGES, true)) {
            return;
        }

        if ($page === 'cart' && TackQuoteOnlyMode::isCartMutationRequest($_GET, $_POST)) {
            $this->refuseCartMutation();
            // refuseCartMutation() never returns.
        }

        $this->quoteOnlyRequest = true;

        // Written at both scopes because Configuration::get() resolves shop-scoped
        // before global (classes/Configuration.php:246-252) and a shop may hold a
        // shop-level PS_CATALOG_MODE row that a global-only override would lose to.
        Configuration::set('PS_CATALOG_MODE', 1);
        Configuration::set('PS_CATALOG_MODE', 1, 0, 0);

        // PrestaShop hides every price in catalog mode unless this second flag is on
        // (src/Core/Product/ProductPresentationSettings.php:46). A B2B catalog that
        // still shows list prices is the common case, so the merchant chooses.
        $withPrices = (int) Configuration::get(self::CONFIG_QUOTE_ONLY_PRICES) ? 1 : 0;
        Configuration::set('PS_CATALOG_MODE_WITH_PRICES', $withPrices);
        Configuration::set('PS_CATALOG_MODE_WITH_PRICES', $withPrices, 0, 0);
    }

    /**
     * Refuse a cart mutation. Does not return.
     */
    protected function refuseCartMutation()
    {
        $message = $this->trans(
            'This store is quote-only, so products cannot be added to a cart. Use "Request a Quote" on the product page instead.',
            [],
            'Modules.Tackquotes.Shop'
        );

        if (Tools::getValue('ajax')) {
            // CartController's own ajax error envelope
            // (controllers/front/CartController.php:154-158), so the theme's existing
            // cart JS renders the message instead of failing silently.
            header('Content-Type: application/json', true, 403);
            echo json_encode(['hasError' => true, 'errors' => [$message], 'quantity' => 0]);
            exit;
        }

        // Non-ajax: send them back to the product without performing the mutation.
        // This mirrors what core does for the same situation
        // (controllers/front/CartController.php:99-101) rather than serving a 403
        // page to a shopper whose only mistake was a page cached from before the
        // merchant flipped the switch.
        $idProduct = (int) Tools::getValue('id_product');
        $url = $idProduct
            ? $this->context->link->getProductLink($idProduct)
            : $this->context->link->getPageLink('index');

        Tools::redirect($url);
        exit;
    }

    /**
     * Is quote-only mode active for the visitor making this request?
     *
     * @return bool
     */
    protected function isQuoteOnlyActive()
    {
        $customer = isset($this->context->customer) ? $this->context->customer : null;
        $isLogged = is_object($customer) && $customer->isLogged();

        return TackQuoteOnlyMode::applies(
            [
                'enabled' => (bool) (int) Configuration::get(self::CONFIG_QUOTE_ONLY),
                'ctaReady' => $this->isQuoteCtaReady(),
                'scope' => Configuration::get(self::CONFIG_QUOTE_ONLY_SCOPE),
                'groups' => Configuration::get(self::CONFIG_QUOTE_ONLY_GROUPS),
            ],
            $isLogged,
            $this->currentCustomerGroupIds(),
            $this->isEmployeePreview()
        );
    }

    /**
     * Can the quote CTA actually render right now?
     *
     * Mirrors exactly the two conditions renderQuoteWidget() enforces. If this is
     * false, quote-only must not engage — see TackQuoteOnlyMode::applies().
     *
     * @return bool
     */
    protected function isQuoteCtaReady()
    {
        return (bool) (int) Configuration::get(self::CONFIG_ENABLE_WIDGET)
            && (string) Configuration::get(self::CONFIG_API_KEY) !== ''
            // Lane n10 G5: a key TackQuote refused hides the button until Test connection passes.
            && !$this->isKeyRevoked();
    }

    /**
     * Every customer group the current visitor belongs to.
     *
     * Customer::getGroupsStatic(0) answers with PS_UNIDENTIFIED_GROUP for a visitor
     * who is not signed in (classes/Customer.php:1098-1100), so this is correct for
     * anonymous traffic too and there is no separate branch for it.
     *
     * @return int[]
     */
    protected function currentCustomerGroupIds()
    {
        $customer = isset($this->context->customer) ? $this->context->customer : null;
        $idCustomer = is_object($customer) ? (int) $customer->id : 0;

        return array_map('intval', (array) Customer::getGroupsStatic($idCustomer));
    }

    /**
     * Is this an employee previewing the storefront from the back office?
     *
     * Reproduces core's own product-preview test
     * (controllers/front/ProductController.php:136-142) rather than calling
     * ProductController::isPreview(): that flag is set inside init(), and this class
     * is consulted from actionFrontControllerInitBefore, i.e. before init() runs, so
     * isPreview() would still be false and the exemption would never fire. The
     * comparison is hash_equals rather than core's `==` because there is no reason
     * for a token check here to be timing-variable.
     *
     * PrestaShop 9 replaced that check. ProductController::init() now asks the
     * LegacyAdminTokenValidator service, which validates `adtoken` as a Symfony CSRF
     * token held in the employee's back-office session
     * (controllers/front/ProductController.php:135-141 and
     * src/PrestaShopBundle/Security/Admin/LegacyAdminTokenValidator.php in 9.2.0), and
     * Tools::getAdminToken() itself now returns the Symfony user token whenever a kernel
     * container exists (classes/Tools.php:1256-1266). The 1.7/8 hash below can therefore
     * never match a 9.x preview token, and calling it from the front office is not
     * something 9.x documents as safe. So on 9.x this answers false: an employee preview
     * sees the quote-only storefront, exactly as native catalog mode treats a preview.
     * That fails CLOSED — no shopper can reach the cart through it. Calling core's
     * validator from here was rejected: it builds and starts a session on the main
     * request, and ProductController::init() does the same moments later.
     * UNVERIFIED in a running 9.x shop.
     *
     * @return bool
     */
    protected function isEmployeePreview()
    {
        if ('1' !== Tools::getValue('preview')) {
            return false;
        }

        if (version_compare($this->runningPrestaShopVersion(), '9.0.0', '>=')) {
            return false;
        }

        $expected = Tools::getAdminToken(
            'AdminProducts'
            . (int) Tab::getIdFromClassName('AdminProducts')
            . (int) Tools::getValue('id_employee')
        );

        if (!is_string($expected) || $expected === '') {
            return false;
        }

        return hash_equals($expected, (string) Tools::getValue('adtoken'));
    }

    /**
     * Customer groups offered in the settings form.
     *
     * @return array
     */
    protected function quoteOnlyGroupChoices()
    {
        $groups = Group::getGroups(
            (int) $this->context->language->id,
            (int) $this->context->shop->id
        );

        return is_array($groups) ? $groups : [];
    }

    /**
     * Group ids ticked on the submitted settings form.
     *
     * @return int[]
     */
    protected function submittedQuoteOnlyGroupIds()
    {
        $ids = [];
        foreach ($this->quoteOnlyGroupChoices() as $group) {
            $idGroup = (int) $group['id_group'];
            if (Tools::getValue(self::CONFIG_QUOTE_ONLY_GROUPS . '_' . $idGroup)) {
                $ids[] = $idGroup;
            }
        }

        return $ids;
    }
}
