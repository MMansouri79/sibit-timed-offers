# Sibit Timed Offers

Standalone WordPress plugin for WooCommerce that schedules an existing **Sale Price** for a fixed window, assigns a chosen **product category** while the offer is live, and exposes a native Elementor **Timed Offer Countdown** widget.

No extra pricing engine, no custom price fields, no ACF, no separate admin menu. Everything runs on WooCommerce's native sale price, sale schedule, product CRUD, and Action Scheduler.

- **Version:** 1.0.4
- **Requires:** WordPress 6.0+, PHP 7.4+, WooCommerce **10.5.0+** (runtime-verified on 11.4.1 with its bundled Action Scheduler 4.2.0; 10.5.0 source-checked)
- **Optional:** Elementor (free) for the countdown widget. Elementor Pro Loop Grid / Loop Carousel / Archive Products integration is implemented but was not runtime-tested (see [Known limitations](#known-limitations)).

## Installation

1. Upload `sibit-timed-offers-1.0.4.zip` via **Plugins → Add New → Upload Plugin**, or copy the `sibit-timed-offers/` folder to `wp-content/plugins/`.
2. Activate **Sibit Timed Offers**. WooCommerce must be active; otherwise the plugin shows an admin notice and does nothing. WooCommerce 10.5.0 or newer is required; older versions show an admin error, and timed-offer pricing/category operations are blocked while existing offers are left untouched.
3. No setup screen or database tables are created. Upgrading from v1.0.0–v1.0.2 keeps all offer data: the version option `sito_offer_version` triggers a one-time reconciliation on `init` (and activation also reconciles). Stored offer start/end values remain Unix timestamps; no migration runs and the exact timestamps of existing offers are unchanged.

## Configuring an offer

1. Edit a **simple** or **variable** product.
2. Set the normal WooCommerce **Sale Price** (lower than the Regular Price). For variable products, set a sale price on at least one variation.
3. Open **Product Data → General → Timed Offer Settings** (collapsed by default) and fill in the date and time fields with the Persian **Jalali (Solar Hijri)** calendar:
   - **Offer start date and time** — Jalali date and 24-hour time in the site timezone.
   - **Offer expiration date and time** — Jalali date and 24-hour time in the site timezone, must be later than start and in the future.
   - **Offer product category** — any existing product category, loaded dynamically from `product_cat`.
4. Update/publish the product. All three fields and a valid sale price are required to save an offer.

### Jalali date and time picker

- The two date fields are text inputs (`sito_offer_start` / `sito_offer_end`) with a calendar popup button, a **Clear** link and a `۱۴۰۵/۱۰/۱۰ ۱۰:۳۰` placeholder. They replace the plain Gregorian `datetime-local` inputs only for the plugin's own fields; the native WooCommerce **Regular Price** and **Sale Price** fields and their **Schedule** dates are not modified or hidden.
- Typing is supported in both Persian and English digits. Both `/` and `-` date separators are accepted, minutes are two-digit 24-hour (`00:00`–`23:59`), and both `1405/10/10 10:30` (Jalali) and `2026-12-31 10:30` (Gregorian) forms are understood by the server. Four-digit years 1700 and above are treated as Gregorian; 1601–1699 are rejected as ambiguous. Invalid dates (e.g. `1404/12/30` in a non-leap year, `1405/07/31`, `1405/13/01`, `25:00`, `10:60`) are rejected on save with a WooCommerce admin error.
- The calendar popup shows Persian month and weekday names, starts weeks on **Saturday** and is right-to-left. It supports previous/next month and year navigation, **Today**, hour (00–23) and minute (00–59) selects, **Apply** and **Clear**. The popup is moved to `<body>` and positioned with `position: fixed` so it is not clipped by WooCommerce panel overflow.
- The configured WordPress site timezone and UTC offset (e.g. `Asia/Tehran (UTC+03:30)`) are shown under the fields. Conversion and validation use `wp_timezone()` on the server; browser and PHP default timezones are not used.
- Formatting is deliberately isolated from WordPress/WooCommerce date filters and localization plugins: the plugin does not call `wp_date()`, `date_i18n()`, `mysql2date()` or change global date formats/timezones. Persian WooCommerce, WP-Parsidate or similar plugins are therefore not required and do not change how the stored timestamps are interpreted.
- Browser-side date conversion lives in `assets/js/sito-jalali.js` (adapted from jalaali-js, MIT — see `assets/js/jalali-LICENSE.txt`); the calendar UI is `assets/js/sito-admin-picker.js`; styles are scoped under `.sito-picker` in `assets/css/admin.css`. These assets are enqueued only on `post.php` / `post-new.php` for `product` screens.
- **Internal representation stays unchanged:** the stored `_sito_offer_start` / `_sito_offer_end` meta values are still Unix timestamps. The Jalali fields are presentation/input only; no hidden timestamp field is posted and the browser never calculates the stored timestamp. The server is authoritative for conversion, validation and the exact `H:i` minute.
- Existing v1.0.0–v1.0.2 offers are shown in the picker in Jalali time in the site timezone and keep their exact stored Unix timestamps; saving an unchanged form preserves the exact start/expiry timestamps and does not reschedule jobs.
5. To remove an offer, either tick **Clear timed offer** or empty all three fields. Clearing removes the native sale schedule **only if the plugin still owns it**, removes any category the plugin added, and cancels pending jobs. WooCommerce's own (non-scheduled) sale price is left untouched, so an ordinary discount resumes.

Invalid input is rejected with a WooCommerce admin error and nothing is changed. Only `simple` and `variable` products are supported. For a variable product, at least one variation must be eligible (valid sale price and no blocking non-owned sale schedule).

## Lifecycle

| Moment | What happens |
| --- | --- |
| Save, before start | The native WooCommerce sale schedule (`_sale_price_dates_from` / `_sale_price_dates_to`) is written to the product (or eligible variations). Action Scheduler jobs `sito_offer_start` and `sito_offer_expire` are scheduled (unique, group `sibit-timed-offers`). No category is assigned and no countdown is rendered. |
| At start (job runs) | The handler re-reads the saved offer and revalidates: product exists and is simple/variable, category still exists, sale prices are valid and plugin ownership still matches. Only then is the category assigned. Failure removes the plugin-owned category instead of promoting an invalid product. `sito_offer_started` fires on success. |
| While active | Loop cards and the Elementor widget render one countdown per card. The product is in the offer category. |
| At expiry (job runs) | The plugin-owned category is removed; expired variable prices are refreshed before ownership meta is dropped. Native past sale dates are left in place, so WooCommerce keeps the sale inactive and any independent discount created later is preserved. `sito_offer_expired` fires. |
| Late / duplicate / stale jobs | Handlers read current state at runtime: an early job reschedules itself, a late start only cleans up (never assigns the category), duplicate starts are idempotent, and jobs for removed offers do nothing. |
| Save while active | Native dates are reconciled. If the product no longer has a valid participating sale (price removed/raised, schedule manually changed), the owned category is removed and the countdown hides. Adding a valid sale price back restores participation on the next save. |
| Save active → future | The owned category is removed immediately and the schedule and jobs are replaced. |
| External changes | `woocommerce_update_product` and `woocommerce_update_product_variation` (priority 30) reconcile the offer after admin saves, Bulk Edit, REST API and direct `WC_Product::save()` calls. Ordinary products without offer config or ownership metadata return early without product loads, writes, jobs or cache purges. |
| WooCommerce admin form normalization | WooCommerce rewrites its date-only Sale price dates to `00:00:00` / `23:59:59` before saving. On `woocommerce_admin_process_product_object` and `woocommerce_admin_process_variation_object`, when the submitted classic-form date inputs still match the stored offer's site-timezone calendar dates, the plugin restores the exact stored start/expiry timestamps before WooCommerce saves. This covers simple products, variable parents and variations saved from the variations AJAX endpoint. Changed or cleared WooCommerce date inputs are genuine manual edits and are never restored over. If the plugin offer fields are unchanged, the admin callback skips re-applying the offer so jobs are not churned; changing plugin start/expiry/category still applies the new exact timestamps. |

### Pricing ownership rules

- The plugin writes dates through `WC_Product::set_date_on_sale_from()/set_date_on_sale_to()` and `save()`.
- `_sito_offer_schedule` (`['from'=>ts,'to'=>ts]`) records the native schedule the plugin wrote on a simple product or variation. The plugin only modifies or clears dates that still match this recorded schedule; stale metadata is deleted and never used to overwrite newer manual settings.
- On a **simple product**, an existing non-owned schedule that has not ended is a conflict: the save returns a `WP_Error`, the admin sees an error, and nothing is changed. An already-ended schedule does not block a new offer.
- On a **variable product**, the parent gets the category; the shared schedule is written to every eligible variation (valid sale price, no schedule of its own or an already-ended one, or a schedule the plugin already owns). A variation with its own blocking schedule is preserved, counted in the admin notice, and marked `_sito_offer_released` so later reconciliations do not capture it even after its own schedule ends.
- Ownership meta `_sito_offer_applied` records the parent that wrote a variation's schedule; `_sito_offer_released` marks a variation deliberately excluded from the current offer; `_sito_offer_assigned` records category IDs the plugin added. All are removed with the offer.
- If an administrator manually changes or clears a plugin-owned variation schedule, reconciliation detects the mismatch, drops the stale ownership meta, marks the variation released, and never writes the offer back over it. Saving the timed offer again explicitly re-evaluates eligibility.
- Upgrading from v1.0.0: where `_sito_offer_schedule` is absent but the current native schedule equals the stored offer window (and `_sito_offer_applied` matches for variations), ownership is adopted, so existing offers keep working and still expire cleanly.
- Expired offers (including v1.0.0 leftovers) are cleaned up explicitly. Saving an unchanged expired form does not reapply the offer, produce an error, or convert the old sale price into an ordinary discount. A new timed offer can be configured on the same product afterwards.

### Deactivation / reactivation

- Deactivation cancels all pending plugin jobs and removes plugin-owned categories. Offer configuration meta and native WooCommerce sale dates are intentionally kept, so WooCommerce's native schedule still ends an active sale while the plugin is inactive.
- Activation re-syncs every product with offer meta: expired offers are cleaned up, future/active offers are rescheduled, and the category is re-assigned for active offers.

### Scheduling failures and recovery

Required Action Scheduler jobs are part of activation. If Action Scheduler is unavailable or `as_schedule_single_action()` fails for either the start or expiry job:

- the half-applied change is rolled back to a snapshot of the previous offer configuration, ownership meta, native sale dates, **sale prices**, categories and pending jobs;
- because WooCommerce persists the submission before the plugin's admin callback runs, the previous pricing state (`_regular_price`, `_sale_price`, `_price`, `_sale_price_dates_from`, `_sale_price_dates_to`) is captured before WooCommerce saves the product or variations (`admin_capture_product_pricing` / `admin_capture_variation_pricing`);
- when a previous valid offer existed, its schedule, prices and jobs are restored where the scheduler allows it; otherwise its plugin-owned promotional category is removed so a product is never left in the offer category without a reliable expiry job;
- a failed new offer leaves no offer meta, native dates, newly entered unrestricted discount or promo category behind: a newly entered Sale Price that was not present before is rolled back, while a legitimate pre-existing ordinary discount is restored, not removed; the product is not placed in the category before the jobs are registered;
- on variable products the original variation prices/dates and ownership meta are restored, variations are resynced and the parent price map is refreshed; unrelated admin edits made in the same submission (e.g. title/content) are not overwritten;
- the failure is reported through `do_action( 'sito_offer_schedule_failed', $product_id, $errors )`, logged through the WooCommerce logger (`source=sibit-timed-offers`), and surfaced as an admin error on save.

Missing jobs for a configured offer are re-registered idempotently on the next product/variation save, on start/early-expiry handler runs, and during reconciliation/activation/upgrade. An existing job at the exact expected timestamp is reused rather than duplicated.

### WooCommerce compatibility

- **Minimum:** WooCommerce 10.5.0. WooCommerce 10.5.0 introduced per-product Action Scheduler sale events that apply/end sales without clearing the native sale dates; earlier releases cleared native sale dates in the daily cron, which conflicts with exact plugin-owned schedule tracking. Unsupported versions get an admin error notice; offer apply/reconcile/scheduled handlers and admin saves are blocked without touching existing stored offers.
- **Verified at runtime:** WooCommerce 11.4.1 (bundled Action Scheduler 4.2.0), WordPress 7.2, PHP 8.3.32. WooCommerce 10.5.0 was source-checked for the per-product sale-event API but not run in the test environment; versions 10.5.0–11.3.x were not runtime-tested.
- The plugin header declares `WC requires at least: 10.5` and `WC tested up to: 11.4.1`.

## Elementor: Timed Offer Countdown widget

When Elementor is active, the plugin registers the **Timed Offer Countdown** widget (`sito_timed_offer_countdown`, categories `woocommerce-elements` and `general`).

- On a single product, a Loop Grid/Loop Carousel item, or a loop template it auto-detects the current product. It renders only while the offer is inside its `[start, end)` window and at least one sale genuinely participates.
- Ordinary products, future offers, and expired offers render nothing on the frontend.
- **Editor preview:** in Elementor edit mode it falls back to a demo countdown (2 days 3 hours 4 minutes 5 seconds) when no live offer exists.
- No product selector: the widget follows the product in context.
- **Content tab:** label preset (English / Persian / Custom), four custom labels, show/hide labels, label position (above / below / beside), unit toggles, optional **Persian digits** display switch (default off; shows `۰۱` etc. in the updated countdown numbers while keeping the existing English/Persian labels), layout (horizontal / vertical), responsive alignment, separator toggle and character, direction (auto / LTR / RTL).
- **Style tab:** main container (background, width, height, alignment, padding, margin, border, radius, box shadow), countdown boxes (background, width, height, min-width, padding, gap, border, radius, box shadow), numbers (typography, color, text shadow), labels (typography, color, text shadow, padding, alignment, spacing), separators (typography, color, size, alignment, spacing). All sizing/spacing controls are responsive and use Elementor group controls, global colors and global fonts.
- The standard **Advanced** tab is preserved (Elementor supplies it).
- Control definitions live in `includes/class-sito-controls.php` and are shared with the Archive Products integration.

### Standard archives and Archive Products

- On standard WooCommerce archives the plugin renders exactly one countdown per product card at a single default position (`woocommerce_after_shop_loop_item`, priority 15). Deduplication is scoped to the current card, not to the product ID for the whole request, so the same product can still show a countdown in multiple independent grids/carousels.
- If an Elementor widget renders the countdown inside the same card, the loop output for that card is suppressed, preventing native-hook/widget duplication.
- For Elementor Pro's **Archive Products** widget, a **Timed Offer Countdown** content section and shared style sections are added to the `woocommerce-archive-products` widget (`section_query`, `section_layout`, `section_style`, `section_content` hooks, whichever exists). Settings are captured in `elementor/frontend/widget/before_render` and popped after render; the countdown renders at the chosen position (before title, after title, after cart).
- Archive styling uses the same shared Elementor controls with the `sito_archive_` prefix and `{{WRAPPER}} .sito-countdown*` selectors, so Elementor generates scoped, responsive CSS and resolves global colors/fonts. Legacy v1.0.0 `sito_archive_bg/color/padding/radius` settings are still rendered as sanitized inline CSS until the widget is resaved.
- **Archive Products and Loop Grid/Carousel are Elementor Pro internals and were not runtime-tested against Elementor Pro** (not available in the test environment). See Known limitations.

## Frontend engine and assets

- `assets/js/countdown.js` is one shared engine: a single 1 s `setInterval` ticks every countdown. It reads `data-start` / `data-end` (Unix seconds), updates only the unit elements present, and hides elements before start and at/after expiry.
- **Server-synchronized time:** on the first page containing at least one countdown, the engine makes exactly **one** lightweight request to `admin-ajax.php?action=sito_countdown_time` (`POST`/`GET` with `cache: 'no-store'`, `credentials: 'omit'`). The endpoint requires no login, returns only `{ "success": true, "data": { "timestamp": <server milliseconds> } }` with `Cache-Control: no-store, no-cache, must-revalidate, max-age=0` and related no-cache headers, and exposes no other server information. The response is used with the request round-trip midpoint to compute the offset from the visitor's clock. Pages without countdowns make no request. Multiple countdowns and dynamically inserted countdowns (AJAX pagination, Loop Grid/Carousel) share the same one-time sync; there is no per-product or per-second request. If the request fails or is unavailable the engine silently falls back to the device clock.
- **Monotonic ticking:** after sync the engine advances with `performance.now()` monotonic elapsed time, taking `Date.now()` wall-clock drift into account when it is larger so a suspended/backgrounded tab catches up when restored. `visibilitychange` and `pageshow` trigger an immediate recalculation. Before the sync resolves, a countdown that would appear expired by a fast visitor clock is held hidden but not permanently expired; a clock-behind visitor's future element becomes visible once the server offset is known.
- The `MutationObserver` watches `document.documentElement` (`{ childList, subtree }`), ignores non-element and text-node mutations, and only queues scanning of newly inserted subtrees that contain (or are) a countdown. Full-document scans happen only on `pageshow` or `window.SitoCountdown.refresh()`. Debounce is 50 ms. Removed elements are dropped on the next tick/scan, and the interval stops when no live countdown remains.
- Assets are registered on `wp_enqueue_scripts`. They are pre-enqueued only on shop and product-taxonomy archives; on other pages they are enqueued only when a countdown actually renders (loop render or widget render). Cart, checkout and account pages never preload the assets.
- The element is printed only when the server considers the offer active, so cached HTML can still contain a countdown that has already ended, or omit one that has just started, until the page cache is invalidated. The server-time sync ensures a stale cached countdown past its `data-end` is hidden promptly even for visitors with a slow device clock. Pricing, category assignment and activation remain entirely server-side; the countdown only displays time.

## Caching

On every save, start/activation, category assignment/removal and expiry the plugin performs targeted invalidation:

- `wc_delete_product_transients()` and `clean_post_cache()` for the product (and all child variations of a variable product);
- bumps the WooCommerce `product` transient version (`WC_Cache_Helper::get_transient_version( 'product', true )`), covering shop/category product query caches;
- clears the plugin's own per-request render cache;
- when WP Rocket is active (`function_exists` guards only), calls `rocket_clean_post()` for the product and the shop page, and `rocket_clean_term()` for the offer category and the product's categories;
- fires `do_action( 'sito_offer_invalidated', $product_id, $reason )` — the single documented integration point for other page caches/CDNs or cached Elementor grids/carousels containing the product. `reason` is one of `saved`, `activated`, `expired`, `expired_reconcile`, `expired_admin_cleanup`, `cancelled`, `category_assigned`, `category_removed`, `category_missing`, `start_invalid`, `late_start`, `product_saved`, `variation_saved`, `reconciled`, `rolled_back`, `expire_reschedule_failed`, etc.

Invalidation runs even when the product already had the offer category before activation. There is no whole-site purge on every transition.

## Security

- Admin save: nonce `sito_save_offer` (field `sito_offer_nonce`), `edit_product` capability check, sanitization of every field, whitelist validation for product type, dates, and category existence. Output is escaped with `esc_html`/`esc_attr`.
- Jalali date input is validated and converted on the server (`SITO_Offer::parse_local()` → `SITO_Jalali`), using `wp_timezone()`; hidden or browser-supplied timestamps are not trusted. The public countdown-time endpoint returns only the current server timestamp and no user, product, capability or path information.
- Lifecycle handlers accept only integer product IDs and revalidate stored offer data (product, type, category existence, sale prices, ownership) on every run.
- Frontend markup escapes all attributes and text; legacy archive inline styles are sanitized field-by-field.
- Dependency handling: missing WooCommerce shows a notice and stops bootstrap; Elementor files load only after `elementor/loaded`; Action Scheduler calls are wrapped in `function_exists` checks and exceptions are caught.

## Hooks

- `sito_offer_started` — `do_action( 'sito_offer_started', $product_id )` when the start job successfully activates the offer.
- `sito_offer_expired` — `do_action( 'sito_offer_expired', $product_id )` when the expiry job has cleaned up.
- `sito_offer_invalidated` — `do_action( 'sito_offer_invalidated', $product_id, $reason )` after cache invalidation, for page caches/CDNs.
- `sito_offer_schedule_failed` — `do_action( 'sito_offer_schedule_failed', $product_id, $errors )` when Action Scheduler cannot schedule a job.

## File map

```
sibit-timed-offers/
├── sibit-timed-offers.php          Bootstrap, constants, dependency guard, activation/deactivation hooks
├── includes/
│   ├── class-sito-jalali.php       Jalali <-> Gregorian conversion, formatting and validation helpers
│   ├── class-sito-offer.php        Offer meta read/validate, Jalali/Gregorian timezone parsing, sale-price check
│   ├── class-sito-lifecycle.php    Apply/clear offer, ownership, reconciliation, pricing rollback, Action Scheduler, categories, cache
│   ├── class-sito-admin.php        Collapsed General-panel section, Jalali picker markup, save validation, notices
│   ├── class-sito-frontend.php     Shared markup builder, card-scoped loop hooks, asset registration, server-time endpoint
│   ├── class-sito-controls.php     Shared Elementor content/style control definitions (incl. persian_digits)
│   ├── class-sito-elementor.php    Widget registration, Archive Products controls and legacy style fallback
│   └── class-sito-widget-countdown.php  Elementor widget render using shared controls
└── assets/
    ├── js/
    │   ├── countdown.js            Shared server-synchronized countdown engine
    │   ├── sito-jalali.js          Browser-side Jalali conversion/presentation helpers (no timestamp submission)
    │   ├── sito-admin-picker.js    Scoped RTL Jalali admin date/time picker
    │   └── jalali-LICENSE.txt      MIT notice for the jalaali-js-derived conversion code
    └── css/
        ├── countdown.css           Frontend countdown styles
        └── admin.css               Scoped picker/admin styling
```

Stored meta: `_sito_offer_start`, `_sito_offer_end`, `_sito_offer_category` (configuration); `_sito_offer_schedule`, `_sito_offer_applied`, `_sito_offer_released`, `_sito_offer_assigned` (ownership). Option: `sito_offer_version`.

## Known limitations

- **Elementor Pro is untested at runtime.** The free Elementor 4.4.4 runtime was tested (widget registration, controls, frontend and Persian/RTL rendering, and real stylesheet generation for both the widget and a fake Archive Products widget). No Elementor Pro was available, so Loop Grid/Loop Carousel templates, the real Archive Products widget, its actual section hook names, the editor UI/live preview and browser-rendered archive layouts were not exercised. Smoke-test on staging with your Elementor/Elementor Pro versions before production. See `TESTING.md`.
- **Jalali picker testing scope:** the conversion layer, server-side parsing/validation, rendered admin markup, real classic WooCommerce save handlers, and the popup itself in a real headless Chrome on a local WordPress install were exercised. The popup was checked visually with a scheduled Jalali offer; keyboard-only navigation and screen-reader behavior of the popup were not formally tested. See `TESTING.md`.
- **Server-time sync scope:** the endpoint response/headers were verified in PHP and the engine behaviour (visitor clock ahead/behind, stale cached HTML timestamp, multiple countdowns with one request, failure fallback, suspension/restoration, dynamic insertion, Persian digits) in Node with a fake DOM/`fetch`. A live browser fetch against the endpoint and real WP Rocket/CDN page caching were not exercised. If `admin-ajax.php` is blocked by a security plugin or the request fails, the engine falls back to the visitor's device clock.
- **Elementor version compatibility:** the widget class is required lazily from `elementor/widgets/register` because Elementor 4.x only defines `Elementor\Widget_Base` when its widgets manager boots. In Elementor 4.4.4 with its responsive-controls experiment enabled, responsive controls are stored as one `is_responsive` control (no `_mobile` suffix) and Elementor still generated the expected `@media` rules for both the widget and the archive probe; older Elementor versions use per-device `_mobile`/`_tablet` controls.
- Category assignment and countdown rendering depend on Action Scheduler jobs running. If WP-Cron is disabled and Action Scheduler is not driven by a server cron/CLI runner, jobs run late. Late runs are handled safely (no late category assignment; cleanup happens when the job eventually runs), and a cleared-sale product loses the category at the next reconciliation, but the category appears/removes only when the job runs.
- The countdown displays server-synchronized time, but **pricing and offer activation remain server-side**. A cached page can still show a countdown that has just ended until the cache is invalidated; the server-time sync hides it as soon as its `data-end` passes. A newly started offer on cached HTML stays hidden until the page cache is purged via `sito_offer_invalidated`/WP Rocket.
- WooCommerce version compatibility was runtime-verified only on 11.4.1. WooCommerce 10.5.0 is the declared minimum based on source inspection of its per-product scheduled-sale implementation; actual 10.5.0–11.3.x runtimes were not installed and tested. Unsupported-version guards were tested by forging `WC_VERSION` to 10.4.3 on the 11.4.1 test install.
- WooCommerce 11.x can leave a variation's stored `_price` meta and the variable parent's price range at the sale value after a scheduled variation sale ends; the expiry/activate paths call `wc_apply_sale_state_for_product( $variation, 'end' )` (when available) and resync to correct this.
- Cached HTML pages and cached Elementor grids/carousels need external purging on offer transitions; only WooCommerce transients and WP Rocket's product/term caches (when present) are invalidated. Use the `sito_offer_invalidated` hook for other caches.
- Uninstall is not handled by an `uninstall.php`: deactivating keeps configuration meta by design. Deleting the plugin does not remove offer meta or native sale dates.
- The plugin does not create sale prices: the existing WooCommerce Sale Price field is the discounted price.
- The Jalali conversion formulas are derived from jalaali-js (MIT). The MIT notice is included at `assets/js/jalali-LICENSE.txt`; no remote assets, CDN or runtime dependency is loaded.
- The plugin does not modify core WordPress/WooCommerce/Elementor files, does not register global date/timezone filters, and does not alter the unrelated WooCommerce date controls.

## Changelog

### 1.0.4

- Declared compatibility with WooCommerce High-Performance Order Storage (HPOS / `custom_order_tables`) via `FeaturesUtil::declare_compatibility()` on `before_woocommerce_init`. The plugin only reads/writes product posts and product postmeta (plus product taxonomy/options) and never accesses orders or order meta, so no order-storage changes were needed.

### 1.0.3

- **Persian Jalali date/time picker** for the plugin's Offer start/expiration fields: RTL Saturday-first calendar with Persian month/weekday names and Persian digits, month/year navigation, hour/minute selects, keyboard input in Persian or English digits, Clear/Today/Apply, leap-year/month-length validation, and the configured WordPress timezone shown next to the fields. Uses a locally bundled jalaali-js-derived converter (MIT notice included); calendar assets load only on product editing screens and are scoped to plugin fields. Native Regular Price/Sale Price controls are untouched.
- **Internal timestamps unchanged:** offer start/end remain Unix timestamps in `wp_timezone()`; the server performs all authoritative Jalali/Gregorian conversion and validation, no hidden timestamp is posted from the browser, exact `H:i` minutes survive repeated saves, and existing v1.0.0–v1.0.2 offers display and round-trip without migration. Plugin date formatting no longer uses filterable/localized WordPress date functions and does not alter global date/timezone settings, so it is independent of Persian WooCommerce/WP-Parsidate-style plugins.
- **Server-synchronized countdown:** `countdown.js` makes at most one lightweight non-cacheable request to a public `sito_countdown_time` endpoint (returns only the server timestamp) per page containing countdowns, then ticks monotonically with `performance.now()` and catches up across browser suspension/restoration. Handles visitor clocks ahead/behind, stale cached HTML timestamps, dynamic countdowns (AJAX pagination/Loop Grid/Loop Carousel), graceful device-clock fallback, and adds an optional Elementor **Persian digits** display switch (default off) while preserving the shared engine and all styling controls. Pricing/activation stays server-side.
- **Sale-price rollback safety:** before WooCommerce persists a classic admin save, the plugin captures the original pricing state. When offer scheduling fails, the previously effective pricing is restored: a newly entered unrestricted discount is rolled back, a pre-existing ordinary discount is preserved, the previous valid offer's prices/schedule/category/jobs are restored where possible, and variable products restore variation prices/dates and resync the parent. Unrelated admin edits (title/content) are kept.
- **Focused regression coverage** for Jalali conversion/round-trips/digits/invalid dates/leap years/Nowruz/year boundaries/midnight–23:59/multi-month-year/repeated saves/upgrade display/timezone/filter isolation/picker markup; real WooCommerce admin-save rollback with effective price and cart totals; server-time endpoint output and JS sync scenarios. Existing integration, regression, v1.0.2 and JS suites remain passing.

### 1.0.2

- Fixed classic WooCommerce admin saves rewriting plugin-owned offer start/expiry timestamps to `00:00:00`/`23:59:59`, covering simple products, variable parents and variations saved via the variations AJAX handler; genuine manual WooCommerce date changes remain respected.
- Declared and enforced minimum WooCommerce 10.5.0 with an admin error notice and guards preventing unsafe pricing/category operations on unsupported versions.
- Made offer activation transactional: Action Scheduler start/expiry failures roll back to the previous valid state, never leave a product in the promo category without a reliable expiry job, log via the WooCommerce logger, and recover missing jobs idempotently on later saves/handlers.
- Added early returns for ordinary products/variations with no offer config or ownership metadata, avoiding unnecessary queries, meta writes, scheduling calls and cache/ WP Rocket purges while keeping orphan cleanup and v1.0.0 ownership adoption.
- Added focused v1.0.2 regression tests and unsupported-version gate tests; existing integration, regression, Elementor free probes and JS engine suites remain passing.

### 1.0.1

- Hardened ownership tracking against manually changed schedules, fixed duplicate archive countdowns, variable eligibility, expiry cleanup, cache invalidation and Elementor Archive Products styling controls. See `TESTING.md` for the full v1.0.1 matrix preserved in this release.

## Testing

See [TESTING.md](TESTING.md) for the verified/unverified matrix, issue status and exact commands.

Quick summary (WordPress 7.2, WooCommerce 11.4.1, bundled Action Scheduler 4.2.0, PHP 8.3.32): PHP lint and JS syntax pass; the original integration suite passed 190/190 assertions; the v1.0.1 regression suite passed 188/188; the v1.0.2 focused suite passed 133/133; the v1.0.3 focused suite passed 147/147 (Jalali conversion/validation/round-trip/isolation, real WooCommerce admin-save pricing rollback with cart totals, server-time endpoint); the unsupported-WooCommerce gate test passed 14/14 (forged `WC_VERSION`, not an actual old WooCommerce runtime); the JS engine passed 31/31, the Jalali JS helper 49/49 and the v1.0.3 countdown-sync scenarios 33/33 in Node; Elementor 4.4.4 free probes confirmed widget controls including `persian_digits`, rendering, and scoped responsive CSS. The Jalali popup was captured in headless Chrome against the local test site (`screenshots/sito-jalali-picker-admin.png` in the repository; not shipped in the plugin ZIP). Elementor Pro, actual WooCommerce 10.5–11.3 runtimes, WP Rocket as a real plugin, Persian WooCommerce/WP-Parsidate, and full checkout/order flows were not verified.
