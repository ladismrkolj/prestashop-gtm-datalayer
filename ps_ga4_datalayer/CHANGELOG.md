# Changelog

## 1.4.0

- **`item_id` now equals the Google Merchant Center item id** used by the
  ps-google-merchant module 1.0.6+: the product reference; for a variant its own
  reference, or `<product reference>-<id_product_attribute>` when that
  reference is empty, shared by several variants or equal to a product
  reference. Product pages and listings report a product with variants as its
  default variant, so `view_item` / `view_item_list` / `purchase` use the same
  id as the feed, which dynamic remarketing and Merchant Center reports need.
  Item reports for variant products split once at upgrade (old
  `view_item` ids were the product reference).
  The client-side cart events still use the variant reference reported by the
  cart (identical except for the rare ambiguous references above).

## 1.3.0

- **Quote requests no longer count as purchases.** New setting **Enquiry
  payment modules** (Back Office → module configuration): a comma-separated
  list of payment module technical names (for example `customquote`). When
  an order paid with one of them reaches the confirmation page, the module
  pushes `generate_lead` (same `ecommerce` payload: `transaction_id`,
  `value`, `currency`, `items`) instead of `purchase`. Shops where quote
  requests create real orders no longer report unpaid enquiries as revenue
  or as a Google Ads / GA4 purchase conversion. Leads are also not linked
  to a GA client id for refunds. Empty by default: behaviour is unchanged
  until you fill it in. In GTM, add `generate_lead` to your GA4 event
  trigger (or create a lead conversion for it).

## 1.2.0

Verified end-to-end in a real PrestaShop 9.2 store (Hummingbird and
Classic themes) with a browser test that records every dataLayer push
(`local-dev/e2e/events.mjs`). Most of the fixes below were invisible to
the stub-based unit tests.

**Storefront output moved to `displayAfterBodyOpeningTag`** (the upgrade
unregisters `displayHeader`). PrestaShop computes `displayHeader` inside
`FrontController::initContent()`, before listing pages assign their
products and also on requests that only redirect. As a result:

- `view_item_list` never fired on category, brand, supplier or search
  pages, and `select_item`, quick-view `view_item` and listing
  `add_to_cart` had no product data.
- `login` was lost: the flag was consumed while the login POST built its
  header and then redirected.
- The GTM loader is now printed at the start of `<body>`, so the
  `gtag('consent', 'default', ...)` a cookie banner prints in `<head>`
  always comes first, whatever the module hook order. Consent Mode v2
  works with any banner module without configuration.

Event fixes:

- Non-ASCII text (`č`, `ž`, `–`, ...) was garbled in every event:
  payloads are now printed as escaped JSON instead of base64 decoded
  with `atob()`.
- Listing rows are core `ProductListingLazyArray` objects, not arrays;
  they were skipped entirely.
- `begin_checkout` never fired (PrestaShop 9's checkout page is named
  `checkout`, not `order`) and now fires once per cart, not once per
  checkout step. `add_shipping_info` / `add_payment_info` now carry the
  cart items.
- `add_to_cart` / `remove_from_cart` are derived from the cart contents
  before and after each `updateCart`: correct quantity (was always 1),
  price and selected variant; cart page +/- buttons are now tracked;
  Hummingbird's delete (no cart in its response) works.
- `view_item_variants` fires only when the combination changes (not on
  quantity changes) and carries the variant's label and price.
- `add_shipping_info` fires when the delivery step is submitted, also
  when the preselected carrier is kept. `add_payment_info` no longer
  fires on every checkout page load.
- Quick view, share, out-of-stock alert, newsletter and review events
  now also match Hummingbird's markup and events; the newsletter also
  covers Classic's AJAX subscription.
- `view_promotion` / `select_promotion` put their fields inside
  `ecommerce` with an `items` entry, as GA4 requires, and pick up the
  image slider's slides with a readable name.
- `apply_voucher` now carries the coupon code.
- AJAX listing updates (faceted search, pagination) push a fresh
  `view_item_list`.
- `purchase` / `refund` use the catalog product name with the
  combination in `item_variant` (was "Name (Size: S - Color: White)"),
  and a cart split into several orders is reported as one purchase with
  the combined value. The bogus item `discount` (refunded amount) is
  gone.
- Numbers are encoded as `23.33`, not `23.329999999999998`, on hosts
  with `serialize_precision = 17`.

After upgrading, clear the cache (Advanced Parameters > Performance) so
a combined JS bundle (CCC) doesn't keep serving the old `front.js`.

## 1.1.0

