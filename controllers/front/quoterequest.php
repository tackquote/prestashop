<?php

/**
 * Front controller: handles the "Request a Quote" AJAX submission from the
 * product page and forwards it to the Tack API as a quote request.
 *
 * URL: index.php?fc=module&module=tackquotes&controller=quoterequest
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class TackQuotesQuoteRequestModuleFrontController extends ModuleFrontController
{
    public $ajax = true;

    /**
     * Handle the POST body and call the Tack API.
     */
    public function postProcess()
    {
        $this->ajaxRender(); // ensures ajax response mode even if ajax param is missing
        header('Content-Type: application/json');

        if (Tools::getValue('ajax') === false && !Tools::isSubmit('email')) {
            $this->jsonError($this->module->getTranslator()->trans('Invalid request.', [], 'Modules.Tackquotes.Shop'), 400);

            return;
        }

        $email = Tools::getValue('email');
        $note = Tools::getValue('note');
        $firstName = trim((string) Tools::getValue('firstName'));
        $lastName = trim((string) Tools::getValue('lastName'));
        $productId = (int) Tools::getValue('product_id');
        $quantity = max(1, (int) Tools::getValue('quantity', 1));

        if (!Validate::isEmail($email)) {
            $this->jsonError($this->module->getTranslator()->trans('A valid email address is required.', [], 'Modules.Tackquotes.Shop'), 400);

            return;
        }

        // Validate::isName is PrestaShop's own name validator — /^[^0-9!<>,;?=+()@#"°{}_$%:¤|]*$/u
        // per the validator table in PrestaShop's webservice reference. Deliberately NOT
        // isCustomerName, which PrestaShop uses for customers.firstname/lastname but which
        // only exists from 1.7.6; this module declares ps_versions_compliancy min 1.7.0.0,
        // so calling it would fatal on the oldest shop it claims to support.
        //
        // A blank value is not invalid — it is a shopper who declined to give a name, and
        // the empty string matches isName anyway. It is dropped from the payload below
        // rather than sent as '', because TackQuote treats a blank as "not supplied" and
        // leaves the column NULL. Never substituted with anything derived from the email.
        if ($firstName !== '' && !Validate::isName($firstName)) {
            $this->jsonError($this->module->getTranslator()->trans('Please check the first name.', [], 'Modules.Tackquotes.Shop'), 400);

            return;
        }

        if ($lastName !== '' && !Validate::isName($lastName)) {
            $this->jsonError($this->module->getTranslator()->trans('Please check the last name.', [], 'Modules.Tackquotes.Shop'), 400);

            return;
        }

        // The size and color grid sends several combinations of one product at once.
        $gridLines = Tools::getValue('lines');
        $lineItems = $gridLines === false
            ? $this->buildLineItems($productId, $quantity)
            : $this->module->optionGridQuoteLines($productId, $gridLines);
        if ($lineItems === null) {
            $this->jsonError($this->module->getTranslator()->trans('Choose the options of this product first.', [], 'Modules.Tackquotes.Shop'), 400);

            return;
        }
        if (empty($lineItems)) {
            $this->jsonError($this->module->getTranslator()->trans('No product to quote.', [], 'Modules.Tackquotes.Shop'), 400);

            return;
        }

        $apiUrl = Configuration::get('TACKQUOTES_API_URL');
        $apiKey = Configuration::get('TACKQUOTES_API_KEY');

        if (!$apiKey) {
            $this->jsonError($this->module->getTranslator()->trans('TackQuote is not configured on this store yet.', [], 'Modules.Tackquotes.Shop'), 503);

            return;
        }

        $payload = [
            'buyerEmail' => $email,
            'note' => $note,
            'source' => 'prestashop',
            'lineItems' => $lineItems,
        ];

        // The whole reason these fields exist. Before them the endpoint knew nothing but
        // the email address and wrote its local part into buyers.first_name, so a request
        // from ps-probe@example.com produced a buyer named "ps-probe" that a seller could
        // not distinguish from a real name. Verified against the live API, not assumed:
        // quote TK-2026-001085 was created that way.
        //
        // Omitted when blank, never sent as ''. TackQuote's identity merge treats a value
        // as an observation about the buyer, so '' would be an assertion that their name
        // is the empty string and could overwrite one supplied on an earlier visit.
        // Passed through exactly as typed. Not truncated to fit `buyers.first_name`
        // (varchar(255)): silently storing half a surname is the same "quietly wrong data"
        // problem this change exists to remove, and the endpoint refuses an over-long
        // value and names the field, which shopperError() tells the shopper.
        if ($firstName !== '') {
            $payload['firstName'] = $firstName;
        }

        if ($lastName !== '') {
            $payload['lastName'] = $lastName;
        }

        // The prices in $lineItems are in the shop's active currency, so the quote has to
        // be denominated in it. Without this Tack fell back to a hardcoded 'USD' and a EUR
        // shop produced USD quotes silently.
        //
        // Per PrestaShop's Context docs, a Currency object is ALWAYS available on the
        // context from inside a controller ("set with the customer currency or the shop's
        // default currency"), and `$this->context` is the documented shortcut here. Sent
        // only when it looks like ISO 4217 alpha-3, so a misconfigured shop falls back to
        // the tenant's configured currency rather than pushing junk.
        if (isset($this->context->currency)) {
            $currency = Tools::strtoupper(trim((string) $this->context->currency->iso_code));

            if (preg_match('/^[A-Z]{3}$/', $currency)) {
                $payload['currency'] = $currency;
            }
        }

        // Lane n10 G3: the seller's own questions (this form makes individual requests
        // only). collect() reads only the keys the seller's policy names.
        $answers = TackQuotesRegistrationForm::collect(
            $this->module->individualRegistrationPolicy(),
            [],
            Tools::getValue('tq_custom', []),
            false
        );
        if (isset($answers['customFields'])) {
            $payload['customFields'] = $answers['customFields'];
        }

        $client = $this->newClient($apiUrl, $apiKey);
        $result = $client->createQuoteRequest($payload);

        if (is_string($result)) {
            // The shopper reads the store's own words (shopperError()); what TackQuote wrote is for
            // the store's log. A revoked key hides the button until a successful Test connection.
            if (TackQuotesRegistrationForm::isKeyRevoked($client->lastFailure)) {
                $this->module->markKeyRevoked($apiKey);
            }
            $status = is_array($client->lastFailure) ? (int) $client->lastFailure['status'] : 0;
            // addLog() refuses a message with the characters of markup.
            PrestaShopLogger::addLog('TackQuote: a quote request was not taken (HTTP ' . $status . '): ' . Tools::substr(preg_replace('/[<>={}\s]+/', ' ', $result), 0, 500), 2);
            $this->jsonError(
                TackQuotesRegistrationForm::shopperError($client->lastFailure, $result, $this->refusalWords()),
                ($status === 400 || $status === 422) ? 422 : 502
            );

            return;
        }

        $this->jsonSuccess([
            'quoteId' => isset($result['id']) ? $result['id'] : null,
            'portalUrl' => isset($result['portalUrl']) ? $result['portalUrl'] : (isset($result['quoteUrl']) ? $result['quoteUrl'] : ''),
        ]);
    }

    /** @return TackApiClient the one place it is made, so that a test can answer for TackQuote */
    protected function newClient($apiUrl, $apiKey)
    {
        return new TackApiClient($apiUrl, $apiKey, $this->module->version);
    }

    /** @return array the store's words for what TackQuote refuses, see shopperError() */
    protected function refusalWords()
    {
        $t = $this->module->getTranslator();
        $details = $t->trans('Details the store asks for', [], 'Modules.Tackquotes.Shop');

        return [
            'unavailable' => $t->trans('We could not send your quote request right now. Please try again later or contact the store.', [], 'Modules.Tackquotes.Shop'),
            'email' => $t->trans('A valid email address is required.', [], 'Modules.Tackquotes.Shop'),
            'check' => $t->trans('Please check these details. They may be missing, too long or not valid: %s.', [], 'Modules.Tackquotes.Shop'),
            // This form has no field for a company name.
            'company_only' => $t->trans('This store sells to businesses only. Please contact the store to get a quote.', [], 'Modules.Tackquotes.Shop'),
            'work_email' => $t->trans('Please use your company email address. Personal and temporary email addresses are not accepted here.', [], 'Modules.Tackquotes.Shop'),
            'labels' => [
                'firstName' => $t->trans('First name', [], 'Modules.Tackquotes.Shop'),
                'lastName' => $t->trans('Last name', [], 'Modules.Tackquotes.Shop'),
                'note' => $t->trans('Note', [], 'Modules.Tackquotes.Shop'),
                'company' => $details,
                'customFields' => $details,
            ],
        ];
    }

    /**
     * Build a single-product line item from the current product + quantity, or for a product
     * with combinations from the one the shopper chose.
     *
     * @param int $productId
     * @param int $quantity
     *
     * @return array|null null when the product has combinations and none of them is chosen
     */
    protected function buildLineItems($productId, $quantity)
    {
        if (!$productId || !Validate::isUnsignedId($productId)) {
            return [];
        }

        $product = new Product($productId, true, $this->context->language->id);
        if (!Validate::isLoadedObject($product)) {
            return [];
        }

        // The product's own SKU and price are not the chosen combination's.
        $chosen = $this->module->optionGrid()->chosenLine($product, Tools::getValue('group'), $quantity);
        if ($chosen !== null) {
            return $chosen === false ? null : [$chosen];
        }

        // getPriceStatic() answers in the shopper's currency, the one the quote names.
        $line = [
            'sku' => $product->reference,
            'name' => $product->name,
            'quantity' => $quantity,
            'unitPrice' => (float) Product::getPriceStatic($productId, false),
        ];
        // TackQuote saves the price of a line that carries the product id as the price of the
        // synced product, which is in the shop's default currency.
        if ((int) $this->context->currency->id === (int) Configuration::get('PS_CURRENCY_DEFAULT')) {
            $line['externalProductId'] = (string) $productId;
        }

        return [$line];
    }

    /**
     * @param string $message
     * @param int $httpCode
     */
    protected function jsonError($message, $httpCode = 400)
    {
        http_response_code($httpCode);
        echo json_encode(['success' => false, 'message' => $message]);
        exit;
    }

    /**
     * @param array $data
     */
    protected function jsonSuccess($data)
    {
        echo json_encode(array_merge(['success' => true], $data));
        exit;
    }
}
