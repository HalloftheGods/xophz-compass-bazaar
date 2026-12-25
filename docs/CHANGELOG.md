# Changelog

All notable changes to the Compass Bazaar plugin. Newest first.

## 2026-12-24

### Security
- **Stripe test mode on `/buy/...` is for administrators only (`Xophz_Bazaar_Checkout_Service::resolve_test_mode`, #8148)**: any visitor could switch a checkout to the Stripe test key with `?test=1`, `?test_mode=1`, `?sandbox=1` or a return URL containing `localhost`. To test, sign in with `manage_options` on that site and add `?test=1`; local installs (including a dotless address such as `http://mycompass`) need no sign-in. Anyone else gets a 403 `test_mode_forbidden`. A return URL to a local app selects test mode for administrators only, and matches the exact host. The `Host` header no longer selects the test key, and test mode never falls back to a live key. Tests: `tests/unit/checkout-test-mode-test.php`.
- **A plan its own plugin refuses is no longer sold from the catalog (`process_buy_request`, #8149)**: a `WP_Error` from `xophz_resolve_buy_request` now goes to the buyer. Before, Bazaar ignored it and could sell a different catalog item.
- **`/buy/...` ignores billing terms in the query string (`Xophz_Bazaar_Checkout_Service::process_buy_request`, #8137)**: `?interval=year` could bill a monthly price once a year, and `?trial_days=700` could add a long free trial. The interval and trial now come only from the checkout catalog, or from the plugin that answers `xophz_resolve_buy_request`. A subscription without an interval renews monthly; one without `trial_days` has no trial. The advertised Card Vault trials (3 days single, 7 days team) are unchanged. Tests: `tests/unit/checkout-billing-terms-test.php`.

## 2026-12-15

### Added
- **Smart barcode shipping weight autofill & override (`Xophz_Compass_Bazaar_Barcode_Weight`, Quick Add, Product Editor)**: Added pure PHP weight parser and category fallback resolver (`includes/class-xophz-compass-bazaar-barcode-weight.php`) with `+0.15` lb net packaging buffer and `0.25` lb minimum floor. Wired `weight_lbs` and `weight_source` across `Open*Facts`, `UPCitemdb`, `Amazon`, `OpenLibrary`, `GoogleBooks`, `openFDA`, `Brocade`, `BarcodeMonster`, `global_barcode_lookup()`, `lookupBarcode()`, and AI photo vision (`weight_lbs`). Added `weight` validation/fallback in Quick Add `apply_create()` (`$product->set_weight()`) and `saveProduct()`. Added standalone unit tests in `tests/unit/barcode-weight-test.php`.
- Extracted `Xophz_Bazaar_Stripe_Session_Builder` (`includes/class-xophz-bazaar-stripe-session-builder.php`) supporting multi-line custom `line_items` (optional `description` and configurable/omitted `tax_code`), `invoice_creation[enabled]=true` with invoice description, footer, and mirrored metadata for one-time payments, optional `customer_email`, configurable `allow_promotion_codes`, and `custom_submit_message` overrides.
- Added standalone unit tests in `tests/unit/stripe-session-builder-test.php`.
- Added `proposals.worldwidewebwork.com` to trusted Bazaar return hosts and site labels in `Xophz_Bazaar_Callback_Renderer`.

## 2026-12-02

### Added
- **First-time marketing opt-in hooks in POS checkout (`Xophz_Compass_Bazaar_Checkout_Finalizer::opt_ins`, #7927)**: Fires `xophz_compass_newsletter_subscribed` and `xophz_compass_sms_subscribed` when a customer opts in to email or SMS marketing for the first time at POS checkout so companion plugins like XP can reward opt-ins without re-triggering on repeat orders.

## 2026-12-01

### Added
- **More than one picture in Quick Add (`Xophz_Compass_Bazaar_Admin_Quick_Add`, #7920)**: `bazaar_quick_save` in `create` mode takes an optional `extra_image_data` list. Each picture is a `data:image/...` string; the list is deduplicated and capped at `GALLERY_MAX` (6). The pictures are saved to the Media Library as the new product's WooCommerce gallery, and the first picture (`image_data`) stays the main image. A create that fails partway also deletes the gallery attachments. Docs: `docs/plugins/bazaar-quick-add.md` in Compass.
- **Product options and variations in the product editor (`Xophz_Compass_Bazaar_Admin_Product_Variations`, #7910)**: `save_product` takes `options` (Size, Color...) and `variations` (price, sale price, SKU, stock, on/off per combination). Options make the product variable; an empty list makes it simple again. Variations are matched by their combination of values; one left out is deleted. Per-variation problems come back as `variation_errors` without stopping the save. Product rows now carry `product_type`, `options`, `variations` and `options_locked` (true for variations on global `pa_*` attributes, which the editor leaves alone). Docs: `docs/plugins/bazaar-product-options.md` in Compass.

## 2026-11-27

### Added
- **Stripe Checkout callback renderer and return routing (`Xophz_Bazaar_Callback_Renderer`, `Xophz_Bazaar_Buy_Router`, #7879)**: Added `/callback/stripe`, `/checkout/success`, and `/checkout/cancel` HTTP 200 landing page rendering for sites without Event Horizon, returning buyers to their originating site/page.
- **Consulting advisory checkout SKUs (`Xophz_Bazaar_Checkout_Service::get_default_catalog`, #7872)**: Added `consulting/1on1` (`consulting-1on1`, $150) and `consulting/team` (`consulting-team`, $500) one-time Stripe Checkout routes with post-checkout booking disclosure.
- **Stripe Checkout disclosures and gated ToS consent (`Xophz_Bazaar_Checkout_Service::create_stripe_session`, #7868)**: Added `custom_text[submit][message]` and `custom_text[after_submit][message]` for recurring plans, and gated `consent_collection[terms_of_service]=required` behind `xophz_stripe_tos_url_configured`.

### Fixed
- **Return URL preservation in checkout sessions (`Xophz_Bazaar_Checkout_Service`, #7879)**: Propagated trusted `return_to` / `HTTP_REFERER` into default Stripe `success_url` / `cancel_url` and preserved `{CHECKOUT_SESSION_ID}` placeholders during URL sanitization.
- **WhiteGLOVE concierge hours and subscription interval fallback (`Xophz_Bazaar_Checkout_Service`, #7867, #7868)**: Aligned Platinum (7h), Uranium (10h), Titanium (12h), and Palladium (20h) hours with the website, and changed default subscription interval fallback from `year` to `month`.

## 2026-11-22

### Added
- **AI Vision Token Usage & Cost Estimation**: Track input and output tokens across Gemini, OpenAI, and Anthropic vision requests with model-specific rate calculation and estimated cost in USD. Added `ai_info` metadata to quick add status responses.
- **Payment Gateway Setup URL Deep Linking**: Added direct `setup_url` and `setup_label` properties to payment gateway responses, supporting both WooCommerce native section routing and custom gateway settings URLs.


## 2026-11-18

### Added
- **Barcode Data Import Preview Modal**: Added interactive preview modal (`AddProductBarcodeImportModal.vue`) when scanning or fetching barcodes in the Product Editor. Shows discovered Title, Full Description, Image thumbnail, Category/Brand, and SKU/Barcode with individual checkboxes allowing users to selectively import specific fields into the product.
- **Selective Import Engine**: Added `applySelectedBarcodeImport` helper in `mergeBarcodeLookup.ts` supporting granular field application and title conflict resolution.

### Changed
- **High-Contrast Barcode Status Feedback**: Fixed barcode status message color in Desktop (`AddProductContentCanvas.vue`) and Phone (`AddProductPhoneBarcode.vue`) editors. Replaced low-contrast grey caption styling with vibrant emerald green (`#4ade80`) for successful matches and bright amber (`#fbbf24`) for warnings, paired with a "Review & Import" action button.

### Fixed
- **Open Library & Waterfall Description Extraction**: Fixed Open Library description parser in both frontend (`useBarcodeLookupWaterfall.ts`) and backend (`class-xophz-compass-bazaar-barcode-sources.php`) to extract `description` strings and `{ type, value }` text objects in addition to subtitle and notes. Enabled Google Books fallthrough enrichment when an initial provider match lacks a description.
- **Quick Add Description & Multi-Meta Matching**: Quick Add (`class-xophz-compass-bazaar-admin-quick-add.php`) requests descriptions (`$need_description = true`), checks `_barcode` and `barcode` postmeta during `find_existing`, and synchronizes SKU, `_barcode`, and descriptions during both product creation and restocking.
- **Option A Multi-Meta Barcode Backfill & SKU Synchronization**: Upgraded `class-xophz-compass-bazaar-admin-product-details.php` to scan for products missing descriptions across `_sku`, `_barcode`, `barcode`, `_global_unique_id`, `_gtin`, and `_upc`. Cross-populates missing SKUs and `_barcode`/`barcode` postmeta automatically during batch execution.

## 2026-11-17

### Added
- **Barcode Waterfall Redundancy**: 10-tier fallback pipeline supporting ISBN (Open Library, Google Books, Internet Archive), NDC (openFDA, DailyMed), grocery and retail databases (Open Food Facts v2/US, Open Products, Open Beauty, Open Pet Food, USDA FoodData Central, Brocade.io, GTINsearch, UPCitemdb, Barcode Monster).
- **Live Scanner Progress Indicator**: Frontend UI in both Desktop canvas and Phone views displays real-time progress indicators showing which active scanner and database is currently being queried (`Searching [database]...`).
- **UPCitemdb Header & Variant Fallback**: Hardened UPCitemdb querying with custom User-Agent and multi-length digit variations (12-digit UPC-A, 13-digit EAN).
- **Parallel Domain Racing**: Upgraded client waterfall resolver with `raceProviders` parallel clustering across open databases (Open Food Facts + Brocade.io + Open Products), cutting lookup latency from 45s down to sub-second responses.

### Added
- **Amazon Search Scraper & Extended Waterfall**: Integrated pure-PHP Amazon search scraper into the barcode lookup waterfall, with anti-bot challenge detection, desktop browser header mimicry, and 4-second timeout. Added Amazon CDN domains to `IMAGE_HOSTS`.
- **Waterfall Transparency & Negative Cache Optimization**: Reduced negative lookup cache TTL from 3 days to 5 minutes with on-demand cache bypass (`fresh` flag). Upgraded lookup responses to return `sources_tried` for full auditability.

### Fixed
- **Camera Device Release & Re-Acquisition**: Resolved camera lock where subsequent scanner sessions reported no camera found until app reboot. Added hardware track termination (`track.stop()`), active stream registry, preemptive track clearance, and awaited asynchronous shutdown before dialog unmount.
- **Quick Add Barcode & Description Persistence**: Quick Add preserves scanned or typed UPC codes when transitioning to manual naming, saves `_barcode` and `barcode` product post meta in WooCommerce along with SKU and GTIN, and guarantees draft descriptions from lookups are saved to new products.

## 2026-11-08 (pre-launch polish, batch 2)

### Added
- **Phone editor**: a full-screen sheet with a Cancel and Save bar, a tab bar, grouped sections and a plain text box with a Format button. Special markup is read-only on phones.
- **Delete products**: swipe, three-dots menu, editor button and a desktop row action. `bazaar_trash_product` and `bazaar_restore_product` move an item to the Trash behind a confirm sheet, with an 8 second Undo, and refuse items with open orders. Nothing is trashed when WordPress has no Trash.
- **Recently deleted**: a list of trashed products with Restore. `bazaar_list_trashed_products` and `bazaar_delete_product_permanently` (Delete forever, behind a second confirm, refused for a product on any order). `Security_Policy` maps 71 actions.
- **Quick Add details**: a create fills the long and short description and a matching existing category from the server's own lookup, never from the phone. The memory table gains `description` (version 26.11.07.2). `bazaar_fill_descriptions` is a manual, batched backfill that stops at a rate limit.
- **Product list**: debounced search, a scan button, phone cards with stock buttons, error and empty states, and Export CSV. `bazaar_pos_lookup` also accepts catalog and stock managers, with `include_hidden` for drafts.
- **POS**: continuous scanning with a 1.5 second repeat guard, a running total, type-the-number on camera failure, and a USB scan caught in the search box.
- **Editor**: Take photo, a Saved message, inline errors, and lookups that fill only empty fields.
- **Pickup board**: polling every 60 seconds, a New order alert, Try again, a store chip and a Shipping tab.
- **Scan a pile**: "+ One more" on the newest row and a hint after an ignored repeat scan.
- **Receipt**: store details, quantity times unit price, tender and change, and a local QR code. New blank-by-default options `xophz_bazaar_store_phone` and `xophz_bazaar_return_policy`.

### Changed
- `saveProduct` keeps prices that were not sent, and `image_data` keeps its real type and extension.
- Inventory CSV uses location 0 and reports skipped rows. The Stats payload drops `avg_discount`, `est_discount` and `est_sales`.
- "Emailed" is said only when the Customer note email is on; otherwise the toast offers a tap-to-call number.
- The receipt key check uses `hash_equals`.

## 2026-11-07 (pre-launch polish)

### Added
- **`bazaar_pos_lookup`** (`bazaar_sell`): the POS finds a scanned code through `Barcode::normalize` and Quick Add's `find_existing`, so short UPC-E and EAN-8 codes match. `Security_Policy` maps 66 actions.
- POS scan not found: an error tone, a vibration and "We don't have that item yet", with Type the price and Add it now. Quick Add opens with `?code=`.
- Editor: tags, seven allowlisted SEO fields, `remove_image`, and a found picture attached on save. "Leave without saving?" guards unsaved changes.
- Fulfillment: `is_paid` on each order, a "NOT PAID YET" chip, and a confirm sheet before Picked up or Delivered.
- Procurement: each line links to a real product, and Dispatch is blocked until all are linked.
- Quick Add: a way out on every item screen, Android Back steps one screen, a leave prompt, and a refresh screen when the login has expired.

### Changed
- `get_products` keeps only page, limit, category, type, stock_status, search and filters. The toolbar filters live in the store and survive paging.
- Fulfillment: only paid orders can be marked Ready. Picked up and Delivered accept processing and ready-pickup orders.
- Quick Add remembers a save for 24 hours (was 10 minutes), reads product codes only (no QR), and keeps an unsettled save through Start over until the page is reloaded.

### Fixed
- Product search: an apostrophe no longer breaks the query, title and SKU searches are prepared, and no match shows nothing instead of the whole catalog.
- Receipts: discounts were subtracted twice. There is now a Sales tax line, plus fees and refunds when they apply.
- Add Product no longer opens with the last product's details.
- An emptied SKU now clears, and the Stats page reads the right part of the response.
- Procurement shows the server's own success or error message.
- The Yearly Sales and Orders Grid links that opened the product grid are gone.

## 2026-11-07

### Added
- **More barcode sources**: when Open Food Facts misses, the lookup asks Open Beauty, Open Pet Food and Open Products Facts in parallel (filter `bazaar_barcode_lookup_parallel` turns that off), then UPCitemdb. Sources and parsers live in `Barcode_Sources`, requests in `Barcode_Fetcher`.
- **Barcode memory**: a network-wide table, `{base_prefix}bazaar_barcode_memory`, so a code one store learned names the item for the next store with no provider call. It holds a name, a brand and a picture address, never a price, stock or which site sells the item. Restricted and in-store GS1 ranges are never stored (`Barcode::is_shared_gtin`). Undo of a Quick Add create puts the row back. Off switch: network option or filter `bazaar_barcode_memory_enabled`. Filter: `bazaar_barcode_memory_row`.
- **`bazaar_quick_image`**: shows a found picture through the store's own server (`wp_safe_remote_get`, 4 MB, jpeg, png, gif or webp only), as JSON because an `<img>` cannot send the nonce header. `Security_Policy` now maps 65 actions.
- A lookup returns up to five pictures (`draft.image_urls`). A save tries them in order, accepting only URLs from that user's last lookup of the code or an Open*Facts host.
- Camera: Codabar, RSS-14 and RSS Expanded. The native reader is used only if it lists the four shelf formats. `(01)` before a valid GTIN-14 is read as the GTIN.

### Changed
- Quick Add's action bar is one row, the main button on the right, with shorter labels (the full wording stays as the accessible name). A fourth button is the one case that wraps.
- The whole price keypad fits above the action bar at 360x640, 360x780 and 412x915. Under 700px tall, keys are 56px and the price in words is hidden.
- A price hint drops its high when it is more than 4 times the low ("Seen online from about $2.05").

### Fixed
- Quick Add's scan box: the camera area now fills its window, and a centered guide replaces html5-qrcode's box, which landed off-center on the cropped video. The whole picture is read.
- Quick Add pictures never showed: the `v-img` had no width in the card's centered grid. Pictures on http or non-Open*Facts hosts also could not be shown or saved.

## 2026-11-06

### Added
- **Quick Add**: a phone-first add and restock screen: `bazaar_quick_lookup`, `bazaar_quick_save`, `bazaar_quick_undo` and `bazaar_quick_recent`, with barcode helpers. A save applies once per user and `client_uuid`; undo works for 15 minutes.
- **Scan a pile**: scan everything first, price it after. `bazaar_pile_add`, `bazaar_pile_list`, `bazaar_pile_set_qty` and `bazaar_pile_resolve` over a new per-site table, `bazaar_quick_pile`, created by `Schema_Installer` (DB version 26.11.06.1). A save with `pile_id` takes the row before writing stock, so one row cannot add stock twice; an undo puts the row back.

### Changed
- `Security_Policy` maps 64 admin-ajax actions (was 56). Quick Add and Scan a pile ask for Bazaar caps and the `wp_rest` nonce only, so `bazaar_stock_clerk` can use them.

## 2026-11-01

### Added
Bazaar Core v2, Phase 1 (spec: `docs/plugins/bazaar-core-v2.md` in the root repo). This entry summarizes the work package commits (#6939 to #6996); it does not replace the per-commit messages, and it does not claim every Phase 1 path is exercised against a live store.
- **Core foundation** (#6939): autoloader, module manifest, `Core_Db` transactions (after-commit and after-rollback callbacks are best effort), money, canonical and request helpers, REST helpers, and a schema installer for ten tables (including the events table used by the outbox).
- **Capabilities and security** (#6940): capabilities, roles, a central admin-ajax policy, a guard, and a REST permission factory.
- **Stock ledger** (#6941, #6945, #6951, #6987): ledger domain and service, wpdb store with WooCommerce projection, locations and modes (including shadow), observer, ledger-owned order lifecycle, backfill, audit, the `wp bazaar` CLI, and REST routes for movements, balances, adjustments and mode. Product stock updates, product saves, the product CSV import and multi-inventory writes go through the ledger (#6953); multi-inventory writes use `bazaar_manage_stock`.
- **Pricing** (#6948): cart request schema, pricer using `WC_Discounts` coupons, line-level discounts, order-parity tax, tax location filter, and the quote and POS config routes.
- **Payments** (#6942, #6949): `PaymentProvider` interface, classifier, registry, four pure providers, `Pos_Authorization::peek`, and payments and refunds repositories with refund allocation and a shift summary.
- **Staff** (#6947): PINs with lockout, staff sessions, per-role limits, one-time approvals, and staff REST routes.
- **Checkout v2** (#6952): state machine, validated request with request hash, repository, order writer, service, finalizer, sweeper, payment hooks, and the REST checkouts route. Legacy `create_pos_order` runs through checkout v2 with a rollback switch (#6956).
- **Refunds v2** (#6957): service with per-rate tax, approvals, tender allocation, a REST route and a legacy adapter.

### Changed
- The shift summary email is built from server totals and follows the staff session (#6956, #6996).
- POS refund and sale paths in the SPA were adjusted alongside these services (#6994).

### Fixed
Review fixes landed after the features above; see the commit messages for detail.
- Checkout: a committed sale is never cancelled, and orders saved but never recorded are cancelled (#6985, #6952); POS sales attach only store customers, never staff accounts.
- Stock: overlapping ledger sales no longer deadlock, observed changes book at their location, and one failing after-commit listener cannot skip the rest (#6987, #6989).
- Staff: PIN and password attempts are counted before the hash check and throttled per operator and address (#6986).
- Refunds: cash before terminal, per-rate limit rounding, discount fees and an approval id on the refund row (#6995); the legacy adapter reports committed sales as success (#6996).
- Test portal token amounts follow store price decimals (#6988).

### Security
- Staff-session handling: a late `staff_session_invalid` for an old token no longer ends a newer staff session; discount limits follow the staff limits (#6994).

## 2026-10-30

### Security
- **POS digital payments now need server-side authorization** (#6783). Before, `renderGatewayPortal` was registered on `wp_ajax_nopriv_bazaar_pos_gateway_portal` (open to logged-out visitors), its mock form posted `{status: 'approved'}` to `window.opener` with target origin `'*'`, the register accepted that message from any window, and `createPosOrder` marked the sale completed with no server check. Pay-by-link also recorded the sale as paid as soon as the link was "sent".
- Removed the `nopriv` hook. The portal and the new `bazaar_pos_authorize_test_payment` action require `manage_woocommerce` or `edit_shop_orders` plus a valid `wp_rest` nonce.
- The portal is test-only: enabled in `local`/`development` environments, otherwise off (override with `XOPHZ_BAZAAR_POS_TEST_PORTAL` or the `xophz_compass_bazaar_pos_test_portal` filter). It no longer shows a pre-filled card form, issues a one-time token (`Xophz_Compass_Bazaar_Pos_Authorization`) bound to cashier, gateway and amount, and posts it to the site origin only.
- `createPosOrder` refuses a digital tender (anything that is not cash, a card terminal, a bank transfer or split) unless it carries a matching unused token; the refused order is deleted.
- Tests: token rules in `tests/run-tests.php`; live checks in `tests/integration/pos-authorization.sh` with `tests/integration/call-handler.php`.

## 2026-10-29

### Added
- **Web order fulfillment** (`Xophz_Compass_Bazaar_Admin_Fulfillment`): a `wc-ready-pickup` ("Ready for pickup") order status registered for HPOS and legacy storage, listed after Processing and counted as paid. New AJAX actions `bazaar_get_fulfillment_orders` (open web orders split into Local Pickup and Delivery, POS orders excluded), `bazaar_mark_ready_for_pickup` and `bazaar_complete_fulfillment`. Marking ready texts the customer through Twilio when it is configured and the order has a phone, otherwise adds a customer note that WooCommerce emails; a failed notification never undoes the status change. (#6779)
- **Bulk sale pricing** (`Xophz_Compass_Bazaar_Admin_Promotions`, `Xophz_Compass_Bazaar_Sale_Pricing`): AJAX actions `bazaar_search_sale_products`, `bazaar_preview_sale_prices`, `bazaar_apply_sale_prices` and `bazaar_clear_sale_prices`. Selects by search, category or product ids; sets a fixed sale price or percent off the regular price on each simple product and each variation, with optional native `date_on_sale_from` / `date_on_sale_to`; batches of 25 parent products per request. (#6780)
- `Xophz_Compass_Bazaar_Twilio::is_configured()`, `pickup_ready_message()` and `send_pickup_ready_sms()`.
- `tests/run-tests.php`: plain-PHP tests for the sale price rules and the order status filters.

### Changed
- `Xophz_Compass_Bazaar_Admin_Orders::getOrders()` now builds each row with the new public `map_order_data()`, shared with the fulfillment board. Output is unchanged.

### Security
- All new actions call `Xophz_Compass_Security::enforce_spa_ajax()` (capability plus `wp_rest` nonce): `manage_woocommerce` or `edit_shop_orders` for fulfillment, `manage_woocommerce` or `edit_products` for sale pricing.
