# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project overview

This is a Laravel 13 (PHP 8.3+) multi-tenant POS / inventory / accounting system (Masar ERP, owned by Hossamali). One installation serves many independent `business` tenants (shops), each with its own locations, users, products, and transactions. The app does not ship the original paid add-ons (Superadmin/SaaS billing, WooCommerce, Repair, Essentials, the paid Manufacturing/CRM, Ecommerce, Hms), and the code that called into them was removed (December 2026): there are no subscription or quota checks any more. Manufacturing, CRM, HR and projects are built into the app itself (`app/Http/Controllers/Manufacturing`, `Crm`, …). `nwidart/laravel-modules` and the generic `ModuleUtil::getModuleData()` hook stay as an extension point for a custom module under `Modules/`; don't add code that references a specific module's classes.

## Commands

**PHP / backend**
```bash
composer install
php artisan pos:setup --db-user=root --db-pass=secret --demo --test-db
    # one-step local setup (app/Console/Commands/SetupDev.php): .env from .env.example, APP_KEY,
    # creates the MySQL databases, migrates, seeds (--demo: demo businesses, login admin/123456),
    # Passport keys; --test-db (re)builds pos_testing for phpunit. Safe to re-run.
php artisan migrate              # or migrate:fresh to rebuild from scratch
php artisan serve --port=8765    # dev server
vendor/bin/phpunit                # full test suite, against pos_testing (see Testing)
vendor/bin/phpunit --filter=TestName   # single test
```
There is no web installer any more: the app counts as installed once `.env` exists (`isAppInstalled()` in `app/Http/helpers.php`), so set up with `pos:setup` or by hand.

**Frontend / assets** — build via Laravel Mix, **not Vite**:
```bash
npm install
npm run dev      # webpack build (development)
npm run watch     # rebuild on change
npm run prod      # production build — run this after any resources/sass or resources/js change
```
The build output (`public/css/`, `public/js/init.js`, `public/js/vendor.js`, `public/fonts/`, `public/images/`, `public/js/skins/`) is **committed**, so a checkout or deploy needs no npm step. Commit a `npm run prod` build together with source changes; if you don't, `.github/workflows/build-assets.yml` rebuilds and commits it on push (Node 22, so build locally with Node 22 to avoid a no-op rebuild commit).
`resources/js/app.js` is compiled by Mix, but most page behavior lives in **hand-maintained files directly under `public/js/*.js`** (`pos.js`, `product.js`, `functions.js`, `common.js`, etc.) that are *not* part of the Mix pipeline — they're referenced straight from Blade via `asset('js/xxx.js')` and edited in place.

Asset cache-busting is automatic: `$asset_v` (set in `AppServiceProvider`) is `config('constants.asset_version')` plus the newest mtime of `public/css/*.css` and `public/js/*.js`, so editing any of those busts browser caches without a manual bump. Heavy libraries are kept out of `vendor.js`: pdfmake loads on demand from `public/js/pdfmake/` when a DataTables PDF export is clicked (loader in `public/js/common.js`), and FullCalendar is `public/js/fullcalendar.js`, loaded only when a view sets `@php($load_fullcalendar = true)` (or a module is enabled).

**Linting**: `.php_cs` (PHP-CS-Fixer, PSR2 + alpha-sorted imports) and `.prettierrc` exist but there's no npm/composer script wired to them — run the tools directly if needed.

## Architecture

**Multi-tenancy is manual, not a global Eloquent scope.** Every query that touches tenant data filters by `business_id` explicitly (typically `session('business.id')` or `auth()->user()->business_id`) inside controllers/Util classes — there is no automatic tenant-scoping trait. When adding a new query, you must add the `business_id` filter yourself. The same goes for ids that arrive in a form (contact_id, account ids, department_id, …): check them with `$util->assertBelongsToBusiness($business_id, ['contacts' => $id, ...])` from the base `Util` before saving. `tests/tools/tenancy_probe.php` (see its header) checks every `{id}` route of the listed modules against another business's records; add new modules to its `$map`.

**Location permissions** (a user limited to some business locations, e.g. a cashier with `location.1`) are enforced in two places, besides the lists filtering with `permitted_locations()`: route middleware `transaction.location:<param>` (`app/Http/Middleware/TransactionLocationAccess.php`; `<param>:payment` for a payment id, `<param>:transfer` for a stock transfer, reachable from either of its locations) refuses a transaction of another location reached by id, so add it to new routes that take a transaction id; and `Transaction::saving` refuses a new or changed `location_id` the logged-in user may not use (stock-transfer receipts and opening stock/balances are exempt). Nobody gives more than they have: a non-admin assigns or edits only roles whose permissions they hold (`Util::assertPermissionsWithinOwn`), grants only their own locations, and manages only users within their locations (`Util::coversUserLocations`).

