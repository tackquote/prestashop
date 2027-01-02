# TackQuote for PrestaShop

> Part of the TackQuote integrations family. All platforms are listed on the TackQuote GitHub organization page: [github.com/tackquote](https://github.com/tackquote) (TackQuote integrations index).

A PrestaShop 1.7 / 8.x / 9.x module that adds a "Request a Quote" button to product
pages and connects the store to a TackQuote B2B quoting account (API base URL
+ API key). It mirrors the pattern used by the TackQuote WooCommerce plugin.

## Compatibility

One zip serves every supported version. Where PrestaShop 9 changed the ground under the
module, the code takes a version-guarded path and 1.7/8 keep the one they always had.

| PrestaShop | Status |
| --- | --- |
| 1.7.5 – 1.7.8 | Supported (unchanged) |
| 1.7.0 – 1.7.4 | Refused at install since 1.5.1 (`ps_versions_compliancy` min `1.7.5.0`): they support PHP 7.1 at most |
| 8.0 – 8.2 | Supported (unchanged) |
| 9.0 – 9.2 | Supported (follows the 9.2.0 source, re-checked against 9.2.2; see *Sources and limits*) |
| 10.x | Refused at install (`ps_versions_compliancy` max `9.99.99`) until audited |

PHP: the module itself needs PHP 7.2.5 or later and runs on whatever PHP your PrestaShop
version supports. PrestaShop 1.7.0 – 1.7.4 support PHP 7.1 at most (1.7.5 is the first to
support 7.2; PrestaShop's *System requirements* page for 1.7), so the module refuses to
install on them. PrestaShop 9.0 requires PHP 8.1 and supports up to 8.4; 9.1 adds 8.5,
its recommended version (PrestaShop's *System requirements for PrestaShop 9*; the 9.2
row is not in that chart yet, and 9.2.0's `composer.json` declares `php >= 8.1`).

Themes: the product-page hooks this module uses (`displayProductActions`,
`displayProductAdditionalInfo`, `displayFooter`) sit in the same places in the Classic
theme (`classic-theme` 3.1.2) and in Hummingbird 2.1.3 (2.1.2 too), the default theme for fresh
PrestaShop 9.1+ installs: in both, `displayProductActions` is inside the
`{if !$configuration.is_catalog}` guard and `displayProductAdditionalInfo` is outside it.
The storefront script is plain JavaScript (no jQuery, which Hummingbird deprecates).

What changed for PrestaShop 9, and what did not, is listed under *1.4.0* in the
changelog below.

This module is **separate** from `apps/api/src/modules/integrations/prestashop/prestashop.service.ts`.
That service is Tack acting as a client of *your* store's PrestaShop
Webservice API (pulling products/orders, pushing orders) using a PrestaShop
API key stored in Tack. You make that key under *Advanced Parameters > Webservice*; besides the
permissions your TackQuote setup guide lists, tick **View** for `order_states`, so that TackQuote
can tell which orders are paid, and **Add** for `specific_prices`, so that an order can be placed at
the prices of an accepted quote. This module is the reverse direction: your
PrestaShop store acting as a client of the **Tack API**, using a Tack API
key, the same way the WooCommerce plugin does.

## Installation

Distribution authority: the public GitHub release asset is
[`tack-prestashop.zip`](https://github.com/tackquote/prestashop/releases/latest/download/tack-prestashop.zip),
built by `scripts/package.sh`. The link resolves to the newest release rather than a
pinned tag, so it never goes stale when the next version ships.
This repository is source only. No PrestaShop Addons listing is claimed.

1. Download `tack-prestashop.zip` and follow the included README, or build it from
   this checkout. The module is the repository root, and the zip's top-level folder
   must be `tackquotes/` whatever your checkout is called, so use the packager rather
   than zipping the checkout by hand:
   ```
   bash scripts/package.sh        # writes dist/tack-prestashop.zip
   ```
2. In your PrestaShop back office, go to **Modules > Module Manager > Upload a module**
   and upload `tack-prestashop.zip`.
3. Once installed, click **Configure** on the TackQuote module.
4. Enter your **TackQuote API URL** (defaults to `https://api.tackquote.com/v1`)
   and paste your **TackQuote API key** (create one in TackQuote under
   Settings > Developer > API Keys — the same kind of key the WooCommerce
   plugin uses).

   > **The key must carry the `quotes:write` scope.** *Test connection* uses the unscoped `ping` route, so a key without it passes the test and then fails every real quote submission with a 403.
5. Click **Save**, then **Test TackQuote connection** to confirm connectivity.
6. Toggle "Show 'Request a Quote' button on product pages" and set the button
   label as desired.
7. For the size and color grid, also give the key the `storefront:read` scope and switch on
   "Show a size and color grid" (see *Size and color grid*).

### Uninstalling

Uninstall removes the module's settings, hooks and saved TackQuote forms list. A
`[tackquote_form …]` shortcode you placed in a CMS page is not removed: once the module is
gone it shows on that page as plain text, so remove it from the page before uninstalling.

## Size and color grid

On a product with combinations, shoppers type a quantity for each size and color, then press
*Add all to cart* or *Request a quote* once. It is off until you switch it on in the module's
settings, and an update never switches it on.

- **Needs:** the "Request a Quote" button switched on, a TackQuote that offers the grid (the
  module asks its `ping` for `option_grid`, once an hour) and an API key with the
  `storefront:read` scope. When one is missing the product page stays exactly as it is.
- **"Your API key does not have permission for it"** on the module's settings page: the key was
  made without `storefront:read`. Create a new key in TackQuote under Settings > Developer > API
  Keys with both permissions, *Quotes: Write* (`quotes:write`) and *Storefront: Read*
  (`storefront:read`), paste it into the module's settings and save. The message goes away and
  the grid shows. Until then everything else keeps working with the old key.
- **Prices are your store's own.** The cart charges PrestaShop's prices, so the grid shows
  those, with or without tax as the shopper's group sees them. No price is asked of, or taken
  from, TackQuote. A price made for one single cart is not included, because the grid is priced
  before the units are in the cart.
- **Quantity discounts** follow *Shop Parameters > Product Settings > Quantity discounts based
  on*: *products* counts all combinations together, *combinations* counts each on its own. What
  is already in the cart counts too.
- **"Show your prices in the grid to visitors"** is on by default. Switch it off and visitors
  who are not signed in see no price in the grid. A group that may not see prices never does.
- **Calls to TackQuote:** what shoppers type is checked in your store. TackQuote is only asked how a
  product's options lie in the grid and for its quantity rules. The answer is kept 30 minutes, so a
  rule you change in TackQuote shows within 30 minutes. Your store asks at most 60 times in five
  minutes; a product past that shows its usual form until the next visit.
- **Limits:** PrestaShop's stock, back order and minimum quantity rules, plus the smallest
  quantity, step and largest you set in TackQuote. The cart checks them again when adding.
- **No grid** for a product with customization fields, a pack, a product with more than 500
  combinations, and one where two values of a group have the same name. Up to 100 boxes can be
  filled in at a time.
- **Quote requests** carry one line for each combination, with the options in the name, the
  combination's own reference as SKU, and the store's price without tax at that quantity.
- **Where it appears:** the `displayFooterProduct` hook, under the product. A theme that does
  not call that hook shows no grid. A theme with its own copy of `quote_button.tpl` needs the
  `tackquotes-lines` list from this version's copy, otherwise there is no grid either.

`views/js/shared/option-grid.js` is a byte for byte copy of TackQuote's grid file; do not edit
it here. `tests/OptionGridTest.php` checks its hash.

Checked against the PrestaShop source of 1.7.5.0, 8.2.0, 8.2.9 and 9.0.0 (`Product`,
`SpecificPrice`), of 1.7.5.0, 8.2.9 and 9.0.0 (`Cart`, `CartController`), and of the classic
(8.2.9) and Hummingbird (2.1.3) product templates.

## What's real today

- **Module scaffold** (`tackquotes.php`, `config.xml`) — a standard installable
  PrestaShop module: `install()`/`uninstall()` register/remove config values
  and hooks; metadata (name, version, author "TackQuote") is set correctly for
  the Module Manager.
- **Settings page** (`getContent()` / `views/templates/admin/configure.tpl`) —
  a real `HelperForm`-based admin form that persists the API URL, API key,
  button-enabled flag, and button label via `Configuration::updateValue()`,
  plus a "Test connection" action. This is a genuine settings UI; PrestaShop
  had none before this module (there was no seller-facing PrestaShop settings
  page anywhere in the repo, `apps/web` included).
- **Storefront button** (`hookDisplayProductActions` in `tackquotes.php` +
  `views/templates/hook/quote_button.tpl` + `views/js/tackquotes.js`) — a real
  hook implementation. `displayProductActions` is the PrestaShop 1.7/8/9
  hook for action buttons rendered next to "Add to cart" on the product page.
  The button opens a small modal (email, quantity, note) and POSTs to this
  module's own front controller.
- **Front controller** (`controllers/front/quoterequest.php`) — a real
  `ModuleFrontController` that validates the submitted email, loads the
  `Product` by ID, builds a line item (SKU, name, quantity, unit price,
  external product ID), and calls `TackApiClient::createQuoteRequest()`.
- **API client** (`classes/TackApiClient.php`) — a real cURL-based HTTP client
  authenticated the same way the WooCommerce plugin's `Tack_Api_Client` is:
  `Authorization: Bearer <key>` + `X-Api-Key: <key>` headers, matching how
  `ApiKeyGuard` on the Tack API accepts credentials
  (`apps/api/src/common/guards/api-key.guard.ts`).

## The Tack API endpoints this module calls

`PrestaShopPluginController`
(`apps/api/src/modules/integrations/prestashop/prestashop-plugin.controller.ts`) serves all
of them, behind `ApiKeyGuard` — the tenant is resolved from the API key, not a seller JWT.

This section previously said "**Neither route exists yet**" and listed the controller as
work still to do. That was stale: the controller shipped, and "Test connection" and the
storefront button both work against a current Tack API.

- `GET /integrations/prestashop/ping` → `{ ok: true, tenantId }`. Used by "Test
  connection", which falls back to `GET /health` only when the ping got no answer, a 404
  or a 5xx (TackQuote's own `/health` proves the API is reachable, not that the key is
  valid for a tenant; after a 404 it shows the API URL setting is wrong).
- `POST /integrations/prestashop/quote-requests` → upserts the referenced products, then
  registers the buyer and creates a draft quote through the canonical pipeline.

  Request:
  `{ buyerEmail, note, source: "prestashop", currency?, firstName?, lastName?, phone?,
  companyName?, lineItems: [{ sku, name, quantity, unitPrice, externalProductId }] }`

  Response: `{ id, quoteNumber, portalUrl, company, awaitingApproval }`
- `POST /storefront-pricing/option-grid` (1.7.0) → how the combinations lie in the grid and
  the seller's quantity rules for them. No buyer, no price and no typed quantity is sent.
- `GET /integrations/prestashop/general-forms` (since 1.5.0) → `{ forms: [{ id, name, slug,
  embedUrl }] }`. Asked only from the Configure page ("TackQuote forms on your pages"), at most
  once in five minutes or when *Refresh the form list* is pressed.
- `POST /integrations/prestashop/order-sync` → exists, but this module does not push orders
  (no order hook is wired up, unlike the WooCommerce plugin's `Tack_Order_Sync`), so it is
  only relevant if order-push-from-storefront is wanted later.

### Buyer identity

`firstName` and `lastName` are collected by the product-page modal and sent as fields.

They did not exist before, and the endpoint — knowing only an email address — wrote its
local part into `buyers.first_name`. A shopper at `ps-probe@example.com` became a buyer
literally named **"ps-probe"**, which a seller could not tell apart from a name somebody
typed. Nothing failed: the request answered `201`.

- **Both fields are optional and stay empty when blank.** Every already-installed copy of
  this module posts email/note/quantity/product_id and nothing else, and those submissions
  still answer `201` — the buyer is created with no name rather than an invented one. A
  blank input is omitted from the payload, never sent as `""`.
- **Validated with `Validate::isName()`**, not `Validate::isCustomerName()`: the latter is
  what PrestaShop uses for `customers.firstname`/`lastname` but only exists from 1.7.6, and
  this module declares `ps_versions_compliancy` min `1.7.5.0`.
- **Prefilled from the signed-in customer** (`$this->context->customer`, only once
  `isLogged()`), the same source the OpenCart drawer uses. Guests get empty inputs; nothing
  is guessed.
- `companyName` and `phone` are accepted by the endpoint but **not collected by this
  module**. Adding a company input is a separate decision, because a company name resolves
  to a real company record and applies the seller's TackQuote registration policy — a
  tenant set to `company_only`, or requiring a business email or particular company
  details, would then refuse submissions this modal cannot collect the answers for.
  `GET /v1/integrations/woocommerce/registration-config` is the endpoint that exists to
  drive that rendering.

## Quote-only / B2B catalog mode

Configure > **Quote-only (B2B catalog) mode**. Off by default; installing the module
never changes what a storefront is allowed to do.

When it is on, an in-scope shopper gets a storefront where "Add to cart" and checkout
are **refused by the server** and the "Request a Quote" button takes their place.

### Where enforcement happens

`TackQuotes::hookActionFrontControllerInitBefore()` in `tackquotes.php`. It runs from
the first statement of `FrontController::init()`
(`classes/controller/FrontController.php:264-269`, PrestaShop 8.2), i.e. before any
controller does anything, and it does two things:

1. **Refuses the request.** A cart-mutating request (`add` or `update`, in `$_GET` or
   `$_POST`) is rejected outright — 403 + PrestaShop's own ajax error envelope for
   XHR, redirect back to the product otherwise. `CartController::updateCart()` never
   runs. This is what answers a crafted POST; no CSS or JS is involved anywhere in
   this module's enforcement.
2. **Engages PrestaShop's own catalog mode for this request only**, which inherits
   core's whole enforcement surface: `Cart::updateQty()` (`classes/Cart.php:1563-1569`),
   `Cart::checkQuantities()` (`classes/Cart.php:4120`), the cart page and its two ajax
   endpoints (`controllers/front/CartController.php:99`, `:126`, `:166`) and checkout
   (`controllers/front/OrderController.php:246`).

### Why the native `PS_CATALOG_MODE` setting is *complemented*, not *driven*

The persistent setting the merchant edits in **Shop Parameters > Product Settings >
Catalog mode** is **never written** by this module. `Configuration::updateValue()` is
never called for it, and `uninstall()` deliberately does not touch it.

What the module does call is `Configuration::set()`, whose own docblock reads *"Set
TEMPORARY a single configuration value"* (`classes/Configuration.php:369-376`) and
whose body writes only the in-memory caches — there is no `Db` call anywhere in
`classes/Configuration.php:377-406`. Nothing is persisted; the flag lasts exactly one
request.

Driving the real setting was rejected for three reasons:

- **It is global.** `PS_CATALOG_MODE` has no notion of a customer group, so
  "guests only, approved B2B buyers keep the cart" would be impossible. (Core *does*
  have a per-group catalog mode via `Group::show_prices` — `Configuration::isCatalogMode()`
  at `classes/Configuration.php:697-705` — but it works by hiding prices for that
  group, which is a different feature.)
- **The merchant also controls it.** Two writers on one setting means our uninstall
  either clobbers a value the merchant set by hand, or leaves the shop stuck in
  catalog mode after the module is gone. Both are worse than not writing it.
- **It is not reversible per shopper.** Employee preview and post-purchase pages both
  need the mode *off* within the same shop, in the same minute.

If the merchant turns the native setting on themselves, nothing here fights them:
`Configuration::isCatalogMode()` is already true and the module simply behaves as the
theme does.

### The quote button must survive the cart being removed

In the classic theme, `{hook h='displayProductActions'}` sits at
`themes/classic/templates/catalog/_partials/product-add-to-cart.tpl:64`, and line 26
of that same file wraps everything from there down in `{if !$configuration.is_catalog}`.
**Disabling the cart therefore stops the theme calling that hook at all** — the quote
button would have vanished along with "Add to cart". This is the same shape of bug as
the WooCommerce plugin hanging its button off a hook that only fires inside the
add-to-cart form.

So the CTA is published on three hooks and exactly one renders per page:

| hook | used when | why it survives |
| --- | --- | --- |
| `displayProductActions` | normal storefront | current placement, next to "Add to cart" |
| `displayProductAdditionalInfo` | quote-only mode | `product-additional-info.tpl:26` is included by `product.tpl:126-128` **outside** the `{if !$configuration.is_catalog}` guard |
| `displayFooter` | neither of the above rendered | last-resort net; deliberately conspicuous, because it means the theme needs a template tweak |

All three are template-emitted hooks, so a sufficiently unusual theme could still
call none of them — which is what the footer net is for.

On top of that, quote-only **refuses to engage at all** unless the CTA can actually
render: it requires a saved API key *and* the storefront button switched on, because
`renderQuoteWidget()` returns `''` without either. A store is never left unable to
both buy and ask. `TackQuoteOnlyMode::applies()` enforces this (`ctaReady`), the
settings form refuses the combination at save time, and the Modules page shows a
warning if it is ever reached.

### Scope

| Setting | Behaviour |
| --- | --- |
| **Everyone** (default) | every visitor gets the quote-only storefront |
| **Guests only** | signed-in customers keep a working cart; everyone else must request a quote |
| **Specific customer groups** | a visitor in any ticked group gets quote-only; a group scope with nothing ticked does not engage |

Groups come from `Customer::getGroupsStatic()`, which answers with
`PS_UNIDENTIFIED_GROUP` for anonymous traffic (`classes/Customer.php:1098-1100`), so
there is no separate anonymous branch.

### Employee preview stays exempt

A back-office preview (`?preview=1&adtoken=…&id_employee=…`) sees the ordinary
storefront, cart included. The check reproduces core's own
(`controllers/front/ProductController.php:136-142`) rather than calling
`ProductController::isPreview()`, because that flag is set inside `init()` and this
guard runs before `init()`. **Limit:** the exemption covers page *rendering*. The
theme's add-to-cart form does not carry `adtoken`, so an employee clicking "Add to
cart" from a preview page is still refused unless the request itself carries the
preview credentials. Native catalog mode has no preview exemption at all, so this is
strictly better, not worse.

**On PrestaShop 9 there is no preview exemption.** 9.x validates `adtoken` as a Symfony
CSRF token held in the employee's back-office session (`LegacyAdminTokenValidator`,
called from `ProductController::init()`), which the 1.7/8 hash cannot reproduce. The
check answers *not a preview* on 9.x, so an employee preview sees the quote-only
storefront — the same as native catalog mode. It fails closed: no shopper reaches the
cart through it.

### Existing carts, and the order route

- **Existing carts are not deleted.** Toggling quote-only on leaves every cart row
  untouched, so toggling it off restores them intact. Destroying customer data on a
  settings change is not reversible and was not asked for.
- **Removing products from an existing cart is still allowed.** `delete` is
  deliberately excluded from the blocked operations (`TackQuoteOnlyMode::CART_ADD_KEYS`):
  a shopper who had a cart when the switch was flipped must be able to empty it rather
  than be stranded with items they can no longer check out.
- **Checkout is blocked** by core, at `controllers/front/OrderController.php:246`.
- **Known gap: "Reorder" refills a cart.** The `submitReorder` action copies a past
  order's products into a new cart without going through `CartController`'s `add`/`update`
  route, so quote-only does not refuse it. Checkout is still refused, so no order results.
  Pre-existing, found in review; not changed here.
- **Known gap: `PaymentModule::validateOrder()` has no catalog-mode check.** A payment
  module's own validation endpoint, called directly with a cart that already holds
  products, is not stopped by quote-only. Pre-existing, found in review; not changed here.
- **Post-purchase pages are explicitly left alone** — `history`, `order-detail`,
  `order-follow`, `order-slip`, `order-return`. Core's catalog mode redirects all five
  away (`HistoryController.php:48`, `OrderDetailController.php:157`,
  `OrderFollowController.php:105`, `OrderSlipController.php:44`,
  `OrderReturnController.php:87`), which would retroactively hide the invoices and
  order history of customers who bought while the shop was still selling. The
  request-scoped flag is simply not set on those pages
  (`TackQuotes::POST_PURCHASE_PAGES`).
- **Prices**: PrestaShop hides prices in catalog mode unless "with prices" is also on
  (`src/Core/Product/ProductPresentationSettings.php:46`), so the module exposes a
  "Keep prices visible in quote-only mode" switch, default on.

### Tests

`tests/QuoteOnlyModeTest.php` loads the real `TackQuotes` class against small
PrestaShop stubs and calls the real guard — it asserts behaviour, not source text.

```
docker run --rm -v "$PWD":/p -w /p php:8.3-cli \
  php tests/QuoteOnlyModeTest.php
```

`tests/` is excluded from the release zip by `scripts/package.sh`.

### Sources and limits

- The behaviour above follows PrestaShop 8.2 source read out of the
  `prestashop/prestashop:8.2-apache` image, and the PrestaShop documentation for hook names.
- **Smarty template caching (`PS_SMARTY_CACHE`).** Quote-only makes the product page differ
  per visitor. `Module::getCacheId()` includes the visitor's groups
  (`classes/module/Module.php:2225-2228`). If a full-page cache sits in front of the shop,
  make it vary by customer group, or keep product pages out of it while quote-only is on.
- **Themes.** The hook placement described here is the one in `classic` and Hummingbird.
  In another theme, check that `displayProductActions` sits inside
  `{if !$configuration.is_catalog}`, as it does in those two.
- **PrestaShop 9.** The 9.x support follows the 9.2.0 source (the `PrestaShop/PrestaShop`
  repository at tag `9.2.0`), the PrestaShop 9 documentation (*Changes in PrestaShop
  9.0.x / 9.1.x / 9.2.x*), and the theme repositories named above. 9.2.2 (2026-12-17) was
  diffed against 9.2.0: `Module::checkCompliancy`, `Configuration`, `OrderController` and
  the theme partials are unchanged; `Cart::updateQty()` now lets a product that became
  unavailable for order be removed (quantity down), and still refuses adds in catalog mode.
- **Not yet checked on a live store:** 9.2's One Page Checkout. Quote-only blocks checkout in
  `OrderController`; confirm on a 9.2 shop with One Page Checkout switched on that a
  quote-only buyer still cannot place an order.

## Registration policy, errors, revoked key and lifecycle (1.6.0)

- **Registration policy.** The quote form shows the seller's own questions for an
  individual request, from TackQuote's `GET /integrations/prestashop/registration-config`,
  kept for five minutes (`TACKQUOTES_REGISTRATION_POLICY`, `TACKQUOTES_REGISTRATION_UNTIL`).
  The form has no company input, so company-only details are not asked. An older
  TackQuote answers 404 and the form stays as it was.
- **Shopper errors.** A failed request shows one fixed translated line, or for 400 and 422 the
  fields to check. Only a sentence about the seller's own questions ("Industry is required.") is
  shown as TackQuote wrote it. The original goes to Advanced Parameters > Logs.
- **Revoked key.** A `401` with `code: api_key_invalid` stores a hash of the key in
  `TACKQUOTES_KEY_REVOKED` and hides the button. A successful Test connection clears it;
  a newly saved key starts clean.
- **Lifecycle.** Enabling, disabling and uninstalling the module (`Module::enable()`,
  `disable()`, `uninstall()`) send `activated`, `deactivated` and `uninstalled` to
  `POST /integrations/prestashop/plugin-lifecycle`, 3 s per call, only when TackQuote's
  ping lists `lifecycle`. A slow or older TackQuote never blocks the action.

## Not implemented (out of scope for this scaffold)

- Order sync (PrestaShop order -> TackQuote). The WooCommerce plugin has
  `Tack_Order_Sync` hooking `woocommerce_order_status_changed`; this module has
  no equivalent yet. `PrestaShopService::syncOrdersInbound()` already exists
  server-side (pull-based, via the seller-portal-authenticated connector), so
  this may not even be needed for parity — PrestaShop orders can be pulled
  instead of pushed.
- A logo/icon asset for the Module Manager listing.
- Translation files (`translations/`) — user-facing strings use `$this->l()`
  / `{l}` so they're translation-ready, but no `.php` translation catalogs are
  included.
- A cart-level "Request a Quote" button (only the single-product page button
  is implemented, matching the task's storefront button requirement).

## Changelog

### 1.8.1: the quote form in the quick view

- Fixed: the quote form opened from a quick view covers the whole window. Before, its dark layer
  covered only the quick view's box. The keyboard stays in the form, and Escape closes the form and
  leaves the quick view open.
- Fixed: a field of the form in the quick view had the same id as the one on the page under it, so a
  label could belong to the other form.
- Fixed: when TackQuote refuses a request, the shopper reads your store's own sentence with the name
  of the field to check. What TackQuote wrote is in Advanced Parameters > Logs.
- For a theme with its own copy of `quote_button.tpl`: it goes on working as before. Copy the new
  file again for the two first points. If your theme's CSS uses an id such as
  `#tackquotes-open-btn`, use the class `.tackquotes-open-btn`.
- For a theme with its own copy of `tackquotes.js`: copy the new file again. An older copy does not
  find the new button, so the button would do nothing.
- The upgrade makes a shop with combined scripts ("Smart cache") join them again
  (`upgrade/upgrade-1.8.1.php`).

### 1.8.0 (2027-01-02): the quote button asks for the chosen options

- Fixed: "Request a Quote" on a product with combinations asks for the combination the shopper
  chose, with its own SKU, its own price at that quantity and its options in the name. Before, the
  quote had the product's base SKU and base price. Without a choice the shopper is asked to make
  one.
- Fixed: in quote-only mode the button stopped working after another option was chosen.
- Fixed: "Request a Quote" works in the theme's quick view, on category, search and home pages too,
  and asks for the combination chosen there. Before, the button did nothing. The module's script and
  style now load on every page that can list products, not on checkout and account pages; the grid's
  scripts still load on product pages only.
- Fixed: the quote form starts with the quantity the shopper set on the product page, until they
  change it in the form, and shows only the newest message.
- Fixed: long option names in the size and color grid wrap instead of being cut, on a phone too.
  Small text in the grid can be read on gray pages, and its message no longer touches the buttons.
- After the update shoppers get the new scripts at once, also when PrestaShop combines them
  (`upgrade/upgrade-1.8.0.php`).

### 1.7.1 (2027-01-02): the grid on gray pages

- Fixed: messages, order limits and quantity boxes of the size and color grid can now be read on
  gray page backgrounds.
- Fixed: the limits, the total and the plain messages of the grid have the page's text color. The
  classic theme's gray for paragraphs made them faint, on white pages too.
- Fixed: after an update shoppers get the new scripts and styles at once, not the ones their
  browser kept, also when PrestaShop combines them (`upgrade/upgrade-1.7.1.php`).

### 1.7.0 (2027-01-01): the size and color grid

- New: a size and color grid on products with combinations, off by default (see *Size and color
  grid*). It adds one hook (`displayFooterProduct`) and two settings, registered on update by
  `upgrade/upgrade-1.7.0.php`.

- Fixed: on phones the "Request a Quote" button ran off the right edge in themes that keep the
  add-to-cart row on one line. It now has its own line, and an outline so it always reads as a
  button. The labels on the quote form line up with their fields.

### 1.6.0 (2026-12-24): your buyer questions on the quote form

- **Your questions on the form.** The quote form now asks the questions you set up in
  TackQuote's buyer settings, so a request that needs them is no longer refused. The form has
  no company field, so questions meant only for companies are not asked. An older TackQuote
  keeps the form as it was.
- **Clearer errors for shoppers.** If a request fails, the shopper sees one plain line instead
  of a technical message. Only a message that names a field to fix is shown as TackQuote wrote it.
- **A refused key hides the button.** If TackQuote stops accepting this shop's API key, the
  quote button hides until Test connection on the Configure page succeeds again.
- **TackQuote hears when you enable, disable or uninstall the module**, so your TackQuote
  workspace shows the shop's real state. A slow or older TackQuote never holds up the action.
- Details: [Registration policy, errors, revoked key and lifecycle](#registration-policy-errors-revoked-key-and-lifecycle-160).

### 1.5.1 — 2026-12-22 — PrestaShop 1.7.5 or later

- **Installs on PrestaShop 1.7.5 or later** (`ps_versions_compliancy` min `1.7.0.0` -> `1.7.5.0`).
  PrestaShop 1.7.0 – 1.7.4 support PHP 7.1 at most, below this module's PHP 7.2.5 floor, so
  the module could not run there as declared. `Module::install()` checks the bound.
- Re-checked against PrestaShop 9.2.2 (2026-12-17) and Hummingbird 2.1.3 (2026-12-08).
  The storefront templates use only Bootstrap classes Hummingbird keeps (`btn`,
  `btn-primary`, `btn-secondary`) and no jQuery or `data-toggle`, so they need no change.

### 1.5.0 — 2026-12-02 — Your TackQuote forms on your pages

A General form is a form you build in TackQuote under Forms, for any purpose. This module
now shows one on your store by framing its hosted page from the TackQuote website, which
runs the form, its spam check and its limits, and receives the submission. Nothing a visitor
types reaches PrestaShop, and no front controller is added for it.

- **Where:** in a CMS page, type `[tackquote_form slug="<form>"]` (hook `filterCmsContent`);
  in a theme template, `{widget name='tackquotes' form='<form>'}` (the module now implements
  `WidgetInterface`) or `{hook h='displayTackQuoteForm' form='<form>'}`. The Configure page
  lists your forms with both snippets.
- **Which forms:** the list from `GET /integrations/prestashop/general-forms`, read on the
  Configure page at most once in five minutes and saved (`TACKQUOTES_GENERAL_FORMS`). The
  storefront renders only a form in that saved list, by slug, and never asks TackQuote. A
  failed read keeps the saved list and is not cached.
- **Which links:** only exactly TackQuote's shape is framed, checked again on every render:
  https, the website host that belongs to the API URL (`api.tackquote.com` gives
  `tackquote.com`; an API URL that is not `api.<host>` allows tackquote.com and its
  subdomains), `/f/<workspace>/<form>`, the query `embed=1`. Anything else renders nothing.
- **The frame:** sandboxed (`allow-scripts allow-forms allow-same-origin allow-popups`),
  lazy, sends only the origin as referrer, and grows with the form; its listener accepts a
  message only from that iframe and TackQuote's origin, of type `tackquote:form-height` with a
  finite height, clamped to 100 to 10,000 px.
- **Upgrade:** `upgrade/upgrade-1.5.0.php` registers `displayTackQuoteForm` and
  `filterCmsContent` on shops that installed an earlier version. Uninstall removes the saved list.
  A `[tackquote_form …]` shortcode left in a CMS page stays on that page as plain text after
  uninstall, so remove it from the page before uninstalling.
- The CMS shortcode follows the `filterCmsContent` contract in the PrestaShop
  documentation: the core passes `['object' => <CMS page array>]` and keeps the `object`
  returned. If the shortcode replacement fails, the page content is kept unchanged.

### 1.4.1 — 2026-11-27 — Test connection no longer reports a wrong API key as connected

The *Test connection* button calls `GET /integrations/prestashop/ping`, which TackQuote
authenticates with the API key. It used to fall back to `GET /health` when the ping
failed for any reason, and `/health` answers 200 without a key, so a wrong or revoked
key read "Connected to TackQuote successfully."

- A 401 from the ping (TackQuote's answer to a wrong, revoked or expired key) now says
  *TackQuote rejected this API key*, with no fallback.
- A 403 comes with a valid key (for example the plan's monthly API-call limit) and shows
  TackQuote's own message, HTML-escaped, with no fallback.
- `/health` is tried only when the ping got no answer (network error, timeout), a 404
  or a 5xx, and it counts only when the body is TackQuote's own health answer
  (`"status": "ok"`, `"database": "connected"`, a numeric `uptime`), never a web page or
  another service's `{"status":"ok"}`. After no answer or a 5xx, TackQuote's `/health`
  gives a warning that TackQuote is reachable but the API key could not be checked,
  never "Connected".
- A 404 from the ping means the *TackQuote API URL* setting is almost always wrong
  (usually missing `/v1`). When TackQuote's `/health` answers at that host, the button
  says *TackQuote answered, but not at the API address: check the TackQuote API URL
  setting (it should end in /v1)* instead of asking you to try again.
- Any other ping status (400, 429, ...) is reported as an error with TackQuote's message.
- A 2xx counts as connected only when it is the ping's own `{"ok": true}`, so a wrong
  API URL serving a web page is an error. A lapsed TackQuote account still answers that,
  so it reads connected.

No configuration, hook or database change; no `upgrade/upgrade-1.4.1.php` is needed.

### 1.4.0 — 2026-11-11 — PrestaShop 9 support

PrestaShop 9.2.0 shipped on 2026-09-30, and the module refused to install on any 9.x
shop. Every change below is version-guarded; 1.7 and 8 run the code they ran before.
The 9.x support follows the 9.2.0 source (see *Sources and limits*).

Upgrading from 1.3.x: Module Manager offers the update because `$this->version` and
`config.xml` both say 1.4.0. No `upgrade/upgrade-1.4.0.php` ships, on purpose: this
release registers no new hook and adds no table or configuration key, and PrestaShop's
upgrade scripts exist for exactly those changes (*Enabling the Auto-Update*). The saved
API URL and API key are kept.

Also in this release: a security policy (`SECURITY.md`, report to
support@tackquote.com), and CI now lints on PHP 7.2 and runs the tests on PHP 8.1, 8.3
and 8.5.

Fixed:

- **Install was refused on 9.x.** `ps_versions_compliancy` max was `8.99.99`, and
  `Module::checkCompliancy()` is a plain `version_compare` against it
  (`classes/module/Module.php:523-530` in 9.2.0). Now `9.99.99`, the bound PrestaShop's
  own v9 module tutorial uses. The minimum stays `1.7.0.0`; 10.x stays refused.
- **The Configure page would have posted to a URL that does not exist on 9.x.** 9.0
  deleted the legacy `AdminModulesController`; `getContent()` now runs inside the Symfony
  `ModuleController::configureModuleAction()`. On 9.x the settings form and the
  "Test connection" form now take their URL from `Link::getAdminLink('AdminModules', false,
  [], ['configure' => …])`, as the v9 docs (*Adding a configuration page (Legacy
  architecture)*) and PrestaShop's own `ps_emailsubscription` do. 1.7/8 keep
  `AdminController::$currentIndex`.
- **Employee preview on 9.x.** 9.x validates the preview `adtoken` with
  `LegacyAdminTokenValidator` (a Symfony CSRF token), and `Tools::getAdminToken()` now
  returns the Symfony user token whenever a kernel exists. The 1.7/8 check cannot match
  and is no longer called on 9.x: preview there sees the quote-only storefront, failing
  closed.
- **PHP 8.5.** `curl_close()` is deprecated in PHP 8.5 (a no-op since 8.0), and 9.1
  recommends 8.5. It is now called only on PHP 7, so a shop in debug mode does not print
  a deprecation in front of the quote-request JSON. Pinned by a test that sends a real
  request through `TackApiClient` with deprecations turned into exceptions; CI now runs
  the tests on PHP 8.1, 8.3 and 8.5 and lints on PHP 7.2.
- **User-Agent.** The client sent `TackQuotes-PrestaShop/1.0.0` whatever version was
  installed; it now sends the installed module version. Informational only; TackQuote
  does not read it.

Checked against PrestaShop 9 and needing no change (docs MCP *Changes in PrestaShop
9.0.x / 9.1.x / 9.2.x*, then 9.2.0 source):

- **Hooks.** None of the five hooks this module registers is in 9.0's removed-hooks list.
  `actionFrontControllerInitBefore` is still the first statement of
  `FrontController::init()` (`classes/controller/FrontController.php:205-212`).
- **Themes.** In Classic (`classic-theme` 3.1.2) and Hummingbird 2.1.2,
  `displayProductActions` is inside `{if !$configuration.is_catalog}` and
  `displayProductAdditionalInfo` is outside it, the layout quote-only mode depends on.
  Hummingbird calls `displayFooter` and `$HOOK_HEADER`.
- **Quote-only enforcement.** `Configuration::set()` still writes only the in-memory
  cache (`classes/Configuration.php:358-385`); `CartController` (lines 89, 116, 156),
  `OrderController::initContent()` (line 265) and `Cart` still consult
  `Configuration::isCatalogMode()`; the cart still routes on `add`/`update`/`delete`
  (`CartController.php:231-233`); the five post-purchase controllers keep their
  `php_self` names. 9.2's One Page Checkout runs inside `OrderController`, behind the same
  catalog-mode redirect.
- **Legacy classes and Tools methods.** Every one the module calls still exists with a
  compatible signature: `Tools::getValue/isSubmit/getAdminTokenLite/redirect/strtoupper`,
  `Validate::isEmail/isName/isAbsoluteUrl/isUnsignedId/isLoadedObject`,
  `Customer::getGroupsStatic/isLogged`, `Group::getGroups`, `Product::getPriceStatic`,
  `Link::getModuleLink/getProductLink/getPageLink`, `HelperForm`,
  `FrontController::registerStylesheet/registerJavascript`, `Module::trans/fetch/
  registerHook/getTranslator/isUsingNewTranslationSystem`. None is on 9.0's removal list
  (which does remove `ajaxDie`; the front controller uses `ajaxRender()`, unchanged).
- **Front controller.** 9.0 added return types to core front controllers, but
  `Controller::postProcess()` and `FrontController::postProcess()` are still untyped, so
  the module's untyped override stays compatible; `$ajax` is still an untyped property.
- **Symfony 6.4, Twig, API Platform (Admin API).** The module uses none of them: no
  Symfony services, no Twig templates, no Admin API resources.
- **Smarty and `trans()`.** 9.0 stops `trans()`/`{l}` from escaping. Every translated
  string that reaches an HTML attribute already passes through `|escape:'html':'UTF-8'`;
  the rest are fixed wordings with no markup.
- **Module directory hardening** (9.0 blocks direct `*.php`, `*.json`, `*.yml` … requests
  under `modules/`). The storefront posts to the module front controller
  (`index.php?fc=module&…`), never to a module PHP file, and the zip ships no
  `composer.json`.
- **`config.xml`.** PrestaShop regenerates it at install; it carries no version range.
- **Wire contract with TackQuote.** Unchanged: same routes, auth headers and payload.
  Only the informational `User-Agent` version string differs (see above).

### 1.3.1 — documentation and manifest guards only, no runtime change

Reconciled against the TackQuote monorepo copy of this module before that copy was
retired. Nothing in `tackquotes.php`, `classes/`, `controllers/` or `views/` changed.

Carried across from the monorepo:

- The distribution link above pointed at release `v1.1.0`. It now resolves to the newest
  release, which is what `scripts/package-all.sh` publishes `tack-prestashop.zip` to.

Corrected in this copy rather than taken from the monorepo:

- The packaging step said `cd integrations/prestashop/modules` and the intro pointed at
  `integrations/wordpress/tackquote/`. Both carry the monorepo's directory prefix, which
  does not exist in this repository. (The monorepo copy additionally spelled the
  WooCommerce plugin `tack-quotes/`; that directory does not exist in either repository,
  so that change was **not** taken.)

Newly pinned by `tests/QuoteOnlyModeTest.php`, because all three of these shipped once
and nothing could see them:

- `config.xml` `<version>` must equal `$this->version`. They disagreed through two
  releases, and PrestaShop keys upgrades off that value — merchants were never offered
  an upgrade.
- `config.xml` `need_instance` must be `1`, or the module's own "no API key is set"
  warning is never constructed and never shown.
- The module description must not advertise order sync. It does not do order sync — see
  *Not implemented* above — and the monorepo copy still claims it does.