Adds GA4 first-party data - the "Add first-party data" checklist in GA4
(**Set up User-ID**, **Set up user-provided data**, **Set up Measurement
Protocol**). These matter increasingly as third-party cookies and
client-side signals degrade.

- **User-ID** (new switch, on by default). Pushes `user_id` for logged-in
  customers so GA4 stitches their sessions across devices and browsers.
  The value is the PrestaShop customer ID - an opaque internal number,
  never an email, since Google forbids PII as `user_id`. Pushed *before*
  any event on the page, so the first event of a session is attributed to
  the identified user rather than to an anonymous one.
- **`user_properties`** alongside it: `logged_in`, `customer_type`
  (new/returning, from validated order count), `customer_group` and
  `newsletter_subscriber` - all non-identifying, useful for audiences and
  report comparisons.
- **User-provided data / enhanced conversions** (new switch, **off** by
  default). Sends `user_data` with SHA-256 hashed email, phone and name,
  plus unhashed city/postcode/country, following Google's normalisation
  rules: emails lowercased with gmail dots stripped, phones converted to
  E.164 using the address country's dialling prefix, names lowercased.
  Hashing happens server-side - raw values never reach the browser. A
  phone that cannot be put in E.164 is skipped rather than sent in a
  format Google would silently fail to match.
- **Measurement Protocol** refunds now carry `user_id` too, so a
  server-side refund joins the same GA4 user as the original purchase.
- Nothing is sent for anonymous visitors, under either switch.
- Adds `tests/first-party-data-test.php` (run in CI). Its expected SHA-256
  digests were computed independently with Python's hashlib rather than
  with the code under test, so the normalisation rules are genuinely
  cross-checked; it also asserts no raw email, name or phone digits appear
  anywhere in the payload. The hook smoke test now additionally verifies
  the payload actually reaches the template.

## 1.0.5

Fixes a batch of event triggers that were written against *assumed*
PrestaShop contracts. Each is now verified against upstream source.

- Fix: **`view_item` never fired on Quick View.** The Classic theme emits
  `clickQuickView` with the DOM *element* as its payload (`listing.js` reads
  `elm.dataset.idProduct`); the handler treated it as `{id_product: ...}`,
  resolved nothing and returned early.
- Fix: **`remove_from_cart` never fired from the cart page.** `updateCart`
  passes the clicked element's raw `dataset`, so `reason.linkAction` is
  `delete-from-cart` (per `cart-detailed-product-line.tpl`), but the handler
  only matched `delete`.
- Fix: **`view_item_variants` fired twice per combination change.**
  `updateProduct` (theme requests a refresh) and `updatedProduct` (core
  reports completion) are two halves of one interaction, not aliases. Now
  only the completion event is used - which is also the one carrying
  product data.
- Fix: **`apply_voucher` never fired.** The Classic theme's voucher link is
  `data-link-action="add-voucher"`; none of the three spellings previously
  matched.
- Fix: **`newsletter_signup` never fired.** `ps_emailsubscription` submits a
  plain `<form method="post">` causing a full page reload, so waiting for a
  DOM mutation after submit could never work. Detected at page load instead,
  via `.notification-success` (not `.alert-success`) in the newsletter
  block. Error responses are correctly not counted.
- Fix: **`out_of_stock_alert` never fired.** `ps_emailalerts` renders no
  `<form>` at all - it is a `.js-mailalert-add` button posting by AJAX - so
  a `submit` listener could never match. Now tracks the button click and
  waits for the success article in `.js-mailalert-alerts`.
- Fix: **`review_submitted` never fired.** `productcomments` signals success
  by opening the `#product-comment-posted-modal` modal, not by rendering an
  `.alert-success`.
- Fix: **`share` reported `method: "unknown"`.** `ps_sharebuttons` puts the
  network name on the `<li>`, not the `<a>`.
- Fix: **`login` could fire for a visitor who was not logged in** (e.g. on
  arriving at the login page), if a pending flag survived from an earlier
  request. Pending login/sign_up flags are now only emitted while the
  customer is actually authenticated; otherwise they are discarded.
- Adds `tests/event-triggers-test.js` and a shared `tests/lib/dom-harness.js`
  (both run in CI). Every case encodes the real upstream contract with a
  source citation, and each fix above was re-broken to confirm the test
  fails on it.

## 1.0.4

- Fix: `add_to_wishlist` never fired with PrestaShop's official
  `blockwishlist` module. The handler looked for a `data-id-product`
  attribute, but that module renders `data-product-id` (note the word
  order) on its `.wishlist-button` wrapper, so the handler bailed out
  before pushing anything.
