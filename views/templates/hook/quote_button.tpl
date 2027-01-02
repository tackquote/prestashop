{*
 * "Request a Quote" button.
 *
 * Rendered by exactly ONE of three hooks per page, chosen in tackquotes.php:
 *   - displayProductActions          — normal storefront, next to "Add to cart"
 *   - displayProductAdditionalInfo   — quote-only mode, where the classic theme has
 *                                      stopped emitting displayProductActions at all
 *                                      (product-add-to-cart.tpl:26 wraps that hook in
 *                                      `{if !$configuration.is_catalog}`)
 *   - displayFooter                  — last-resort net for themes that emit neither
 *
 * The module renders the widget once on a page ($quoteWidgetRendered), and a quick view opened
 * on that page brings its own. So every id starts with $tackquotes_uid, different each time, and
 * the script finds the parts by `data-tackquotes`.
 *
 * The form is a <dialog>: the browser draws it above everything in the window, whatever box it
 * stands in, keeps the focus in it and closes it on Escape.
 *
 * Submission is handled client-side by views/js/tackquotes.js, which POSTs
 * to {$tackquotes_ajax_url} (controllers/front/quoterequest.php).
 *}
<div class="tackquotes-widget{if $tackquotes_quote_only} tackquotes-widget--quote-only{/if}{if $tackquotes_fallback_placement} tackquotes-widget--fallback{/if}">
    {if $tackquotes_quote_only}
        <p class="tackquotes-quote-only-note">
            {l s='This store sells by quotation. Send a request and we will price it for you.' d='Modules.Tackquotes.Shop'}
        </p>
    {/if}
    <button type="button"
            class="btn btn-secondary tackquotes-open-btn"
            data-tackquotes="open-btn"
            data-product-id="{$tackquotes_product_id|intval}"
            data-ajax-url="{$tackquotes_ajax_url|escape:'html':'UTF-8'}"
            {* Messages are handed to the JS already translated. The script must not hold
               English of its own, or these two strings are the only part of the module a
               merchant cannot translate — every other wording goes through {l} or trans(). *}
            data-msg-success="{$tackquotes_msg_success|escape:'html':'UTF-8'}"
            data-msg-network-error="{$tackquotes_msg_network_error|escape:'html':'UTF-8'}">
        {$tackquotes_button_label|escape:'html':'UTF-8'}
    </button>

    <dialog class="tackquotes-modal" data-tackquotes="modal" aria-labelledby="{$tackquotes_uid|escape:'html':'UTF-8'}-title" style="display:none;">
        <div class="tackquotes-modal-content">
            <button type="button" class="tackquotes-close" data-tackquotes="close" aria-label="Close">&times;</button>
            <h4 id="{$tackquotes_uid|escape:'html':'UTF-8'}-title">{$tackquotes_button_label|escape:'html':'UTF-8'}</h4>
            <div class="tackquotes-field">
                <label for="{$tackquotes_uid|escape:'html':'UTF-8'}-email">{l s='Email' d='Modules.Tackquotes.Shop'}</label>
                <input type="email" id="{$tackquotes_uid|escape:'html':'UTF-8'}-email" data-tackquotes="email" required>
            </div>
            {*
              First and last name.

              Optional on purpose. The endpoint stores what is typed here and leaves the
              buyer's name columns EMPTY when nothing is — it used to invent a first name
              from the email local part instead, so a shopper at ps-probe@example.com
              became a buyer literally named "ps-probe" and the seller had no way to tell
              that from a name somebody supplied. Marking these required would also break
              every already-installed copy of this module, which posts email/note/quantity
              and nothing else.

              Prefilled for a signed-in customer, exactly as the OpenCart drawer does from
              the same source (the shop's own customer record). Guests get empty fields;
              nothing is guessed.
            *}
            <div class="tackquotes-field">
                <label for="{$tackquotes_uid|escape:'html':'UTF-8'}-firstname">{l s='First name (optional)' d='Modules.Tackquotes.Shop'}</label>
                <input type="text" id="{$tackquotes_uid|escape:'html':'UTF-8'}-firstname" data-tackquotes="firstname" autocomplete="given-name"
                       value="{$tackquotes_customer_firstname|escape:'html':'UTF-8'}">
            </div>
            <div class="tackquotes-field">
                <label for="{$tackquotes_uid|escape:'html':'UTF-8'}-lastname">{l s='Last name (optional)' d='Modules.Tackquotes.Shop'}</label>
                <input type="text" id="{$tackquotes_uid|escape:'html':'UTF-8'}-lastname" data-tackquotes="lastname" autocomplete="family-name"
                       value="{$tackquotes_customer_lastname|escape:'html':'UTF-8'}">
            </div>
            {* The combinations added from the size and color grid, filled in by tackquotes.js. *}
            <ul class="tackquotes-lines" data-tackquotes="lines" style="display:none;"></ul>
            <div class="tackquotes-field">
                <label for="{$tackquotes_uid|escape:'html':'UTF-8'}-quantity">{l s='Quantity' d='Modules.Tackquotes.Shop'}</label>
                <input type="number" id="{$tackquotes_uid|escape:'html':'UTF-8'}-quantity" data-tackquotes="quantity" value="1" min="1">
            </div>
            {if $tackquotes_registration_html}
            <div class="tackquotes-registration" data-tackquotes="registration">
                {* Built and escaped by TackQuotesRegistrationForm::html(). *}
                {$tackquotes_registration_html nofilter}
            </div>
            {/if}
            <div class="tackquotes-field">
                <label for="{$tackquotes_uid|escape:'html':'UTF-8'}-note">{l s='Note (optional)' d='Modules.Tackquotes.Shop'}</label>
                <textarea id="{$tackquotes_uid|escape:'html':'UTF-8'}-note" data-tackquotes="note" rows="3"></textarea>
            </div>
            <div class="tackquotes-error" data-tackquotes="error" style="display:none;"></div>
            <div class="tackquotes-success" data-tackquotes="success" style="display:none;"></div>
            <button type="button" class="btn btn-primary" data-tackquotes="submit">
                {l s='Send request' d='Modules.Tackquotes.Shop'}
            </button>
        </div>
    </dialog>
</div>
