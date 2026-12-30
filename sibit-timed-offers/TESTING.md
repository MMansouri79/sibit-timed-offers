# Testing report — Sibit Timed Offers 1.0.4

## v1.0.4 HPOS compatibility

Audit: plugin PHP has no order/order-meta access (`WC_Order`, `wc_get_order`, `shop_order`, `wc_orders`); the only direct database query targets `postmeta`/`posts` for product variations, and `get_posts()` queries `product`/`product_variation`. The main plugin file declares `custom_order_tables` compatibility with `Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true )` on `before_woocommerce_init`. Verified against WooCommerce 11.4.1 and re-ran all existing suites (details below remain the v1.0.3 baseline plus the same regression checks). No storage settings were changed.

## v1.0.3 testing baseline

Date: 2026-12-30. All tests ran locally on Windows against throwaway installs in a temp directory. No production site was touched. **This report is not a production-readiness sign-off:** critical WooCommerce pricing/scheduling/admin-save paths were verified in real WordPress/WooCommerce/Action Scheduler runs, the Jalali popup was checked in headless Chrome, and the countdown sync logic in Node, but Elementor Pro, a real WP Rocket install, Persian WooCommerce/WP-Parsidate, checkout/order creation, actual WooCommerce 10.5–11.3 runtimes, and other untested versions were not. See [v1.0.3 issue status](#v103-issue-status), [v1.0.2 issue status](#v102-issue-status), [v1.0.1 issue status](#v101-issue-status-preserved) and [Not verified](#not-verified--untested-honest-gaps).

## Environment

| Component | Version / notes |
| --- | --- |
| PHP CLI | 8.3.32 (NTS x64), `pdo_sqlite` and `sqlite3` loaded for the test site |
| WordPress | 7.2, SQLite via the `sqlite-database-integration` drop-in |
| WooCommerce | 11.4.1 (bundled Action Scheduler 4.2.0) |
| Site timezone | `Asia/Tehran` (PHP default timezone UTC — exercises timezone conversion) |
| Elementor | Free 4.4.4 (active only for the widget and archive probes) |
| Elementor Pro | **Not available** |
| WP Rocket | **Not installed**; `rocket_clean_post()` was exercised with a test-defined stub function. Real WP Rocket/CDN behavior was not tested in v1.0.3 either |
| Browser / Node | Node 24.19 for JS suites; headless Google Chrome 159 for the Jalali admin popup screenshot (a real browser run, but not an interactive manual click-through) |
| Persian WooCommerce / WP-Parsidate | **Not installed**; date-filter isolation exercised with simulated `date_i18n` / date-format filters |

## How to run

Test files live in `tests/` at the repository root and are **not** shipped in the plugin ZIP. `tests/` also contains the `sito-install.php` bootstrap used to create the throwaway test site (it expects plugins `sqlite-database-integration`, `woocommerce`, `sibit-timed-offers` and, for the probes, `elementor`). Replace `/path/to/repo` with your checkout path and run from the WordPress root:

```powershell
$repo = 'C:\path\to\repo'

# refresh plugin + tests into the test site
Remove-Item wp-content\plugins\sibit-timed-offers -Recurse -Force -ErrorAction SilentlyContinue
Copy-Item "$repo\sibit-timed-offers" wp-content\plugins\sibit-timed-offers -Recurse -Force
Copy-Item "$repo\tests\sito-install.php" .
Copy-Item "$repo\tests\sito-tests.php" .
Copy-Item "$repo\tests\sito-regression-tests.php" .
Copy-Item "$repo\tests\sito-v102-regression-tests.php" .
Copy-Item "$repo\tests\sito-v102-unsupported-test.php" .
Copy-Item "$repo\tests\sito-v103-regression-tests.php" .
Copy-Item "$repo\tests\sito-ajax-probe.php" .
Copy-Item "$repo\tests\sito-elementor-probe.php" .
Copy-Item "$repo\tests\sito-archive-probe.php" .

# fresh DB for each suite
Remove-Item wp-content\database -Recurse -Force -ErrorAction SilentlyContinue
Remove-Item wp-content\debug.log -Force -ErrorAction SilentlyContinue
php -d extension=pdo_sqlite -d extension=sqlite3 sito-install.php

# suites (fresh DB for each; see below)
php -d extension=pdo_sqlite -d extension=sqlite3 sito-tests.php
php -d extension=pdo_sqlite -d extension=sqlite3 sito-regression-tests.php
php -d extension=pdo_sqlite -d extension=sqlite3 sito-v102-regression-tests.php
php -d extension=pdo_sqlite -d extension=sqlite3 sito-v102-unsupported-test.php
php -d extension=pdo_sqlite -d extension=sqlite3 sito-v103-regression-tests.php
php -d extension=pdo_sqlite -d extension=sqlite3 sito-ajax-probe.php

# JS suites (no WordPress needed; resolve the scripts from the repo)
node "$repo\tests\sito-js-test.js"
node "$repo\tests\sito-jalali-test.js"
node "$repo\tests\sito-js-v103-test.js"

# Elementor probes (need Elementor active)
php -d extension=pdo_sqlite -d extension=sqlite3 sito-elementor-probe.php
php -d extension=pdo_sqlite -d extension=sqlite3 sito-archive-probe.php
```

## 1. Static checks — PASS

- `php -l` on all PHP files in `sibit-timed-offers/` and `tests/`: **0 failures**.
- `node --check` on `assets/js/countdown.js`, `assets/js/sito-jalali.js` and `assets/js/sito-admin-picker.js`: **OK**.

## 2. Original integration suite — 190/190 PASS

```
php -d extension=pdo_sqlite -d extension=sqlite3 sito-tests.php
# RESULT pass=190 fail=0
```

Run against the real plugin on a freshly installed database. Action Scheduler jobs in the queue tests were executed by `ActionScheduler_QueueRunner::instance()->run()` after their scheduled timestamps (real `sleep()`), not by calling the handlers directly. It covers ordinary products, future/active/expired offers, modified offers, real AS queue timing (early/late), variable products and conflicts, admin validation, category change, active→future, deactivate/reactivate, archive context logic (fake widget object), escaping/Persian/RTL, and the legacy archive inline style fallback.

`debug.log` on the clean run contained no plugin notices/warnings/fatals (only WooCommerce's own `_load_textdomain_just_in_time` notice during CLI bootstrap, filtered out).

## 3. v1.0.1 regression suite (R1–R16) — 188/188 PASS

```
php -d extension=pdo_sqlite -d extension=sqlite3 sito-regression-tests.php
# RESULT pass=188 fail=0
```

Run on a freshly installed database with the real plugin, real WooCommerce CRUD/hooks and real Action Scheduler. Scenario map:

| Scenario | Verified in the suite |
| --- | --- |
| R1 ordinary sale products unaffected | Ordinary discount stays at sale price, no offer/ownership meta, no card countdown, widget hidden. |
| R2 independent simple schedule preserved | Pre-existing native schedule is not overwritten: `apply_offer()` returns `WP_Error`, admin save reports an error, no offer meta/category/jobs written, native dates unchanged, clearing without ownership leaves dates untouched. |
| R3 expired offers / v1.0.0 leftovers | Unchanged expired admin form produces no error and cleans config; expired owned schedule is not turned into an ordinary discount (price 100, not on sale); real admin save order (WooCommerce saves the product, reconciliation cleans the expired offer, then admin callback runs) leaves no error and past sale inactive; expired offer followed by a new ordinary discount via CRUD save preserves the new discount and removes the expired metadata/category. |
| R4 owned vs manually modified schedules | Manual native schedule change on simple product/variation drops stale ownership meta, keeps manual dates, removes plugin-owned category and countdown; cancel does not clear manual dates; manually cleared variation schedule stays cleared, is marked `_sito_offer_released`, excludes parent offer from category/countdown, later parent saves do not reapply it, and an explicit offer re-save re-includes the eligible variation. |
| R5 standard archive card | All three loop hooks inside one card render exactly one `data-sito-countdown`; before/after-title hooks stay silent outside Archive context. |
| R6 same product in multiple independent grids | Two independent cards render two countdowns; widget claims render slot in both cards; outside a card the widget is never suppressed; native loop hook is suppressed inside one card when the widget already rendered there. |
| R7 zero-eligible variable rejected | Two conflicting/none variations → `apply_offer()` error, admin error, no offer/category/jobs, conflicting native dates untouched. |
| R8 mixed eligible/conflicting variations | One eligible gets the offer schedule, conflicting variation preserved and counted; parent gets category/countdown; removing the only eligible sale price releases its owned schedule, hides countdown/category; the conflicting variation is not captured even after its own schedule ends (`_sito_offer_released`). |
| R9 sale price removed before activation | Start handler does not assign category after sale price removed; countdown hidden. |
| R10 sale price changed during active offer | Removing sale price removes category and hides countdown (regular price 100); re-adding a valid sale price restores category/countdown and price 60; changing to 75 applies and keeps offer. |
| R11 deleted promotional category | Expiry after category deletion cleans offer meta, restores regular price, no pending jobs; start with deleted category assigns nothing. |
| R12 cache invalidation & scheduling failure | `sito_offer_invalidated` fires for `saved` (even when category was pre-existing, no taxonomy change), `activated` (even when already assigned), `cancelled`, `expired`; activation bumps product transient version; WP Rocket stub receives product + shop page and product on expiry; scheduling failure via `pre_as_schedule_single_action` returns explicit `schedule_error`, fires `sito_offer_schedule_failed`, and surfaces an admin error containing “Action Scheduler”. In v1.0.2 the failed save also rolls back and leaves no promo category; detailed rollback/recovery coverage is in V6–V8 below. |
| R13 delayed ops + cart boundaries | Late start + late expire never assign the category, leave regular price, no pending work, no countdown; real `WC()->cart` item price and subtotal are 45 during the offer and 100 after expiry cleanup. |
| R14 archive scoped/responsive controls | Real `SITO_Countdown_Controls` definitions with `sito_archive_` prefix: five style sections with `tab=style` and `sito_archive_enabled` condition; all required container/box/number/label/separator controls and group controls registered; every selector starts with `{{WRAPPER}} .sito-countdown`; responsive controls carry real selectors; content controls + argument mapping for Persian/custom labels, unit toggles, label position, separator and RTL verified. |
| R15 deactivation/reactivation safe states | Deactivate removes owned category + invalidates, keeps config/native dates, cancels jobs, leaves ordinary product untouched; reactivate restores active category only, reschedules active expire + future start/expire, leaves ordinary product untouched. |
| R16 v1.0.0 → v1.0.1 upgrade | Version option updated; active simple and variable v1.0.0 offers adopt ownership (`_sito_offer_schedule`, `_sito_offer_applied`), keep config, category, countdown, expire jobs and prices; expired v1.0.0 offer config cleaned, regular price stays regular, ended native dates preserved, category removed; expired v1.0.0 metadata with a new ordinary discount keeps the discount active; a new timed offer can then be configured and activates normally. |

### Bugs found and fixed during testing (v1.0.1)

- **Legacy expired admin form after real save order:** WooCommerce saves the product (firing reconciliation, which cleaned the expired offer) before the plugin's `woocommerce_process_product_meta` callback ran, so the unchanged legacy form looked like a brand-new save with a past expiry and produced an error. Fixed by recording offers expired during the current request (`SITO_Lifecycle::recently_expired_offer()`) and comparing form values against the minute-rounded stored window.
- **Manually cleared/conflicting variation re-captured on later reconciles:** `reconcile_variable()` could rewrite the offer schedule onto a variation whose plugin-owned schedule was manually cleared, or onto an excluded conflicting variation after its own schedule ended. Fixed with `META_RELEASED` (`_sito_offer_released`) and stale-ownership detection; cleared/marked variations stay independent until the offer is explicitly resaved.

## 4. v1.0.2 focused regression suite (V1–V10) — 133/133 PASS

```
php -d extension=pdo_sqlite -d extension=sqlite3 sito-v102-regression-tests.php
# RESULT pass=133 fail=0
```

Run on a freshly installed database. V1–V5 drive the real WooCommerce classic admin handler path (`wp_update_post` → `save_post` → `WC_Admin_Meta_Boxes::save_meta_boxes` → `WC_Meta_Box_Product_Data::save` → `woocommerce_process_product_meta`), and variation saves use the real `WC_Meta_Box_Product_Data::save_variations()` handler used by the variations AJAX endpoint. V6–V8 simulate Action Scheduler failures via `pre_as_schedule_single_action`; V9 observes plugin meta writes, invalidation events, scheduling calls and WP Rocket stubs; V10 checks the minimum-version declaration and notice.

| Scenario | Verified in the suite |
| --- | --- |
| V1 real admin save preserves active simple offer | Active offer with exact timestamps, category, ownership meta, countdown, expire job timestamp/count and active sale price all survive an unrelated product title/content update through the real admin save sequence. |
| V2 future offer exact 10:30–18:30 + manual WC dates | Unrelated admin save keeps exact start/end hour/minute, ownership meta, start/expire job timestamps/counts, and countdown data. A genuine manual change of the WooCommerce date-only inputs is preserved (start-of-day/end-of-day), drops stale ownership, removes category/countdown, and is not overwritten by the unchanged plugin form. |
| V3 changed plugin fields apply new exact schedule | With old WooCommerce date inputs still posted, changing the plugin start/expiry/category applies the new exact timestamps (`11:15`–`19:45`), replaces jobs, updates ownership meta, and does not leave old jobs or future promo category. |
| V4 variable parent real admin save | Parent update preserves both variations' exact native timestamps, `META_SCHEDULE`/`META_APPLIED`, parent category, countdown, and expire job. |
| V5 variations AJAX save + manual variation change | Real `save_variations()` keeps exact variation timestamps/ownership and persists variation edits; manually changing the second variation's date inputs keeps only the unchanged variation owned, preserves the manual date, drops the changed variation's ownership and marks it released, while the parent offer stays active via the remaining variation. |
| V6 new offer scheduling failures | Both jobs failing, only expire failing, and only start failing each return explicit `schedule_error`, roll back to no offer config/native dates/category/jobs, report `sito_offer_schedule_failed`, and never leave pending jobs or promo category. |
| V7 failed update rollback | Failure scheduling only the new timestamps restores the previous valid offer config, native dates, category, active price and previous expire job; total scheduler failure restores the snapshot configuration but removes the promo category and leaves no pending jobs (`previous_restored=false`), proving the category is not left without expiry. |
| V8 missing job recovery / idempotence | Cancelled start/expire jobs are re-registered at the exact expected timestamps by reconciliation; repeated reconciliation reuses the same jobs (no duplicates); `handle_start()` recovers a missing active expiry job; if expiry scheduling fails, the active category is removed and then restored once scheduling works again. |
| V9 ordinary products/variations early-return | Real admin save of an ordinary simple product, ordinary variable parent, and ordinary variation AJAX save produce zero plugin meta writes, zero invalidation events, zero scheduling calls, zero WP Rocket purges, no offer meta/jobs/countdown, while ordinary edits/prices persist. Orphan parent and variation-only ownership cleanup still runs; a legacy v1.0.0 matching offer still adopts ownership. |
| V10 version declaration | `MIN_WC` is `10.5.0`, current runtime is supported, plugin header declares `WC requires at least: 10.5`, and no unsupported notice is printed when supported. |

## 5. Unsupported WooCommerce gate test (U1) — 14/14 PASS

```
php -d extension=pdo_sqlite -d extension=sqlite3 sito-v102-unsupported-test.php
# RESULT pass=14 fail=0
```

This test defines `WC_VERSION` as `10.4.3` before loading WordPress on the same WooCommerce 11.4.1 test install. **It verifies the plugin's unsupported-version branches, not actual WooCommerce 10.4.3 behavior.** Verified: `wc_supported()` false, admin error notice naming installed/minimum versions, `apply_offer()` returns `WP_Error('sito_wc_version')` without changing dates/config/category or scheduling jobs, pre-existing stored offer state is untouched by start/expire/reconcile hooks, admin save is rejected with a `10.5.0` error and does not overwrite stored offer, and `maybe_upgrade()` does not bump/reconcile while unsupported.

### Bugs found and fixed during v1.0.2 testing

- **Variable parent ordinary admin save fell through to clear path:** After adding the admin early-return, an ordinary variable admin form with empty offer fields still called `apply_offer(null)`, producing a `cancelled` invalidation and cache purge. Fixed by checking parent offer/ownership meta first and only checking variation ownership for variable/unknown product types before treating the form as a no-op.
- **Future simple offer kept stale ownership after manual WC date change:** Reconciliation only evaluated ownership in the active window, so a manual change of a future offer's WooCommerce dates left stale `_sito_offer_schedule` meta. Fixed by evaluating `is_schedule_owned()` on every simple-product reconciliation, dropping stale ownership immediately.

## 6. Countdown JS engine — 31/31 PASS (Node, fake DOM)

Run with Node 24 on `assets/js/countdown.js` in a `vm` sandbox with a minimal fake DOM, fake timers and a controllable clock (`../tests/sito-js-test.js`):

- no interval when the page has no countdown; public `window.SitoCountdown.refresh()` exists;
- `MutationObserver` attached to `document.documentElement` with `{ childList, subtree }`;
- future countdown hidden before start; at/after start visible with correctly computed units; seconds update on tick;
- dynamically inserted countdown: debounced scan runs, element appears immediately; **text-node mutations and unrelated inserted subtrees queue no scan; a wrapper containing a nested countdown is discovered and rendered**;
- a single shared 1000 ms interval drives multiple countdowns;
- expiry at/past end boundary hides the element, marks it expired, drops it; other countdowns keep running;
- removing the last live element stops the interval and clears its pointer; re-inserting an expired element starts no timer;
- invalid range, already-past elements hidden; active-on-load renders; future element appears when the shared tick crosses start; partial unit sets update without errors.

Not verified here: real browser rendering, real `MutationObserver` timing, Elementor editor preview iframe behavior, `pageshow` back-forward cache behavior.

## 7. Elementor free 4.4.4 widget probe — PASS

With WooCommerce, Sibit Timed Offers and Elementor 4.4.4 active (`../tests/sito-elementor-probe.php`):

- `elementor/loaded` fired; `SITO_Elementor` loaded; before widgets manager boot `SITO_Widget_Countdown` was not loaded (no fatal); after `get_widget_types()` it was registered as `sito_timed_offer_countdown` (84 widgets total).
- Widget title **Timed Offer Countdown**, categories `woocommerce-elements, general`, script/style depends `sito-countdown`.
- **405 controls** registered (with Elementor's style-control split accounted for) covering the content section and the five shared style sections, plus Elementor's Advanced sections.
- Empty render when no product/offer; live offer renders `data-sito-countdown`, correct `data-start`/`data-end`, not hidden, labels/numbers/separator; Persian + RTL render with `dir="rtl"` and `label-above`; custom labels/unit subset omit seconds/separator; ordinary and expired products render empty.

## 8. Archive Products probe — PASS with a fake Pro widget (real Elementor CSS generator)

Elementor Pro is not installed, so `../tests/sito-archive-probe.php` registers a minimal test widget named `woocommerce-archive-products`, calls `SITO_Elementor::add_archive_controls( $widget, 'section_query' )`, saves a page layout with archive control values, and asks Elementor's real `Core\Files\CSS\Post` to generate CSS.

- Control definitions present: `sito_archive_enabled`, `sito_archive_position`, `sito_archive_label_preset`, `sito_archive_persian_digits`, the five `sito_archive_section_style_*` sections and their styles (e.g. `sito_archive_container_padding`, `sito_archive_box_background_background`, `sito_archive_number_typography_typography`, `sito_archive_separator_color`).
- Elementor's experiment `additional_custom_breakpoints` is on in 4.4.4, so `get_controls()` lists responsive controls once (`is_responsive`) in default mode (641 controls with CSS duplication mode `on`, 407 in default mode). Elementor's CSS generator temporarily switches duplication mode itself and produced the expected `@media` rules.
- Generated CSS (1242 chars) is scoped to `.elementor-<id> .elementor-element-<widget-id> .sito-countdown*` and includes base values plus `@media(max-width:1024px)` for `box_radius_tablet` and `@media(max-width:767px)` for `container_width`, `container_padding`, `container_radius`, `container_alignment`, `box_width`, `box_padding` and `label_alignment`, with `border-radius:4px 3px 2px 1px` and `padding:5px 6px 7px 8px`, proving responsive padding/radius are emitted as real CSS rather than base-only inline styles.

## 9. v1.0.3 focused regression suite (J1–J2, P1–P4, C1) — 147/147 PASS

```
php -d extension=pdo_sqlite -d extension=sqlite3 sito-v103-regression-tests.php
# RESULT pass=147 fail=0
```

Run on a freshly installed database with the real plugin, real WooCommerce 11.4.1, Action Scheduler 4.2.0 and site timezone `Asia/Tehran`:

| Scenario | Verified in the suite |
| --- | --- |
| J1 Jalali conversion, validation, timezone, isolation | `1403/01/01 → 2024-03-20`, leap Esfand 30 `1403/12/30 → 2025-03-20`, `1404/01/01 → 2025-03-21`; leap table (1403 leap, 1404/1405/1406 not); month lengths 31/30/29/30; Esfand 30 rejected in non-leap years, Mehr 31, month 13, day 32 rejected; round-trips for Nowruz/year boundaries and month ends; `Asia/Tehran` 00:00, 10:30 and 23:59 timestamps exact and 10:30 Tehran = 07:00 UTC (no double conversion); Persian-digit, ASCII, slash, dash and Gregorian inputs parse to the same timestamps; invalid time/date/ambiguous-year inputs rejected; PHP default timezone changed to `America/New_York` does not affect conversion; simulated `date_i18n`/`pre_option_date_format`/`pre_option_time_format` filters do not affect plugin formatting; plugin includes contain no `wp_date(`, `date_i18n(`, `mysql2date(` calls. |
| J2 Jalali admin markup and exact round-trip | Stored timestamp renders as `۱۴۰۳/۱۰/۱۰ ۱۰:۳۰` in Jalali (stored Gregorian not shown), two scoped `data-sito-picker-input` fields, RTL with server-provided today, `Asia/Tehran (UTC+03:30)` label, no native `datetime-local`, no hidden timestamp input posted, original field names kept; displayed start input parses back to the exact timestamp; a future v1.0.2 offer displays its exact Jalali date/time; a real classic admin save with a simulated broken `date_i18n` filter preserves exact `10:30–18:30` and keeps start/expire jobs. |
| P1 failed new offer, no prior discount | Real classic admin save submitting Regular 100 / Sale 60 with a failing Action Scheduler schedule returns an admin error, preserves an unrelated title edit, restores regular 100 and empty sale price (newly entered 60 discount rolled back), no native dates, no offer meta/category/jobs, effective price 100, and real `WC()->cart` item price / subtotal / cart total / displayed price all 100. |
| P2 existing ordinary discount + start/expire failure variants | Expire-job failure with a pre-existing ordinary sale 80 and new submitted sale 60 restores sale 80 (not 60, not removed); real cart item/subtotal/total/display all 80; start-job failure with no prior discount restores 100 and leaves no pending jobs. |
| P3 failed modification of a previous valid offer | Active offer 70 modified with new dates/category because scheduling of the new timestamps fails: previous offer config, native schedule, sale price 70, category, start/expire jobs, effective price and cart totals 70 are restored; the failed new category is absent; the unrelated title change is kept. |
| P4 variable product failure | Real `WC_Meta_Box_Product_Data::save_variations()` changes variation sale prices to 50/60; then a failing parent offer modification reports an error and restores each variation's previous sale price (70/80), regular price, exact native dates and ownership meta, keeps previous parent config/category/expire job/title, resyncs the parent effective price to 70 and the parent variation price map (70/80); cart item/subtotal/total for variation 1 are 70. |
| C1 server-time endpoint and Persian digit markup | `wp_ajax_sito_countdown_time` and `wp_ajax_nopriv_sito_countdown_time` registered; script localized with `SitoCountdownConfig` (`ajaxUrl`, `sito_countdown_time`, `admin-ajax.php`); endpoint source sends `no-store`/`nocache_headers` and exposes only `timestamp`; Persian digits markup flag `data-sito-persian-digits="1"` with initial Persian numerals when enabled, absent/ASCII digits by default and with `persian_digits=no`. |

### AJAX endpoint live probe

`php -d extension=pdo_sqlite -d extension=sqlite3 sito-ajax-probe.php` returns
`{"success":true,"data":{"timestamp":1798…}}` with only the `timestamp` key and a current server-millisecond value. The endpoint terminates with `wp_send_json()`; in PHP CLI `headers_list()` is empty, so the non-cache header code is verified from the plugin source (`Cache-Control: no-store, no-cache, must-revalidate, max-age=0`, `Expires`, `Pragma`, plus `nocache_headers()`).

### Jalali JS helper suite — 49/49 PASS

`node tests/sito-jalali-test.js` exercises `assets/js/sito-jalali.js`: all conversions/leap/Esfand/round-trips, Saturday-first weekday mapping (1403/01/01 = Wednesday index 4), Persian month/weekday names, Persian/Arabic/English digit normalization, zero-padded formatting, Persian numeral output, slash/dash/Persian input parsing, dashed `1405-…` never misinterpreted as Gregorian, 23:59/00:00 parsing, and rejection of invalid dates/times.

### v1.0.3 countdown sync JS scenarios — 33/33 PASS

`node tests/sito-js-v103-test.js` runs `countdown.js` in a fake DOM with fake timers/fetch:

- page with no countdowns makes zero requests and starts no interval;
- multiple countdowns (clock-ahead visitor) make exactly **one** `action=sito_countdown_time` request with `cache: 'no-store'` and `credentials: 'omit'`; before sync resolves the clock-ahead countdown is provisionally hidden but not permanently expired, and after sync both show correct server-based remaining time; repeated ticks and dynamically inserted countdowns reuse the same sync (still one request);
- clock-behind visitor sees a future element hidden before sync and correct remaining time after; a stale cached HTML countdown past `data-end` is expired using server time even when the device clock is behind;
- failed sync request: no retry, graceful fallback to device clock, countdown keeps ticking, dynamic countdown after failure does not start a second request;
- browser suspension: wall time advancing 15 s while `performance.now()` advances only 1 s catches up on the next tick; `visibilitychange`/`pageshow` restoration ticks immediately; no extra sync requests;
- Persian digits flag updates all displayed units (`۰۰`, `۰۱`, `۴۰`), countdown expires at the server end boundary and the interval stops;
- missing `SitoCountdownConfig` makes no request and uses the device clock.

Not verified here: a real browser fetch to `admin-ajax.php`, real WP Rocket/CDN cached page, real AJAX pagination/Loop Grid DOM, or Elementor editor preview.

### Elementor free 4.4.4 probes after v1.0.3 changes — PASS

With Elementor active, the widget probe reports **406 controls** (one more than v1.0.2) including the new `persian_digits` switch; the Persian-digits render uses `data-sito-persian-digits="1"` and initial Persian digits `۰۱` while the default render stays ASCII without the attribute. The archive probe reports **642 controls** with `sito_archive_persian_digits=yes`, and generated scoped responsive CSS (1242 chars) is unchanged. Elementor Pro is still not available.

### Jalali picker real-browser capture

Headless Google Chrome 159 opened the real WordPress admin product edit screen (`localhost:8099`, product with a Jalali offer `1405/10/10 10:30`–`1405/10/12 18:45`) and captured `screenshots/sito-jalali-picker-admin.png` (repository file, not shipped in the plugin ZIP): the popup renders right-to-left with Persian month/weekday names, Saturday-first week row (`شنبه` … `جمعه`), Persian numerals, selected day `۱۰`, year/month selects, hour/minute selects, `امروز` / `تأیید` / `بستن` and Clear buttons, the `Asia/Tehran (UTC+03:30)` note, and sits unclipped over the product data panel. Keyboard-only navigation, month/year dropdown interaction and apply/clear clicks were not driven interactively; they are covered by markup/logic inspection and the server-side round-trip tests.

## v1.0.3 issue status

| v1.0.3 requirement | Status | Evidence / remaining risk |
| --- | --- | --- |
| 1. Persian Jalali date/time picker | **Implemented and tested (server logic + real-browser render); interactive keyboard/click-through not automated** | J1/J2, Jalali JS 49/49, headless Chrome screenshot. Full Jalali calendar, Persian month/weekday names, Saturday-first RTL week, Persian digits UI, Persian+English digit input, keyboard + calendar selection, month/year navigation, clear, 24h minute precision, leap/month-length validation, invalid date/time rejection, site timezone shown, scoped assets loaded only on product screens. Not covered: formal accessibility/keyboard-only walkthrough, other browsers. |
| 2. Internal timestamp compatibility | **Implemented and tested** | J1/J2. Unix timestamps unchanged; `wp_timezone()` authoritative; no hardcoded UTC+03:30 / PHP / browser timezone; server-side conversion/validation; no hidden JS timestamps; exact `H:i` preserved across repeated real admin saves; no localized/filterable date calls in plugin PHP; v1.0.2 supply displays and round-trips exactly with no migration. |
| 3. Persian-localization isolation | **Implemented and tested with simulated filters; real Persian plugins not installed** | J1/J2: plugin formatting isolated from `date_i18n`/format filters; no global date/timezone changes; assets scoped under `.sito-picker`/`sito-offer`/unique `sito_` prefixes; v1.0.2 ownership/admin-save fixes preserved (existing suites pass); native Regular/Sale Price fields untouched. Real Persian WooCommerce/WP-Parsidate not available. |
| 4. Server-synchronized countdown | **Implemented; JS logic and endpoint tested, real cached/CDN/browser fetch not tested** | C1, AJAX probe, JS v103 33/33, Elementor probes. Single one-shot non-cacheable sync per page with countdowns; server timestamp authoritative; monotonic ticking; suspension/restoration handling; graceful failure fallback; no requests on pages without countdowns; dynamic countdown support; only timestamp exposed; pricing/activation stays server-side; existing labels + optional `persian_digits` switch; all style controls preserved. Not verified: live browser request, real WP Rocket/CDN, real Loop Grid/Carousel pagination DOM. |
| 5. Sale-price rollback safety | **Implemented and tested in real WooCommerce admin handlers + cart totals; failure simulated via Action Scheduler filter** | P1–P4. Pre-save pricing capture; failed scheduling never activates newly entered unrestricted discount; pre-existing ordinary discount preserved; previous valid offer pricing/dates/category/jobs restored; simple + variable; variation prices/dates restored and parent resynced; unrelated admin edits kept; actual cart item/subtotal/total/display verified. Not verified: non-classic/block editor, REST/Bulk Edit rollback, real Action Scheduler storage failure. |
| 6. Focused regressions and all existing suites | **Implemented and passing** | Main 190/190, R 188/188, V 133/133, U 14/14, v1.0.3 147/147, JS 31/31, Jalali JS 49/49, JS v103 33/33, PHP lint 0 failures, JS syntax OK, Elementor free probes PASS. |

## v1.0.2 issue status

| v1.0.2 issue | Status | Evidence / remaining risk |
| --- | --- | --- |
| 1. WC admin date normalization vs. plugin schedule ownership | **Fixed and tested in real WooCommerce handlers; real browser UI not clicked** | V1–V5. Active/future simple offers, variable parents and variations saved via the real classic admin sequence and the real `save_variations()` handler keep exact `10:30`/`18:30` (and `11:15`/`19:45` after a plugin edit) timestamps, ownership meta, category, countdown and jobs. Genuine manual WooCommerce date-only changes are respected (`00:00:00`/`23:59:59`), drop stale ownership and hide the countdown; unchanged plugin fields never overwrite them. Not covered: REST/Bulk Edit date-only submissions, non-classic (block) editor product form, other WC versions. |
| 2. WooCommerce compatibility | **Fixed and tested on 11.4.1; unsupported path forged; 10.5.0–11.3.x not runtime-tested** | U1 + V10. Minimum declared as `10.5.0` in code/header/README; admin error notice names installed and minimum versions; `apply_offer()` returns `WP_Error('sito_wc_version')` without side effects; handlers/reconcile/upgrade are no-ops preserving existing state; admin save is rejected with an error. Verified from WC source that 10.4.3's daily `wc_scheduled_sales()` clears native sale dates while 10.5.0+ uses per-product Action Scheduler sale events. Actual old/newer WC runtimes were not installed. |
| 3. Action Scheduler failure rollback/recovery | **Fixed and tested with simulated AS failures** | V6–V8. Failure of start, expire, or both rolls back config/ownership/native dates/category/jobs; a new offer is never applied and no promo category is left when expiry cannot be scheduled; a previous valid offer is restored when rescheduling succeeds, otherwise its promo category is removed and `previous_restored=false`. Missing jobs are re-registered idempotently on reconcile/save and `handle_start()` recovers a missing expiry job (removing the category if it cannot). `sito_offer_schedule_failed` + WC logger + admin error preserved. Simulated via `pre_as_schedule_single_action` returning `0`, not a real broken Action Scheduler store. |
| 4. Early return for ordinary products | **Fixed and tested** | V9. Real admin saves of ordinary simple, variable parent and variation AJAX saves trigger zero plugin meta writes, zero `sito_offer_invalidated` events, zero AS schedule calls and zero WP Rocket stub purges, while ordinary prices/edits persist. Orphan ownership cleanup and v1.0.0 legacy offer adoption still run when plugin state exists. Variables still perform one targeted read of child ownership meta (unavoidable to detect variation-only orphans). |

## v1.0.1 issue status (preserved)

| Reported issue | Status | Evidence / remaining risk |
| --- | --- | --- |
| 1. Native schedule ownership | **Fixed and tested** | R2, R4, R8, R16, main suite §9. Conflict detection before any side effect, ownership verified against recorded timestamps, stale meta deleted, manual dates preserved. |
| 2. Expired offers | **Fixed and tested** | R3, R3b, R3c, R3d, R11, R16. Expired offers do not reapply, old sale is not converted to an ordinary discount, new ordinary discounts survive, new timed offers can be created afterwards. |
| 3. Duplicate archive countdowns | **Fixed and tested for standard archives/widget; Archive Products position fixed but not runtime-tested against Elementor Pro** | R5, R6, main suite §14. Card-scoped dedupe, one default hook, widget-vs-hook suppression, same product in multiple cards. Real Loop Grid/Carousel/Archive Products DOM not run. |
| 4. Variable eligibility | **Fixed and tested** | R7, R8, R16, main suite §9. ≥1 eligible required, zero-eligible rejected, independent schedules preserved, participation-based countdown/category, parent price sync, manual schedule overrides stay independent. |
| 5. Runtime validation / lifecycle | **Fixed and tested** (checkout/order creation untested) | R9, R10, R11, R13, R15, main suite §11 (real AS queue). Revalidation at start, deleted category, late jobs, reconcile hooks for CRUD/REST/Bulk Edit saves, explicit scheduling failure reporting; cart item price/subtotal verified, not order creation. |
| 6. Archive Products styling parity | **Fixed but not runtime-tested in Elementor Pro** | Shared controls (R14) and Elementor-generated scoped/responsive CSS verified with a fake Pro widget (§6). Real Pro widget UI/panel, real Loop Grid/Carousel markup and browser layout/RTL not verified. Legacy v1.0.0 inline style fallback kept and covered by the main suite. |
| 7. Caches / performance | **Fixed and tested with stubs; real WP Rocket untested** | R12, main suite §3. Targeted product/child transients, cache version bump, WP Rocket guarded post/term calls (stub verified), `sito_offer_invalidated` hook, no Cart/Checkout preload, targeted MutationObserver, single interval. No real WP Rocket/CDN/page-cache plugin run. |
| 8. Regression tests (16 scenarios) | **Implemented and passing (188/188)** | R1–R16 run against real WP/WC/Action Scheduler. Gaps: Elementor Pro, browser/visual, WP Rocket real plugin, full checkout/order flow, non-tested versions. |

## Not verified / untested (honest gaps)

| Area | Status | Notes / risk |
| --- | --- | --- |
| Elementor Pro Loop Grid / Loop Carousel | **Untested** | Widget product detection assumes Elementor sets up the product context before widget render. Needs a staging check. |
| Elementor Pro Archive Products widget | **Partially tested only** | Controls/CSS verified with a fake Pro widget in real Elementor 4.4.4; real section hook IDs, panel UI, frontend rendering and dedupe with the real widget were not exercised. Tenant DOM may differ between Elementor Pro versions. |
| Elementor editor UI / live preview | **Untested** | `is_edit_mode()` demo window logic was tested via `SITO_Frontend::widget_times(true)`; never opened in the editor. |
| Real browser / visual layout / RTL / responsive CSS in browser | **Partially tested in v1.0.3** | JS logic tested in Node fake DOM; the Jalali admin popup was rendered and captured in headless Chrome 159 (v1.0.3). Frontend countdown in a real browser, real `MutationObserver` timing, interactive popup clicks/keyboard-only navigation and visual responsive layout of frontend widgets were not verified. |
| WP Rocket / page cache / CDN | **Untested** | Only `function_exists('rocket_clean_post')` guard with a stub. `rocket_clean_term()` was not exercised. Cached Elementor grids/carousels need the `sito_offer_invalidated` hook. |
| Checkout, orders, emails, HPOS | **Untested** | Only cart item price and subtotal during/after an offer were verified (R13). Order creation, renewal and admin order screens were not. |
| Late expiry job with page cache | **Untested** | Between expiry time and job execution the product can remain in the category on cached pages until the job runs and purges. Page cache/CDN purge is the site's responsibility via the hook. |
| Other versions | **Untested** | Only WP 7.2 / WC 11.4.1 / Action Scheduler 4.2.0 / Elementor 4.4.4 / PHP 8.3.32. PHP 7.4–8.2, actual WooCommerce 10.5.0–11.3.x, multisite and MySQL were not run. The unsupported-version test forges `WC_VERSION=10.4.3` on the 11.4.1 install and does not exercise real 10.4.3 behavior. Elementor versions that duplicate responsive controls (`_mobile` names) were not run; the fake-stack tests use per-device names, and Elementor's CSS generator handles both modes. |
| Real wp-admin screens | **Partially tested (handlers + headless Chrome render)** | v1.0.2/v1.0.3 tests drive the real classic `save_post` → `WC_Admin_Meta_Boxes::save_meta_boxes` → `WC_Meta_Box_Product_Data::save` path and the real `WC_Meta_Box_Product_Data::save_variations()` handler used by the variations AJAX endpoint. v1.0.3 additionally rendered the product edit screen and opened the Jalali popup in headless Chrome. Interactive browser clicks/typing, redirects, block-editor product form and nonce expiry UI were not exercised. |
| Unsupported-version runtime | **Not run on real old WooCommerce** | The v1.0.2 gate is checked with a forged `WC_VERSION` on the 11.4.1 test install. WooCommerce 10.5.0 itself is the declared minimum based on source inspection of its per-product scheduled-sale implementation; only 11.4.1 was runtime-verified. |
| Action Scheduler storage failure | **Simulated only** | Rollback/recovery tests use the `pre_as_schedule_single_action` filter to force failures. A corrupt/unavailable AS database table or a failure that happens after insertion was not exercised. |
| Uninstall cleanup | **By design not implemented** | No `uninstall.php`; see README. |
