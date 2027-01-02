<?php

/**
 * The seller's registration policy turned into form fields, and the shopper's answers
 * turned back into the quote request's `company` and `customFields` (lane n10).
 *
 * The policy comes from TackQuote's `GET /integrations/prestashop/registration-config`
 * (TackApiClient::getRegistrationConfig()), the shape the Magento and WooCommerce plugins
 * render. TackQuote validates every answer again; this class only lets the shopper see
 * and fill in what the seller requires, instead of meeting a refusal after pressing Send.
 *
 * Degrades: with no policy (an older TackQuote answers 404, or no answer) fields() is
 * empty and collect() returns nothing, so the form is exactly the built-in one.
 *
 * Pure: no PrestaShop object is touched, so tests/RegistrationFormTest.php runs it as is.
 */
class TackQuotesRegistrationForm
{
    /** Seconds a fetched policy is reused. A policy change shows on the storefront within this. */
    const TTL = 300;

    /** The company detail keys TackQuote accepts in `company` (StorefrontPluginQuoteRequestDto). */
    const COMPANY_KEYS = [
        'phone', 'website', 'taxRegistrationNumber', 'addressLine1', 'addressLine2',
        'city', 'state', 'postalCode', 'country', 'contactTitle',
    ];

    /** Custom question types TackQuote defines (registration-policy.ts `CustomFieldType`). */
    const CUSTOM_TYPES = ['text', 'textarea', 'number', 'select', 'checkbox', 'date'];

    /** Longest answer sent for one field. */
    const MAX_ANSWER = 1000;

    /**
     * The fields to render, in order: the company details the seller requires (for a
     * company request), then the seller's own questions.
     *
     * @param array<string, mixed>|null $config The policy, or null.
     *
     * @return list<array{group: string, key: string, name: string, label: string, type: string, required: bool, options: list<string>, appliesTo: string}>
     */
    public static function fields($config)
    {
        if (!is_array($config)) {
            return array();
        }
        $out = array();
        $labels = is_array(self::v($config, 'companyFieldLabels', null)) ? $config['companyFieldLabels'] : array();
        $required = is_array(self::v($config, 'requiredCompanyFields', null)) ? $config['requiredCompanyFields'] : array();
        if ((self::v($config, 'allowCompany', true)) !== false) {
            foreach ($required as $key) {
                if (!is_string($key) || !in_array($key, self::COMPANY_KEYS, true)) {
                    continue;
                }
                $out[] = [
                    'group' => 'company',
                    'key' => $key,
                    'name' => 'tq_company[' . $key . ']',
                    'label' => is_string(self::v($labels, $key, null)) ? $labels[$key] : $key,
                    'type' => 'text',
                    'required' => true,
                    'options' => array(),
                    'appliesTo' => 'company',
                ];
            }
        }
        $custom = is_array(self::v($config, 'customFields', null)) ? $config['customFields'] : array();
        foreach ($custom as $field) {
            if (!is_array($field)) {
                continue;
            }
            $key = self::v($field, 'key', null);
            if (!is_string($key) || preg_match('/^[A-Za-z0-9_\-]{1,64}$/D', $key) !== 1) {
                continue;
            }
            $type = in_array(self::v($field, 'type', 'text'), self::CUSTOM_TYPES, true) ? (string) $field['type'] : 'text';
            $applies = in_array(self::v($field, 'appliesTo', 'both'), ['company', 'buyer', 'both'], true)
                ? (string) (self::v($field, 'appliesTo', 'both')) : 'both';
            $options = array();
            foreach ((is_array(self::v($field, 'options', null)) ? $field['options'] : array()) as $option) {
                if (is_string($option) && $option !== '') {
                    $options[] = $option;
                }
            }
            $out[] = [
                'group' => 'custom',
                'key' => $key,
                'name' => 'tq_custom[' . $key . ']',
                'label' => is_string(self::v($field, 'label', null)) && $field['label'] !== '' ? $field['label'] : $key,
                'type' => $type,
                'required' => (self::v($field, 'required', false)) === true,
                'options' => $options,
                'appliesTo' => $applies,
            ];
        }

        return $out;
    }

    /**
     * The shopper's answers for the quote request. Only keys the policy names are read
     * (the form is public, so a crafted post must not add fields), and an empty answer
     * is omitted rather than sent as "".
     *
     * @param array<string, mixed>|null $config    The policy, or null.
     * @param mixed                     $company   The posted `tq_company` array.
     * @param mixed                     $custom    The posted `tq_custom` array.
     * @param bool                      $isCompany Whether this is a company request.
     *
     * @return array{company?: array<string, string>, customFields?: array<string, string|bool>}
     */
    public static function collect($config, $company, $custom, $isCompany)
    {
        $companyAnswers = array();
        $customAnswers = array();
        $company = is_array($company) ? $company : array();
        $custom = is_array($custom) ? $custom : array();
        foreach (self::fields($config) as $field) {
            if (($field['appliesTo'] === 'company' && !$isCompany) || ($field['appliesTo'] === 'buyer' && $isCompany)) {
                continue;
            }
            $source = $field['group'] === 'company' ? $company : $custom;
            $raw = self::v($source, $field['key'], null);
            if ($field['type'] === 'checkbox') {
                $customAnswers[$field['key']] = in_array($raw, ['1', 'on', 'true', true, 1], true);
                continue;
            }
            if (!is_scalar($raw)) {
                continue;
            }
            $value = trim((string) $raw);
            if ($value === '') {
                continue;
            }
            $value = function_exists('mb_substr') ? mb_substr($value, 0, self::MAX_ANSWER) : substr($value, 0, self::MAX_ANSWER);
            if ($field['group'] === 'company') {
                $companyAnswers[$field['key']] = $value;
            } else {
                $customAnswers[$field['key']] = $value;
            }
        }
        $out = array();
        if ($companyAnswers !== array()) {
            $out['company'] = $companyAnswers;
        }
        if ($customAnswers !== array()) {
            $out['customFields'] = $customAnswers;
        }

        return $out;
    }