- Improvement: wishlist tracking now subscribes to `blockwishlist`'s own
  Vue event bus, which it exposes as `window.WishlistEventBus` after
  emitting `wishlistEventBusInit` on the PrestaShop bus. Its
  `addedToWishlist` event is the only truthful signal - a raw click on the
  heart is not an add, because a logged-out visitor gets the login modal,
  a logged-in visitor can still cancel the list-picker modal, and clicking
  an already-filled heart *removes* the product. The previous click-based
  approach would have over-counted all three.
- The click handler is retained as a fallback for themes/modules that
  render a plain wishlist link, and now accepts `data-product-id`,
  `data-id-product` (on the element or any ancestor) or the current product
  page id. It disables itself when the official bus is active, so the two
  paths can never double-count.
- Adds `tests/wishlist-datalayer-test.js` (run in CI), which reproduces
  `blockwishlist`'s real markup and event contract and asserts both that a
  confirmed add fires exactly once and that a bare click does not.

## 1.0.3

- Fix: push `{ecommerce: null}` before every ecommerce event, as Google's
  GA4 documentation requires. GTM's data layer *merges* successive pushes
  instead of replacing them, so without this the `items` array from an
  earlier event survived into a later one - a category page pushing
  `view_item_list` with 12 items followed by a `select_item` with 1 item
  left GTM reading 12. That silently inflated item counts and, on
  `purchase`, revenue. Applied in `header.tpl`, `purchase.tpl` and
  `front.js`.
- Adds `tests/datalayer-ecommerce-clear-test.php` (run in CI), which checks
  the clear is present and correctly placed, and models GTM's recursive
  index-wise merge to prove the clear actually stops the item bleed.

## 1.0.2

**Critical fix: the storefront rendered as a completely blank page** (empty
page source) on every page, whether or not snippet injection was enabled.

- Fix: `Tools::jsonEncode()` does not exist in PrestaShop 9 (it was removed
  in the 1.7 -> 9 cleanup). It was called from `hookDisplayHeader`, i.e. on
  every single page load. Calling an undefined static method is a fatal
  `Error`, and since PrestaShop renders inside an output buffer, the buffer
  was discarded and the visitor got a blank page with empty source. Now
  uses plain `json_encode()`.
- Fix: `Tools::isEmptyOrNull()` also does not exist in PrestaShop 9. It was
  called from `GA4DataLayerFormatter::variantLabel()`, so any product page,
  cart or order involving a combination hit the same fatal. Now checks the
  `ObjectModel`'s `id` instead.
- Hardening: every hook is now wrapped in a `Throwable` guard. Analytics is
  never worth taking a shop offline for - a failure now degrades to "no
  dataLayer for this request", logged, with the page rendering normally.
  The loggers themselves are guarded too, since logging is a DB write that
  can fail.
- Hardening: rows coming back from `Cart::getProducts()` /
  `Order::getProducts()` are validated before use, so an unexpected shape
  from another module can't cause a `TypeError` under `strict_types=1`.
- Adds `tests/hook-smoke-test.php`, run in CI: it invokes every hook across
  every page type (plus malformed data) and fails if anything throws, gets
  silently swallowed, or if `displayHeader` stops emitting markup. Both
  bugs above were verified to be caught by it.

## 1.0.1

- Fix: the Head/Body snippet fields were double HTML-escaped when the Back
  Office config screen re-rendered them (PrestaShop's admin Smarty already
  escapes `HelperForm` field values once; the module was escaping them a
  second time on top of that). Snippets now display exactly as saved. The
  storefront injection itself (which reads `Configuration::get()` directly,
  bypassing the admin display code) was never affected by this bug - but if
  you saved the settings form while the garbled text was showing, re-paste
  the snippet and save once more to clear out the corrupted stored value.

## 1.0.0

Initial release.

- 12 core GA4 eCommerce funnel events (`view_item_list`, `select_item`,
  `view_item`, `add_to_cart`, `remove_from_cart`, `view_cart`,
  `begin_checkout`, `add_shipping_info`, `add_payment_info`, `purchase`,
  `view_promotion`, `select_promotion`).
- 3 extended eCommerce events (`add_to_wishlist`, `refund`,
  `view_item_variants`).
- 4 store-engagement events (`search`, `login`, `sign_up`, `share`).
- 4 PrestaShop-specific micro-conversions (`apply_voucher`,
  `out_of_stock_alert`, `newsletter_signup`, `review_submitted`).
- Back Office configuration for raw GTM head/body snippets, injection
  toggle, promotions/engagement toggles, and optional GA4 Measurement
  Protocol credentials for server-side refund tracking.
- Purchase deduplication safeguard via a per-order cookie flag.