**Framework upgrade notes (Laravel 9 → 13, December 2026)** — things that look odd but are deliberate:
- The app keeps the pre-Laravel-11 structure (`app/Http/Kernel.php`, `app/Console/Kernel.php`, `RouteServiceProvider`, full `config/` files); Laravel 13 still supports it, so don't half-migrate to `bootstrap/app.php`.
- `Form::`/`Html::` (~4,500 calls in Blade) come from `rdx/laravelcollective-html`, a maintained drop-in fork of the abandoned `laravelcollective/html` (same `Collective\Html` namespace).
- `nwidart/laravel-menus` lives in `packages/laravel-menus` (path repository in composer.json): upstream stopped at Laravel 9. Patch it there, not in `vendor/`.
- Carbon 3: `diffInDays()`/`diffInMinutes()` etc. return a **signed float**. Pass `true` for the old absolute value and cast with `(int)` where a whole number is meant. `Carbon::createFromTimestamp($ts)` is **UTC** unless given a zone: pass `date_default_timezone_get()` (the business's zone, set per request), as `Util::format_date()` and the `@format_date`/`@format_time`/`@format_datetime` directives do.
- Laravel 11+ ignores `float('col', total, places)`/`double` precision arguments; use `double('col')` or `decimal('col', total, places)` in new migrations.
- Passport 13 on the old `oauth_clients` schema: integer client ids (`Passport::$clientUuids = false` and `enablePasswordGrant()` in `AuthServiceProvider`), a `grant_types` column and hashed secrets (migration `2026_12_08_000003_upgrade_oauth_clients_for_passport_13`), and the private key must not be readable by others (`chmod 600 storage/oauth-private.key`). `tests/Feature/ApiAuthTest.php` covers both token paths.
- Removed with the upgrade (no Laravel 13 release, unused by the core app): `arcanedev/log-viewer`, `knox/pesapal`, `unicodeveloper/laravel-paystack`, `laravel/legacy-factories`. A Superadmin module that needs Pesapal/Paystack must bring a compatible package itself.

**Business logic lives in `app/Utils/*` service classes** (`BusinessUtil`, `ProductUtil`, `TransactionUtil`, `ContactUtil`, `CashRegisterUtil`, `TaxUtil`, `ModuleUtil`, `NotificationUtil`, `AccountTransactionUtil`, `RestaurantUtil`, `InstallUtil`), all extending a base `Util`. Controllers pull these in via constructor injection rather than calling Eloquent directly for anything non-trivial — follow that pattern for new business logic instead of putting it inline in a controller.

**Views**: Blade + AdminLTE 2 + Bootstrap 3, jQuery, DataTables (server-side processing), Select2 — no SPA framework (Vue was removed in December 2026; `resources/js/app.js` only loads `bootstrap.js`). Layouts, by purpose:
- `layouts.app` — the authenticated shell (sidebar + header), used by nearly every internal page.
- `layouts.auth2` — split-screen shell shared by login, password reset, and the business-registration wizard.
- `layouts.home` — the public landing page.
- `layouts.guest` — bare shell for public token-based pages (e.g. the customer-facing invoice view).

Two shared Blade components carry most of the UI: `components.widget` (the `.box` card wrapper used on almost every page) and `components.filters` (the collapsible filter panel used on ~35+ list pages). Changing either has app-wide reach.

The sidebar menu is generated by the `nwidart/laravel-menus` package via `Menu::render('admin-sidebar-menu', 'adminltecustom')`, rendered through the custom presenter in `app/Http/AdminlteCustomPresenter.php`. Its markup (`.sidebar-menu`, `li.treeview`, `.treeview-menu`, `data-widget="tree"`) is load-bearing for AdminLTE's own JS (`resources/plugins/AdminLTE/js/AdminLTE-app.js`) — don't restructure it without checking that JS.

**The POS screen** (`resources/views/sale_pos/create.blade.php` and its `sale_pos/partials/*`) is the most JS-fragile page in the app: cart rows are rendered client-side from `sale_pos/partials/product_row.blade.php` as an HTML template, and `public/js/pos.js` binds to dozens of specific element IDs for cart math, discounts, and checkout. Treat structural changes here as high-risk; prefer CSS-only changes and verify with an actual add-to-cart + checkout run, not just a visual check.

**Frontend design-system landmines** (relevant if you touch `resources/sass/`): a custom design layer lives in `resources/sass/_redesign.scss`, imported last from `resources/sass/app.scss` so it loads after `vendor.css` (AdminLTE + Bootstrap + the original theme's `resources/plugins/custom.css`) in `css.blade.php`. Three gotchas worth knowing before changing it further:
- The original theme's `resources/plugins/custom.css` carries **per-skin `!important` rules** (`.skin-blue-light .sidebar-menu > li.active > a { ... !important }`, repeated for ~12 skin classes) at higher specificity than a naive override, even one with `!important` of its own. Prefix competing selectors with `body[class*="skin-"]` to win outright — see the comments already in `_redesign.scss` for the pattern.
- Select2 initializes globally with no explicit width (`__select2($('.select2'))` in `public/js/app.js`), and its own width auto-detection is unreliable on first paint — `_redesign.scss` forces `.select2-container { width: 100% !important; }` with a short list of ID-based exceptions for the handful of selects that are intentionally narrower.
- Use `grid-template-columns: repeat(auto-fit, minmax(Npx, 1fr))` for any card grid under the authenticated layout, not a fixed `repeat(N, 1fr)` — the sidebar eats part of the viewport width, so a fixed column count overflows instead of wrapping at common laptop widths (it will look fine at both a phone width and a wide desktop and still break in between).

**Brand (Masar ERP)**: colours are tokens in `resources/sass/_modern.scss` (`--brand-*` orange from the logo, `--ink-*` charcoal, `--frame-*` for the sidebar, which is white in the light theme) and repainted for dark mode in `_dark.scss`; change a token rather than hard-coding a colour (charts read their palette from `Highcharts.setOptions` in `public/js/common.js` and `resources/js/bootstrap.js`). Buttons use `--brand-600` (#C84B16, 4.7:1 with white text); the logo orange #E56828 is `--brand-500`, for marks and charts only. Logo files are in `public/images/brand/` (web sizes; full-resolution cut-outs in `source/`); the favicon links live in `layouts/partials/css.blade.php`. The layer order in `app.scss` is redesign, polish, modern, craft (list toolbars, dashboard ledgers, statements), dark.

**Mobile app** (`mobile app/masar_erp`, Flutter; plan and API list in `mobile app/PLAN.md`): native screens for the daily flows, and every other portal page opened in a WebView through a one-time link (`POST api/v1/auth/web-link` → `/mobile/sso/{token}`, which signs the user in and hides the portal chrome via `session('in_mobile_app')`). The app's menu is the portal sidebar itself, serialized by `GET api/v1/me`. API routes for the app sit in the `api.context` group (`app/Http/Middleware/ApiBusinessContext.php`), which gives each token request the session the portal code reads, so endpoints that write (`POST pos/sales`, `sells/{id}/payments`, cash register) call the portal controllers themselves instead of copying their logic; keep it that way. Most modules have no screen of their own: `app/Api/Records/*` (areas listed in `Registry::AREAS`) describes each one (query, row, detail, form fields, actions, permissions, portal controller) and the app's `lib/features/records/` renders it; `app/Api/Reports/Reports.php` does the same for reports. Add a module there rather than writing a new Flutter screen. Motion: Lottie for one-shot moments, Rive for what follows app state (`lib/core/widgets/motion_art.dart`); the files in `assets/motion/` are generated by `tool/make_motion_assets.py`, so edit the script, and honour `reduceMotion()`. Tests: `tests/Feature/Api/`, `flutter analyze && flutter test` in the app, and `.github/workflows/mobile.yml`, which builds a trial APK (artifact `masar-erp-apk`) and runs `integration_test/` on an Android emulator against this portal.

**Prayer times and greeting**: `PrayerTimesUtil` calculates the times itself (no outside service; methods, cities and country defaults in `config/prayer.php`), from `business.common_settings['prayer']` or, unset, the business's time zone: on by default only in the countries listed there. `layouts/partials/day_clock.blade.php` + `public/js/prayer.js` show the clock, the next prayer and the adhan alert in both headers (per-device switch in localStorage); the app gets ten days from `GET api/v1/prayer-times` and schedules local notifications. `common_settings` is replaced on each settings save, so `BusinessController::prayerSettings()` carries the uploaded recording over.

**Uploads and backups**: the default `local` disk is `public/uploads` (served directly), so anything stored there must go through `Util::safeUploadName()` (extension allowlist in `constants.upload_allowed_extensions`). Backups use the private `backups` disk (`storage/app/backups`); never point `BACKUP_DISK` at `local`. Restore steps: `docs/BACKUP_RESTORE.md`.

**Testing**: `vendor/bin/phpunit` runs against a migrated MySQL database seeded with `db:seed` + `db:seed --class=DummyBusinessSeeder` (phpunit.xml points at `pos_testing`; build it with `php artisan pos:setup --test-db`). Feature tests use `tests/Feature/Concerns/UsesDemoBusiness.php` (logs in as admin of business 1, wraps each test in a rolled-back transaction, skips if the DB isn't seeded) and cover sales (`SaleTest`), purchases/returns/adjustments/transfers (`StockMovementTest`), journal entries and cross-business checks (`AccountingAndTenancyTest`), and `PagesSmokeTest`, which opens every page listed in `tests/Feature/fixtures/pages.txt` — add new pages there. Post payloads mirror what the real forms send; when a form changes, update the test payload. Two probes in `tests/tools/` run against a copy of a seeded database (see their headers): `permission_probe.php` calls every route as a user with no permissions (or `--role=<name>`) and lists what still opens, and `perf_probe.php` times every page in `pages.txt` and its DataTables data, with query counts and the most repeated query (N+1), `--slow` for the slowest SQL; measure with a large dataset, since the slow paths only show with thousands of sales. CI (`.github/workflows/laravel.yml`) runs the same suite against MySQL 8 plus the Playwright POS checkout in `tests/e2e/` on every push/PR to `main`.