    /**
     * The fields as HTML for the request form. Every value is escaped. Each wrapper carries
     * `data-tq-applies` (company, buyer or both) so the form shows a field only for the
     * request it applies to; `required` is set only on fields that apply to both, so a
     * hidden field never blocks the browser's submit (TackQuote checks the rest).
     *
     * @param array<string, mixed>|null $config The policy, or null.
     */
    public static function html($config, $idPrefix = 'tackquotes-reg')
    {
        $html = '';
        foreach (self::fields($config) as $i => $field) {
            $id = $idPrefix . '-' . $i;
            $label = self::e($field['label']) . ($field['required'] ? ' *' : '');
            $req = $field['required'] && $field['appliesTo'] === 'both' ? ' required' : '';
            $attrs = ' id="' . self::e($id) . '" name="' . self::e($field['name']) . '"' . $req;
            switch ($field['type']) {
                case 'textarea':
                    $control = '<textarea class="form-control"' . $attrs . ' maxlength="' . self::MAX_ANSWER . '"></textarea>';
                    break;
                case 'select':
                    $control = '<select class="form-control"' . $attrs . '><option value=""></option>';
                    foreach ($field['options'] as $option) {
                        $control .= '<option value="' . self::e($option) . '">' . self::e($option) . '</option>';
                    }
                    $control .= '</select>';
                    break;
                case 'checkbox':
                    $control = '<input type="checkbox" value="1"' . $attrs . '>';
                    break;
                default:
                    $type = in_array($field['type'], ['number', 'date'], true) ? $field['type'] : 'text';
                    $control = '<input type="' . $type . '" class="form-control"' . $attrs . ' maxlength="' . self::MAX_ANSWER . '">';
            }
            $html .= '<div class="form-group tackquotes-field tackquotes-reg-field" data-tq-applies="' . self::e($field['appliesTo']) . '">'
                . '<label for="' . self::e($id) . '">' . $label . '</label>' . $control . '</div>';
        }

        return $html;
    }

    /**
     * The one line a shopper sees when a quote request fails (lane n10 G4). TackQuote's text is
     * never shown as it is, except a sentence about the seller's own questions ("Industry is
     * required."). What it refuses is said in the store's words: the email, or the names of the
     * fields. Anything else, a key or plan message too, is the store's one general line. The
     * caller writes the original to the store's log.
     *
     * @param array{status: int, code: string, fields?: string[]}|null $failure ApiClient::$lastFailure.
     * @param string $serverMessage
     * @param array  $say `unavailable`, `email`, `check` (with one %s), `company_only`,
     *                    `work_email`, and `labels`: the shopper's name of a field, by the first
     *                    part of its path.
     */
    public static function shopperError($failure, $serverMessage, $say)
    {
        $status = is_array($failure) ? (int) (self::v($failure, 'status', 0)) : 0;
        if ($status !== 400 && $status !== 422) {
            return $say['unavailable'];
        }

        $fields = [];
        foreach (self::v($failure, 'fields', []) as $path) {
            $path = explode('.', (string) $path);
            $fields[] = $path[0];
        }
        if (in_array('buyerEmail', $fields, true)) {
            return $say['email'];
        }
        $named = array_unique(array_values(array_intersect_key($say['labels'], array_flip($fields))));
        if ($named) {
            return sprintf($say['check'], implode(', ', $named));
        }
        $message = trim($serverMessage);
        if ($fields || strlen($message) > 1000) {
            return $say['unavailable'];
        }
        if (strpos($message, 'A company name is required to register') === 0) {
            return $say['company_only'];
        }
        if (strpos($message, 'Please register with your company email address.') === 0) {
            return $say['work_email'];
        }

        // One sentence for each question, each with the seller's own name for it.
        return preg_match(
            '/ (?:is required|must be (?:accepted|a number|a valid date|an email address|a phone number'
            . '|255 characters or fewer|one of: [^\r\n]+))\.$/',
            $message
        ) === 1 ? $message : $say['unavailable'];
    }

    /** Whether the failure is TackQuote refusing the key itself (revoked, expired or unknown). */
    public static function isKeyRevoked($failure)
    {
        return is_array($failure) && (int) (self::v($failure, 'status', 0)) === 401
            && (self::v($failure, 'code', '')) === 'api_key_invalid';
    }

    /**
     * The value stored for a revoked key: a hash, so the key itself is never written
     * twice, and a newly saved key starts clean (its hash differs).
     */
    public static function revokedMarker($apiKey)
    {
        return substr(hash('sha256', (string) $apiKey), 0, 16);
    }

    /** `$array[$key]` when set, else the default (PHP 5.6 has no `??`). */
    private static function v($array, $key, $default)
    {
        return is_array($array) && array_key_exists($key, $array) && $array[$key] !== null ? $array[$key] : $default;
    }

    private static function e($value)
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
