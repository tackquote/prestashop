<?php

/**
 * Thin HTTP client for the Tack (TackQuote) API, using cURL.
 *
 * Mirrors Tack_Api_Client in the TackQuote WooCommerce plugin
 * (integrations/wordpress/tack-quotes/includes/class-tack-api-client.php):
 * same headers, same auth scheme (Bearer + X-Api-Key), same JSON contract.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class TackApiClient
{
    /** @var string */
    protected $baseUrl;

    /** @var string */
    protected $apiKey;

    /** @var string */
    protected $moduleVersion;

    /**
     * @param string $baseUrl e.g. https://api.tackquote.com/v1 (no trailing slash).
     * @param string $apiKey tenant's TackQuote API key
     * @param string $moduleVersion the installed module's version (TackQuotes::$version),
     *                              sent in the User-Agent. Optional so an older caller
     *                              still constructs the client.
     */
    public function __construct($baseUrl, $apiKey, $moduleVersion = '')
    {
        $this->baseUrl = rtrim((string) $baseUrl, '/');
        $this->apiKey = (string) $apiKey;
        $this->moduleVersion = (string) $moduleVersion;
    }

    /**
     * The User-Agent sent to TackQuote. It used to be the literal
     * "TackQuotes-PrestaShop/1.0.0" whatever version was installed; it now carries the
     * real module version, or no version at all when the caller did not supply one.
     * Nothing on the TackQuote side parses it (informational only).
     *
     * @return string
     */
    public function userAgent()
    {
        return 'TackQuotes-PrestaShop' . ($this->moduleVersion !== '' ? '/' . $this->moduleVersion : '');
    }

    /**
     * Seconds a call may take: 20 for a request someone waits on, 3 for a lifecycle
     * notice (lane n10), so a slow TackQuote never holds up the back office.
     *
     * @var int
     */
    protected $timeout = 20;

    /**
     * The last non-2xx answer: `status` (0 = no answer) and TackQuote's machine `code`
     * (`api_key_invalid` on a revoked key). Null after a 2xx.
     *
     * @var array|null
     */
    public $lastFailure;

    /** The events `POST /integrations/prestashop/plugin-lifecycle` accepts. */
    const LIFECYCLE_EVENTS = 'installed,activated,deactivated,uninstalled';

    /** Outcomes of checkConnection(). */
    const CONNECTION_OK = 'ok';
    const CONNECTION_KEY_REJECTED = 'key_rejected';
    const CONNECTION_KEY_UNCHECKED = 'key_unchecked';
    const CONNECTION_FAILED = 'failed';
    const CONNECTION_WRONG_ADDRESS = 'wrong_address';

    /**
     * Perform an authenticated request against the Tack API.
     *
     * @param string $method HTTP method
     * @param string $path path beginning with '/'
     * @param array|null $body optional JSON-encodable body
     *
     * @return array|string decoded response array on 2xx, or an error message string
     */
    public function request($method, $path, $body = null)
    {
        if ($this->apiKey === '') {
            return 'No TackQuote API key configured.';
        }

        $result = $this->exchange($method, $path, $body);

        return $result['error'] !== null ? $result['error'] : $result['data'];
    }

    /**
     * The raw cURL call and nothing else: the one seam the tests replace, so every
     * byte after it (JSON decoding, status handling) is the shipped code.
     *
     * `error` is set when no HTTP answer arrived at all (DNS, refused, TLS, timeout).
     *
     * @param string $method
     * @param string $path
     * @param array|null $body
     *
     * @param string|null $base Where to send it instead of the configured API URL (only
     *                          the origin's own /health probe uses this); null = API URL
     *
     * @return array{error: string|null, status: int, body: string}
     */
    protected function transport($method, $path, $body = null, $base = null)
    {
        $url = ($base === null ? $this->baseUrl : $base) . $path;

        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'X-Api-Key: ' . $this->apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
            'User-Agent: ' . $this->userAgent(),
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }

        $response = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // curl_close() has been a no-op since PHP 8.0 and is deprecated as of PHP 8.5
        // (php.net/curl_close). PrestaShop 9.1 makes 8.5 its recommended PHP, and a
        // deprecation notice printed by a shop in debug mode would land in front of the
        // JSON this module's front controller answers with. Still called on PHP 7, where
        // it releases the handle; PrestaShop 1.7 runs there.
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }

        if ($errno) {
            return ['error' => sprintf('Connection error: %s', $error), 'status' => 0, 'body' => ''];
        }

        return ['error' => null, 'status' => $httpCode, 'body' => (string) $response];
    }

    /**
     * One HTTP exchange, keeping the status code that request() folds into a string.
     *
     * `status` is 0 when no HTTP answer arrived at all (DNS, refused, TLS, timeout).
     * `error` is null exactly when the status is 2xx.
     *
     * @param string $method
     * @param string $path
     * @param array|null $body
     *
     * @param string|null $base see transport()
     *
     * @return array{status: int, data: array, error: string|null}
     */
    protected function exchange($method, $path, $body = null, $base = null)
    {
        $raw = $this->transport($method, $path, $body, $base);
        if ($raw['error'] !== null) {
            $this->lastFailure = ['status' => 0, 'code' => ''];

            return ['status' => 0, 'data' => [], 'error' => $raw['error']];
        }

        $httpCode = $raw['status'];
        $data = json_decode($raw['body'], true);

        if ($httpCode < 200 || $httpCode >= 300) {
            $message = is_array($data) && isset($data['message'])
                ? (is_array($data['message']) ? implode(', ', $data['message']) : (string) $data['message'])
                : sprintf('TackQuote API returned HTTP %d.', $httpCode);

            $this->lastFailure = [
                'status' => $httpCode,
                'code' => is_array($data) && isset($data['code']) && is_string($data['code']) ? $data['code'] : '',
                'fields' => self::refusedFields($data),
            ];

            return ['status' => $httpCode, 'data' => is_array($data) ? $data : [], 'error' => $message];
        }

        $this->lastFailure = null;

        return ['status' => $httpCode, 'data' => is_array($data) ? $data : [], 'error' => null];
    }

    /**
     * The fields an answer refuses, by their path in the request ("buyerEmail",
     * "lineItems.0.name"). Such an answer has a list for a `message`, written for developers.
     * An older TackQuote sends only that list, where each text starts with the path.
     *
     * @param mixed $data the decoded answer
     *
     * @return string[] empty when the message is a sentence written for people
     */
    private static function refusedFields($data)
    {
        $fields = [];
        foreach (is_array($data) && isset($data['fields']) && is_array($data['fields']) ? $data['fields'] : [] as $field) {
            $fields[] = is_array($field) && isset($field['field']) && is_string($field['field']) ? $field['field'] : '';
        }
        foreach (!$fields && is_array($data) && isset($data['message']) && is_array($data['message']) ? $data['message'] : [] as $text) {
            $fields[] = is_string($text) ? (string) strtok($text, ' ') : '';
        }

        return $fields;
    }

    /**
     * Connectivity + API-key check for the "Test connection" button.
     *
     * Calls `GET /integrations/prestashop/ping` (PrestaShopPluginController), which
     * TackQuote authenticates with the shop's API key. A 2xx carrying `"ok": true` is CONNECTION_OK: a
     * lapsed TackQuote account still answers 200 (with a reduced `capabilities` list),
     * and its key is valid.
     *
     * A 2xx counts only when the body is the ping's own `{"ok": true}`.
     * 401 means TackQuote rejected the key: CONNECTION_KEY_REJECTED, no fallback. A 403
     * comes with a valid key (a plan limit, an unresolved account): CONNECTION_FAILED
     * with TackQuote's message, no fallback.
     * This used to fall back to `GET /health` on ANY ping failure, and /health answers
     * 200 without a key, so a wrong or revoked key reported "Connected".
     *
     * `/health` is tried only when the ping failure says nothing about the key: no HTTP
     * answer (network error, timeout), a 404 or a 5xx. A /health answer counts only when
     * it is TackQuote's own body (isTackQuoteHealth()); any other 2xx is CONNECTION_FAILED.
     * - No answer or 5xx, then TackQuote's /health: CONNECTION_KEY_UNCHECKED, never OK.
     * - 404: every current TackQuote API has the ping route, so a 404 means the request
     *   did not reach it. When TackQuote's /health answers at the origin (or at the API
     *   URL when that does not end in /v1) the API URL setting is wrong, usually missing
     *   `/v1`: CONNECTION_WRONG_ADDRESS. Only when the API URL already ends in /v1 and
     *   TackQuote's /health answers there is it a TackQuote API without the ping route:
     *   CONNECTION_KEY_UNCHECKED.
     * Every other status (400, 403, 429, ...) is CONNECTION_FAILED with TackQuote's message.
     *
     * @return array{result: string, message: string} `message` is the ping's own error
     *                                                text ('' on success)
     */
    public function checkConnection()
    {
        if ($this->apiKey === '') {
            return ['result' => self::CONNECTION_FAILED, 'message' => 'No TackQuote API key configured.'];
        }

        $ping = $this->exchange('GET', '/integrations/prestashop/ping');
        $status = $ping['status'];

        if ($ping['error'] === null) {
            // The ping answers {"ok": true, "tenantId": ..., "capabilities": [...]}
            // (prestashop-plugin.controller.ts). A 2xx without it is not TackQuote's
            // ping: a wrong API URL serving a web page must not read as connected.
            if (isset($ping['data']['ok']) && $ping['data']['ok'] === true) {
                return ['result' => self::CONNECTION_OK, 'message' => ''];
            }

            return [
                'result' => self::CONNECTION_FAILED,
                'message' => 'The TackQuote API URL answered, but not as the TackQuote API. Check the URL (default https://api.tackquote.com/v1).',
            ];
        }

        // A wrong, revoked or expired key is ALWAYS 401 `code: api_key_invalid`
        // (ApiKeyGuard). A 403 comes with a VALID key: a plan limit (PLAN_LIMIT_EXCEEDED,
        // API calls per month) or an account TackQuote cannot resolve. It falls through
        // to CONNECTION_FAILED with TackQuote's own message, and never to /health.
        if ($status === 401) {
            return ['result' => self::CONNECTION_KEY_REJECTED, 'message' => (string) $ping['error']];
        }

        if ($status === 404) {
            $atApiUrl = $this->isTackQuoteHealth($this->exchange('GET', '/health'));
            if ($atApiUrl && preg_match('~/v1$~i', $this->baseUrl)) {
                return ['result' => self::CONNECTION_KEY_UNCHECKED, 'message' => (string) $ping['error']];
            }
            if ($atApiUrl) {
                return ['result' => self::CONNECTION_WRONG_ADDRESS, 'message' => (string) $ping['error']];
            }
            $origin = $this->originOf($this->baseUrl);
            if ($origin !== '' && $origin !== $this->baseUrl
                && $this->isTackQuoteHealth($this->exchange('GET', '/health', null, $origin))) {
                return ['result' => self::CONNECTION_WRONG_ADDRESS, 'message' => (string) $ping['error']];
            }
        } elseif ($status === 0 || $status >= 500) {
            if ($this->isTackQuoteHealth($this->exchange('GET', '/health'))) {
                return ['result' => self::CONNECTION_KEY_UNCHECKED, 'message' => (string) $ping['error']];
            }
        }

        return ['result' => self::CONNECTION_FAILED, 'message' => (string) $ping['error']];
    }

    /**
     * True only for TackQuote's own `GET /health` answer: a 2xx whose body is
     * `{"status": "ok", "database": "connected", "uptime": <seconds>, ...}` (the health
     * handler in tack apps/api/src/main.ts, served at both /health and /v1/health). Any
     * other 2xx (a shop's web page, another service's health check) proves nothing about
     * TackQuote.
     *
     * @param array{status: int, data: array, error: string|null} $exchange
     *
     * @return bool
     */
    protected function isTackQuoteHealth($exchange)
    {
        $d = $exchange['data'];

        return $exchange['error'] === null
            && isset($d['status'], $d['database'], $d['uptime'])
            && $d['status'] === 'ok'
            && $d['database'] === 'connected'
            && (is_int($d['uptime']) || is_float($d['uptime']));
    }

    /**
     * `scheme://host[:port]` of a URL, or '' when it has no scheme or host.
     *
     * @param string $url
     *
     * @return string
     */
    protected function originOf($url)
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Kept for callers written against 1.4.0 and earlier.
     *
     * @return true|string true only when TackQuote accepted the API key; otherwise a
     *                     message. A reachable API with an unchecked key is NOT true.
     */
    public function testConnection()
    {
        $check = $this->checkConnection();

        switch ($check['result']) {
            case self::CONNECTION_OK:
                return true;
            case self::CONNECTION_KEY_REJECTED:
                return 'TackQuote rejected this API key. Check it in TackQuote under Settings > Developer > API keys.';
            case self::CONNECTION_KEY_UNCHECKED:
                return 'TackQuote is reachable, but the API key could not be checked.';
            case self::CONNECTION_WRONG_ADDRESS:
                return 'TackQuote answered, but not at the API address: check the TackQuote API URL setting (it should end in /v1).';
            default:
                return $check['message'];
        }
    }

    /**
     * The seller's TackQuote General forms (1.5.0): `{forms: [{id, name, slug, embedUrl}]}`.
     *
     * `GET /integrations/prestashop/general-forms`, checked against TackQuote's live route.
     * Asked only from the Configure page, through
     * TackGeneralForms::refresh(); never on a shopper's request.
     *
     * @return array{status: int, data: array, error: string|null}
     */
    public function getGeneralForms()
    {
        if ($this->apiKey === '') {
            return ['status' => 0, 'data' => [], 'error' => 'No TackQuote API key configured.'];
        }

        return $this->exchange('GET', '/integrations/prestashop/general-forms');
    }

    /**
     * Create a quote request from a product/cart.
     *
     * Calls POST /integrations/prestashop/quote-requests, which mirrors the
     * WooCommerce plugin's POST /integrations/woocommerce/quote-requests (see
     * class-tack-api-client.php::create_quote_request()). That route EXISTS and
     * answers 201; the note that used to sit here saying it "does not exist on
     * the Tack API yet" was stale.
     *
     * The identity fields are OPTIONAL and must be OMITTED rather than sent
     * empty: Tack treats a blank as "the shopper supplied nothing" and leaves
     * the buyer's name columns NULL, which is the honest record. It no longer
     * invents a first name from the email local part when they are absent.
     *
     * @param array $payload {buyerEmail, note, source, currency?, firstName?, lastName?,
     *                        phone?, companyName?,
     *                        lineItems:[{sku,name,quantity,unitPrice,externalProductId}]}
     *
     * @return array|string decoded response (expected to include
     *                      id/quoteNumber/portalUrl/company/awaitingApproval), or an
     *                      error message
     */
    public function createQuoteRequest($payload)
    {
        return $this->request('POST', '/integrations/prestashop/quote-requests', $payload);
    }

    /**
     * The seller's registration policy (lane n10): `GET /integrations/prestashop/registration-config`.
     * Null when there is none to use (an older TackQuote answers 404, or no answer); the
     * form then shows its built-in fields.
     *
     * @return array|null
     */
    public function getRegistrationConfig()
    {
        if ($this->apiKey === '') {
            return null;
        }
        $result = $this->withTimeoutCall(5, 'GET', '/integrations/prestashop/registration-config', null);

        return $result['error'] === null && isset($result['data']['mode']) ? $result['data'] : null;
    }

    /**
     * Tell TackQuote the module was enabled, disabled or uninstalled (lane n10):
     * `POST /integrations/prestashop/plugin-lifecycle` with `{event, pluginVersion}`, 3 s,
     * never throws. Skipped when the ping's capability list is known and lacks `lifecycle`.
     *
     * @param string $event
     * @param array|null $capabilities the ping's `capabilities`, or null when unknown
     *
     * @return bool
     */
    public function notifyLifecycle($event, $capabilities = null)
    {
        if ($this->apiKey === '' || !in_array($event, explode(',', self::LIFECYCLE_EVENTS), true)) {
            return false;
        }
        if (is_array($capabilities) && !in_array('lifecycle', $capabilities, true)) {
            return false;
        }
        $body = ['event' => (string) $event];
        if ($this->moduleVersion !== '') {
            $body['pluginVersion'] = $this->moduleVersion;
        }
        $result = $this->withTimeoutCall(3, 'POST', '/integrations/prestashop/plugin-lifecycle', $body);

        return $result['error'] === null;
    }

    /**
     * The ping's capability list, or null when it could not be read (3 s).
     *
     * @return array|null
     */
    public function capabilities()
    {
        if ($this->apiKey === '') {
            return null;
        }
        $ping = $this->withTimeoutCall(3, 'GET', '/integrations/prestashop/ping', null);
        if ($ping['error'] !== null || !isset($ping['data']['capabilities']) || !is_array($ping['data']['capabilities'])) {
            return null;
        }

        return array_values(array_filter($ping['data']['capabilities'], 'is_string'));
    }

    /**
     * request() with its own timeout, for a call a shopper waits on.
     *
     * @param int $seconds
     * @param string $method
     * @param string $path
     * @param array|null $body
     *
     * @return array|string decoded answer on 2xx, or an error message
     */
    public function requestWithin($seconds, $method, $path, $body = null)
    {
        if ($this->apiKey === '') {
            return 'No TackQuote API key configured.';
        }
        $result = $this->withTimeoutCall($seconds, $method, $path, $body);

        return $result['error'] !== null ? $result['error'] : $result['data'];
    }

    /**
     * One exchange with another timeout, restoring the usual one afterwards.
     *
     * @return array{status: int, data: array, error: string|null}
     */
    protected function withTimeoutCall($seconds, $method, $path, $body)
    {
        $previous = $this->timeout;
        $this->timeout = max(1, (int) $seconds);
        try {
            return $this->exchange($method, $path, $body);
        } finally {
            $this->timeout = $previous;
        }
    }
}
