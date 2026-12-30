# Sibit Timed Offers

Standalone WordPress plugin for WooCommerce that schedules an existing **Sale Price** for a fixed window, assigns a chosen **product category** while the offer is live, and exposes a native Elementor **Timed Offer Countdown** widget.

No extra pricing engine, no custom price fields, no ACF, no separate admin menu. Everything runs on WooCommerce's native sale price, sale schedule, product CRUD, and Action Scheduler.

- **Version:** 1.0.2
- **Requires:** WordPress 6.0+, PHP 7.4+, WooCommerce **10.5.0+** (runtime-verified on 11.4.1 with its bundled Action Scheduler 4.2.0; 10.5.0 source-checked)
- **Optional:** Elementor (free) for the countdown widget. Elementor Pro Loop Grid / Loop Carousel / Archive Products integration is implemented but was not runtime-tested (see [Known limitations](#known-limitations)).

## Installation

1. Upload `sibit-timed-offers-1.0.2.zip` via **Plugins → Add New → Upload Plugin**, or copy the `sibit-timed-offers/` folder to `wp-content/plugins/`.
2. Activate **Sibit Timed Offers**. WooCommerce must be active; otherwise the plugin shows an admin notice and does nothing. WooCommerce 10.5.0 or newer is required; older versions show an admin error, and timed-offer pricing/category operations are blocked while existing offers are left untouched.
3. No setup screen or database tables are created. Upgrading from v1.0.0 or v1.0.1 keeps all offer data: the version option `sito_offer_version` triggers a one-time reconciliation on `init` (and activation also reconciles).

## Configuring an offer

1. Edit a **simple** or **variable** product.
2. Set the normal WooCommerce **Sale Price** (lower than the Regular Price). For variable products, set a sale price on at least one variation.
3. Open **Product Data → General → Timed Offer Settings** (collapsed by default) and fill in:
   - **Offer start date and time** — site timezone.
   - **Offer expiration date and time** — site timezone, must be later than start and in the future.
   - **Offer product category** — any existing product category, loaded dynamically from `product_cat`.
4. Update/publish the product. All three fields and a valid sale price are required to save an offer.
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

- the half-applied change is rolled back to a snapshot of the previous offer configuration, ownership meta, native sale dates, categories and pending jobs;
- when a previous valid offer existed, its schedule and jobs are restored where the scheduler allows it; otherwise its plugin-owned promotional category is removed so a product is never left in the offer category without a reliable expiry job;
- a failed new offer leaves no offer meta, native dates or promo category behind; the product is not placed in the category before the jobs are registered;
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
- **Content tab:** label preset (English / Persian / Custom), four custom labels, show/hide labels, label position (above / below / beside), unit toggles, layout (horizontal / vertical), responsive alignment, separator toggle and character, direction (auto / LTR / RTL).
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
- The `MutationObserver` watches `document.documentElement` (`{ childList, subtree }`), ignores non-element and text-node mutations, and only queues scanning of newly inserted subtrees that contain (or are) a countdown. Full-document scans happen only on `pageshow` or `window.SitoCountdown.refresh()`. Debounce is 50 ms. Removed elements are dropped on the next tick/scan, and the interval stops when no live countdown remains.
- Assets are registered on `wp_enqueue_scripts`. They are pre-enqueued only on shop and product-taxonomy archives; on other pages they are enqueued only when a countdown actually renders (loop render or widget render). Cart, checkout and account pages never preload the assets.
- Countdown is computed from the visitor's device clock against server-rendered Unix timestamps. A badly wrong device clock shows wrong remaining time. The element is printed only when the server considers the offer active, so cached HTML can extend how long a countdown stays visible past expiry or keep it hidden after start until the cache is invalidated.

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
│   ├── class-sito-offer.php        Offer meta read/validate, timezone parsing, sale-price check
│   ├── class-sito-lifecycle.php    Apply/clear offer, ownership, reconciliation, Action Scheduler, categories, cache
│   ├── class-sito-admin.php        Collapsed General-panel section, save validation, notices
│   ├── class-sito-frontend.php     Shared markup builder, card-scoped loop hooks, asset registration
│   ├── class-sito-controls.php     Shared Elementor content/style control definitions
│   ├── class-sito-elementor.php    Widget registration, Archive Products controls and legacy style fallback
│   └── class-sito-widget-countdown.php  Elementor widget render using shared controls
└── assets/
    ├── js/countdown.js             Shared countdown engine
    └── css/
        ├── countdown.css           Frontend countdown styles
        └── admin.css               Minor admin styling
```

Stored meta: `_sito_offer_start`, `_sito_offer_end`, `_sito_offer_category` (configuration); `_sito_offer_schedule`, `_sito_offer_applied`, `_sito_offer_released`, `_sito_offer_assigned` (ownership). Option: `sito_offer_version`.

## Known limitations

- **Elementor Pro is untested at runtime.** The free Elementor 4.4.4 runtime was tested (widget registration, controls, frontend and Persian/RTL rendering, and real stylesheet generation for both the widget and a fake Archive Products widget). No Elementor Pro was available, so Loop Grid/Loop Carousel templates, the real Archive Products widget, its actual section hook names, the editor UI/live preview and browser-rendered archive layouts were not exercised. Smoke-test on staging with your Elementor/Elementor Pro versions before production. See `TESTING.md`.
- **Elementor version compatibility:** the widget class is required lazily from `elementor/widgets/register` because Elementor 4.x only defines `Elementor\Widget_Base` when its widgets manager boots. In Elementor 4.4.4 with its responsive-controls experiment enabled, responsive controls are stored as one `is_responsive` control (no `_mobile` suffix) and Elementor still generated the expected `@media` rules for both the widget and the archive probe; older Elementor versions use per-device `_mobile`/`_tablet` controls.
- Category assignment and countdown rendering depend on Action Scheduler jobs running. If WP-Cron is disabled and Action Scheduler is not driven by a server cron/CLI runner, jobs run late. Late runs are handled safely (no late category assignment; cleanup happens when the job eventually runs), and a cleared-sale product loses the category at the next reconciliation, but the category appears/removes only when the job runs.
- The countdown is client-clock based.
- WooCommerce version compatibility was runtime-verified only on 11.4.1. WooCommerce 10.5.0 is the declared minimum based on source inspection of its per-product scheduled-sale implementation; actual 10.5.0–11.3.x runtimes were not installed and tested. Unsupported-version guards were tested by forging `WC_VERSION` to 10.4.3 on the 11.4.1 test install.
- WooCommerce 11.x can leave a variation's stored `_price` meta and the variable parent's price range at the sale value after a scheduled variation sale ends; the expiry/activate paths call `wc_apply_sale_state_for_product( $variation, 'end' )` (when available) and resync to correct this.
- Cached HTML pages and cached Elementor grids/carousels need external purging on offer transitions; only WooCommerce transients and WP Rocket's product/term caches (when present) are invalidated. Use the `sito_offer_invalidated` hook for other caches.
- Uninstall is not handled by an `uninstall.php`: deactivating keeps configuration meta by design. Deleting the plugin does not remove offer meta or native sale dates.
- The plugin does not create sale prices: the existing WooCommerce Sale Price field is the discounted price.

## Changelog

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

Quick summary (WordPress 7.2, WooCommerce 11.4.1, bundled Action Scheduler 4.2.0, PHP 8.3.32): PHP lint and JS syntax pass; the original integration suite passed 190/190 assertions; the v1.0.1 regression suite passed 188/188; the new v1.0.2 focused suite passed 133/133 (real WooCommerce admin save handlers, scheduling failures/rollback/recovery, ordinary-product early returns, legacy adoption); the unsupported-WooCommerce gate test passed 14/14 (using a forged `WC_VERSION` on the same test install, not an actual old WooCommerce runtime); the JS engine passed 31/31 behavioral assertions in Node with a fake DOM; Elementor 4.4.4 free probes confirmed widget registration/controls/rendering and scoped responsive CSS generation for the archive controls. Elementor Pro, a real browser, WP Rocket as a real plugin, actual WooCommerce 10.5–11.3 runtimes, and checkout/order flows were not fully verified.
