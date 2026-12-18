# OmniSeller Hub — Completion Changelog

All notable changes made during the completion mission are recorded here with commit/branch/evidence references. Historical Phase 0–7B/RC remediation history remains in `docs/IMPLEMENTATION-LOG.md` and git history.

## 2026-12-18 — Phases 8–10 (performance, UI, sale-ready packaging) + real WP admin ZIP verification

### Scope and commits (local `main`, not pushed)
- Phase 8 commits: `3685dd8` (perf assets), `4822284` (performance tests), `6c144b8` (performance docs); schema `1.13.0` adds composite indexes, removes unused font weight 500 and lazy-loads preview images; `docs/PERFORMANCE.md` records Before/After query numbers.
- Phase 9 commits: `c7adde8` (design tokens/dark mode/state components), `2223bb6` (accessible admin markup/handlers), `1abea17` (UI unit/integration/browser tests), `f8905a2` (UI review/screenshots); `docs/UI-REVIEW.md` + 12 before/after screenshots.
- Phase 10 commits: `c900559` GPLv2 license, `32374bf` textdomain/POT/version 1.15.0 metadata, `d14375a` hardened deterministic package builder + `.github/workflows/release.yml`, `1f88c15` README/CHANGELOG/user and developer guides, `bf00308` packaging tests, coverage docs and `PHASE-10-REPORT.md`.
- Follow-up (this session, local commits): documented and verified real WordPress admin ZIP installation + refreshed stale status/roadmap/test-matrix/changelog/decision docs and added `THINKTANK.md`. No Push/Tag/Release/Deploy/live send/production data change.

### Verification executed (local disposable `runtime/ci-repro`, PHP 8.5.13 / WP 7.2 / WC 11.3.2)
- `bash bin/lint.sh`: PASS 20/20; PHPStan level 5 (PHP 8.0 target): 0 errors; PHP 8.0 parser: 81 files, 0 errors; `php bin/build-pot.php --check`: 52 strings up to date.
- PHPUnit unit: 42 tests / 523 assertions PASS; legacy unit: 5 files / 95 checks, 0 failures; PHPUnit integration: 31 tests / 403 assertions PASS.
- WP-CLI integration: 30 suites / 600 checks / 0 failures PASS (run twice: before and after installing from the ZIP).
- Browser Chromium/CDP: 56/56 PASS (+1 conditional skip: catalog <2 pages), 0 console errors, 0 network failures (also re-run on package installed from ZIP).
- Build: `bash bin/build-plugin.sh` -> `build/omniseller-hub-1.15.0.zip` (30 runtime files, 347,041 bytes, SHA-256 `a92f3d30bd111d887b166bbc2954652e1d248b256876f411bab41d30da2edfe9`), includes LICENSE + POT, excludes tests/docs/vendor/dist/build/*.md/artifacts; historical `dist/` untouched.
- Real WP admin install: deactivated/moved aside plugin on disposable site, logged in via Chromium/CDP, opened `plugin-install.php?tab=upload`, selected the ZIP, WordPress displayed "Plugin installed successfully.", clicked "Activate Plugin" -> "Plugin activated.", all 30 installed files matched ZIP SHA-256 with no extra/missing files, active 1.15.0 / DB 1.13.0 / 21 tables / 4 templates / 3 channels, pricing page rendered without PHP errors and existing audit data preserved.
- `composer check` as a single command was unavailable locally (no `composer` binary in Termux); equivalent individual commands above all passed. GitHub Actions / release workflow NOT TESTED after Phase 10 (no push/tag/release).
- Remaining external gates unchanged: Staging/Production install with backup and third-party plugins, live Telegram/Bale, real SMTP, real checkout/payment, min PHP/WP/WC runtime matrix, real-host cron/Action Scheduler, independent security review, full WCAG AA/non-Chromium browsers, 10k benchmark, real legacy upgrade fixtures, HPOS↔legacy migration, sales-report accounting sign-off, full i18n (`.po/.mo` + remaining historical strings).

### Documentation
- Added `THINKTANK.md` (six-role review + final verdict); refreshed `PHASE-10-REPORT.md`, `omniseller-hub/docs/TEST_COVERAGE.md`, `TESTING.md`, `KNOWN_LIMITATIONS.md`, `docs/PROJECT-STATUS.md`, `docs/PROJECT-ROADMAP.md`, `PROJECT_COMPLETION_STATUS.md`, `PROJECT_TEST_MATRIX.md`, `PROJECT_BACKLOG.md`, `PROJECT_DECISIONS.md` and this changelog.

## 2026-12-16 — Session 1 start

- Verified repository state and GitHub remote branch `remediation/rc-audit-2026-12-15` at `329b702622129b3f955536429f5c6cb65e7753b1`; code commit `aa524475c0436f7f21b4d3c4aee3ad6bb6dfd56c`.
- Confirmed GitHub Actions run `49640827428` on `329b702` succeeded for all 3 jobs.
- Created dedicated completion branch `completion/production-readiness-2026-12-16`.
- Added persistent control files: `PROJECT_COMPLETION_STATUS.md`, `PROJECT_BACKLOG.md`, `PROJECT_TEST_MATRIX.md`, `PROJECT_DECISIONS.md`, `PROJECT_CHANGELOG.md`.
- Started full independent repository audit; no code changes yet in this session.

## 2026-12-16 — Session 2: audit fixes, verification, packaging

### Code hardening (`omniseller-hub/omniseller-hub.php`, `includes/class-osh-campaigns.php`)
- CM-01 High: Added `validatePriceCategory()`; invalid/nonexistent/negative/wrong-taxonomy categories are rejected instead of falling back to the full catalog across pricing preview/apply, `collectPriceTargets`, group currency, campaign save, channel price rules and automation rules.
- CM-02 Medium: Added `parseFiniteNumber()` and `parseCurrencyRates()`; reject non-numeric/non-finite/out-of-range currency rates and margins/amounts before storing options or previews (also consistent across `convertCurrency`, `groupCurrency`, `applyPricing`, rules/campaigns).
- CM-03 Medium: Hardened `saveCampaign()` (Woo active, existing edited row, valid category, strict `parseCampaignVariations()` parent ownership, checked DB writes, audit variation count); `OSH_Campaigns::validate()` rejects non-finite discount amounts.
- CM-04 Medium: Added Dashboard “تنظیمات عمومی” panel and `saveGeneral()` handler/nonce/audit for the existing `osh_delete_data_on_uninstall` option with explicit irreversible warning.
- CM-05 Medium: Hardened `csvSafeCell()` for leading tab/CR/LF and formula prefixes after leading whitespace/control/Unicode spaces/BOM, preserving normal values.
- CM-06 Low: Removed conflicting `Cache-Control: private, max-age=600` override so legacy Torob responses consistently send `no-store, max-age=0`.
- CM-07 Low: Dashboard 7-day audit chart cutoff/buckets now use WP-time `wp_date()` timestamps via prepared query instead of DB `NOW()`.
- CM-08 Low: Removed undefined `$editing->category_id` reference in group-currency category select.
- CM-09 Medium: Hardened channel price-rule and automation-rule save/delete/toggle handlers (finite amount/threshold, category/product existence, nonempty name, verified inserts/deletes/affected rows, no false audit).
- CM-10 Low: Formatting/brace/indentation cleanup in `init`, `publishTelegram`, `applyPricing`, `undoPricing`, campaign templates.
- CM-13 Medium (adversarial review): `saveCampaign()` rejects nonexistent/non-positive product IDs before writes; `parseCampaignVariations()` dedupes repeated pairs to prevent partial saves on the unique key; `applyPriceBatch()` validates finite amount as defense in depth.
- CM-14 Low (adversarial review): `saveMarketRate`, `saveProductMarket` and `deleteCampaignHandler` now check DB write/delete results before auditing or reporting success.
- CM-15 Low (browser smoke rerun): page-pricing catalog query now orders deterministically by `ID DESC`, preventing unstable page boundaries and off-page selection inconsistency when product timestamps tie.

### Tests and tooling
- Added `omniseller-hub/tests/integration/test-completion.php` (57 checks: category/currency/campaign validation, CSV, dashboard settings UI, real handler POST flows, dashboard source assertions).
- Added `osh_capture_redirect()` and `osh_post()` helpers to `tests/integration/bootstrap.php` to test admin-post handlers despite `exit` redirects.
- Extended `test-remediation-torob.php` with all-status `Cache-Control: no-store, max-age=0` assertion.
- Added `OSH_EXPECT_LEGACY_ORDERS=1` support to `test-orders.php`, `test-phase2.php`, `test-phase7b.php` and documented HPOS-disabled workflow; default CI assertions remain HPOS-enabled.
- Fixed local browser smoke login wait race in `cdp-smoke.mjs` (waiter registered before click).
- Added `completion` suite to default `run-integration.sh` list.

### Verification executed (local disposable `runtime/ci-repro`)
- PHP lint all files PASS; JS syntax PASS; unit 107/107 PASS.
- Integration HPOS enabled: 23 suites / 440 checks PASS, 0 failures.
- Integration HPOS disabled/Legacy: 23 suites / 440 checks PASS, 0 failures.
- Browser Chromium/CDP: 33/33 PASS, 0 skipped/console/network errors.
- Packaging: `dist/omniseller-hub-1.9.0.zip` built (38 runtime files, excludes tests).
- Clean install from zip: active 1.9.0, 18 tables, 3 channels, activation 22/22 + upgrade 11/11 + completion 57/57 PASS.
- Disposable destructive uninstall rehearsal (opt-in): 0 plugin tables/options/transients/AS actions remained; backup restore recovered 18 tables, 8 options/transients and 1487 audit rows.

### Documentation
- Updated `PROJECT_BACKLOG.md`, `PROJECT_COMPLETION_STATUS.md`, `PROJECT_TEST_MATRIX.md`, `PROJECT_DECISIONS.md`, `PROJECT_CHANGELOG.md`.
- Updated plugin docs: `omniseller-hub/docs/KNOWN_LIMITATIONS.md`, `TESTING.md`, `TEST_COVERAGE.md`; added `docs/COMPLETION-REPORT-2026-12-16.md`.
- Pushed completion branch `completion/production-readiness-2026-12-16` to `origin`; code/package commit `b58e87f79bb14874b45627cdc3e7c623671a8341`. GitHub Actions run `49676777655` PASS all 3 jobs (PHP 8.1/8.3 lint+unit; WordPress integration + Chromium browser).
- Final HEAD `461257ead70f7263628eb783f44c32f2895c8df5` pushed; GitHub Actions run `49677417537` PASS all 3 jobs. Direct raw download link published in owner summary.

## 2026-12-16 — Session 3: retired channel fully removed + Bale complete

### Branch and scope
- Created dedicated branch `feature/torob-removal-bale-support` from `0418209c0d6a69eb3d81c7835ce2845af6d05495` (history preserved; no rewrite/force push).
- Owner instruction supersedes ADR-010 gating: remove the retired marketplace channel completely and make Telegram + Bale the only supported messaging channels.
- Added ADR-011; marked ADR-010 superseded in part; added decisions D-016/D-017/D-018.

### Plugin changes
- `includes/class-osh-connectors.php`: removed the retired connector; added shared `OSH_Messaging_Connector` (publish, edit, verification, redaction, HTTP classification) and `OSH_Bale_Connector` (`https://tapi.bale.ai`, own token storage/verification option); registry now WooCommerce/Telegram/Bale.
- `omniseller-hub.php`:
  - Removed endpoint hook, legacy feed methods, admin page, submenu, menu icon, dashboard readiness row, feed-key generation, feed transients and all retired channel options from selects/allowlists/labels.
  - Added Bale save/test/preview/publish admin-post actions and a shared `messagingPanel()` rendering identical Telegram/Bale connection, test and preview forms.
  - Added `channelToken()`, `channelCaption($product,$channel)`, channel-parameterized save/test/preview/publish helpers, per-messenger sync queueing and cancellation.
  - Added `purgeRetiredChannelData()`: deletes retired channel row, price/automation rules and feed options/transients, sanitizes campaign channel lists; preserves channel prices, allocations, states, jobs and audit.
- `includes/class-osh-upgrades.php`: `VERSION = 1.10.0`; added `1.10.0 => removeRetiredChannel` migration that re-runs install/seed and verifies retired channel is absent while Bale exists.
- `uninstall.php`: removed retired feed options; added `osh_bale_verification`.
- Plugin header/`OSH_VERSION`/readme stable tag = `1.10.0`; description/features now state complete Telegram + Bale support.

### Tests and tooling
- Deleted `test-remediation-torob.php`; added `test-bale.php` (29 checks: registry/label, encrypted settings, `getMe`/`getChat`/`getChatMember` proof, honest unsupported-member fallback, fingerprint invalidation, publish to Bale host, Bale-only state, independent Bale price, edit/sync, dedupe, config purge, channels page render/no retired label).
- Updated `test-activation.php` (3 seeded channels, retired absent, Bale registered), `test-phase4.php` (Bale registered with identical capabilities; retired unregistered), `test-phase7a.php` (Bale fixture; version assertion uses `OSH_VERSION`), `test-allocations.php`, `test-uninstall.php`, `test-security.php` (follow delegated guard).
- `run-integration.sh`: replaced `remediation-torob` with `bale`; 23 suites / 457 checks.
- Updated `docs/ARCHITECTURE.md`, `KNOWN_LIMITATIONS.md`, `TEST_COVERAGE.md`, `TESTING.md`, `QA_REPORT.md`, `SECURITY_AUDIT.md`, `BALE-FEASIBILITY.md`, `readme.txt`; shipped docs contain no retired-channel mentions.

### Verification executed (local disposable `runtime/ci-repro`)
- PHP lint all files PASS; JS/Node syntax PASS; unit 107/107 PASS.
- Integration HPOS enabled: 23 suites / 457 checks PASS, 0 failures.
- Integration HPOS disabled/Legacy (`OSH_EXPECT_LEGACY_ORDERS=1`): 23 suites / 457 checks PASS, 0 failures; HPOS restored afterwards.
- Chromium/CDP 1.10.0: 30/30 executed checks PASS, 1 conditional skip (catalog <2 pages on 6-product demo), 0 console/network errors.
- Clean install from `dist/omniseller-hub-1.10.0.zip` (38 files): active 1.10.0, 18 tables, channels `woocommerce,telegram,bale`, db 1.10.0; activation/upgrade/bale/security/uninstall suites PASS.
- Admin menu introspection: 11 OmniSeller items, no retired channel entry.
- Artifact: `dist/omniseller-hub-1.10.0.zip`, 365,420 bytes, SHA-256 `c6b2e120be5c7df85d51acff568f8a91d388c37b242db3cb1c08b50b8f999a33`.

### Documentation/control files
- Updated `PROJECT_COMPLETION_STATUS.md`, `PROJECT_BACKLOG.md`, `PROJECT_TEST_MATRIX.md`, `PROJECT_DECISIONS.md`, this changelog, ADR-010/ADR-011.

### Publish
- Pushed branch `feature/torob-removal-bale-support`; code commit `783bc4058cb333c58f1565b2dc47c8b0d4ef1af4`.
- GitHub Actions run `49693251765` PASS all 3 jobs (PHP 8.1/8.3 lint+unit; WordPress integration + Chromium browser).

## 2026-12-16 — Session 4: publication templates, source attribution and 1.11.0

### Code
- Added `includes/class-osh-templates.php`: `osh_templates` schema, four system templates (standard/new/sale/short), allowlisted product-variable renderer, empty-line removal, unknown-token blocking, caption (1024) vs text (4096) fitting with explicit errors, CRUD/copy/activate/default/restore/delete guards, per-channel defaults and per-product template/caption overrides.
- Added `includes/class-osh-tracking.php`: exact product link with UTM + `osh_channel`/`osh_product`/optional `osh_campaign`, first-party session/30-day HttpOnly cookie capture, order meta `_osh_order_source`/`_osh_campaign_id`, no overwrite and no IP/user-agent storage.
- Wired classic checkout and Store API attribution (`woocommerce_checkout_order_processed`, `woocommerce_store_api_checkout_update_order_meta`, `woocommerce_store_api_checkout_order_processed`), including a `save_meta_data()` persistence step.
- Added admin templates page and guarded save/delete/duplicate/default/restore/CTA handlers; channels panel now offers per-send/per-product template choice, editable final text, readiness checklist, image/length preview and out-of-stock policy.
- Added publish readiness (`canPublish`): published/visible product, valid direct link, channel price, stock, deletion/private/draft and rendered template; connector publish/sync fail explicitly instead of sending.
- Added `unpublish_product` capability/queue path, product-deletion remote removal and unknown-state handling; campaign apply/end now queue channel sync.
- Channel-state fingerprint includes channel, channel price, template and caption; automatic sync re-renders the template (explicit `useStoredCaption=false`) so a frozen manual caption cannot keep a stale price/stock.
- `salesReport()` aggregates attributed orders by source/currency; reports UI adds Telegram/Bale/website/unknown rows and states that clicks are not measured.
- `1.11.0` migration `publishTemplates()` verifies the templates table, columns, system defaults and per-channel defaults; uninstall removes templates table, template options, `_osh_%` product meta and HPOS order meta.

### Tests
- Added `test-templates.php` (36 checks) and `test-tracking.php` (25 checks); updated `test-bale.php` (30), `test-phase2/3/4/7a/7b`, `test-queue.php`, `test-remediation-misc.php` and the integration runner (25 suites).
- Browser smoke adds templates page, channel readiness/template controls, source-report row and first-party cookie capture checks.
- Verification found and fixed two defects before release: (T-06) the landing `capture` hook and the campaign catch-up schedule were registered from `OSH_Plugin::init()` (init priority 20), so an `init` priority 5/10 callback could never fire and source cookies were never set; both are now registered at plugin load and `test-tracking.php` asserts the file-scope registration. (T-07) the per-source sales section was hidden when the range had no eligible orders; it now always renders with an explicit empty state.
- Published-message tests now set a real channel price before enqueue/publish, matching the new readiness gate.

### Verification executed (local disposable `runtime/ci-repro`)
- PHP lint all files PASS; JS/Node syntax PASS; unit 107/107 PASS.
- Integration HPOS enabled and HPOS disabled/Legacy: 25 suites / 519 checks PASS, 0 failures.
- Chromium/CDP 1.11.0: 38/38 executed PASS, 1 conditional skip, no PHP/console/network errors.
- Fresh install from `dist/omniseller-hub-1.11.0.zip` on a dropped-schema disposable site: 19 tables, 4 system templates, per-channel defaults 1/1, db 1.11.0; lifecycle suites 155/155.
- Uninstall rehearsal: default policy kept data; opt-in deletion removed 19 tables, all plugin options/transients, `_osh_%` meta and 455 AS actions; mysqldump restore recovered the full site.
- Pushed `feature/torob-removal-bale-support` (`dad3c16`); GitHub Actions run `49727386267` PASS on all 3 jobs.
- QA smoke on the «فروشگاه جنگل» clone (`runtime/osh-1319`, 150 test products): in-place migration to 1.11.0, browser suite 41/41 with no skips, real-data renders 428–528 chars, readiness blocks out-of-stock/missing-price/draft. The production store was not touched.

### Documentation/control files
- Updated `readme.txt`, `docs/ARCHITECTURE.md`, `docs/TEST_COVERAGE.md`, `docs/TESTING.md`, `docs/KNOWN_LIMITATIONS.md`, `PROJECT_COMPLETION_STATUS.md`, `PROJECT_BACKLOG.md`, `PROJECT_TEST_MATRIX.md`, `PROJECT_DECISIONS.md` and this changelog.

## 2026-12-16 — Session 5: owner-requested UX simplification

### Navigation and layout
- Visible admin menu reduced to six sections: خانه، محصولات، سفارش‌ها، کانال‌ها، گزارش‌ها، تنظیمات. Related legacy pages stay routable and render as sub-tabs (`navGroups()`, `osh-subtabs`).
- Home rebuilt: four key stats, alerts only when count > 0 (max 3), setup checklist, three quick actions. Removed health ring, 7-day chart, recent-audit list, duplicate links and capability matrix / BLOCKED channel rows.
- Added `pageSettings()` hosting store status, links to automation/sync/guide and the uninstall data opt-in form (`osh_save_general` redirects back to settings).

### Removed market pricing and currency conversion
- Removed market/currency UI, `admin_post` registrations and handlers/methods (`latestRate`, `previousRate`, `marketChangeFor`, `marketSuggestions`, `parseCurrencyRates`, `convertCurrency`, `collectPriceTargets`, `groupCurrency`, `applyCurrencyBatch`, `saveMarketRate`, `saveProductMarket`, `applyMarketPriceHandler`, `applyMarketSuggestion`).
- Removed now-unused `OSH_Pricing::convert`, `marketChange`, `suggestPrice`, `DEFAULT_RATES` and their unit checks. Legacy `market_rates` / `product_market` tables remain for upgrade safety and are still removed by uninstall cleanup.

### Simplification and bug fixes
- Single bulk pricing form; selected products override the category. `applyPricing()` apply phase now requires a fresh matching preview signature (10-minute transient per user).
- Product pickers list the full catalog (`limit => -1`) with `data-osh-filter-select` search boxes; catalog table remains paginated (20/page).
- Campaign form converted to a three-step wizard (name/discount, products/channels, dates/options/preview via fieldsets, `admin.js`).
- Advanced tools collapsed in `<details class="osh-advanced">` on inventory, pricing channel rules, orders manual form, templates tokens, automation help, sync diagnostics and channel setup steps; step-by-step Telegram/Bale connection guide added.
- Reports split into three tabs (sales/source, campaigns/notifications, price/CSV). History channel filter limited to woocommerce/telegram/bale.
- Inventory mismatch queries only compare `wp_osh_inventory` rows with existing `_stock` postmeta (both dashboard and sync).
- Persianized audit actions, job statuses, batch statuses and channel labels via `channelLabel()`, `auditLabel()`, `jobStatusLabel()`, `batchStatusLabel()`, `jobActionLabel()`, `batchTypeLabel()`; removed visible `Workspace`, `Variation`, `Correlation`, `Batch`, `Job`, `BLOCKED`, `Action Scheduler`, `message id`, `wp_mail` and raw channel keys.
- Added CSS for sub-tabs, tabs, `<details>`, wizard steps and small buttons.

### Tests and verification (local working tree, uncommitted)
- Unit: 5 files / 95 checks PASS.
- Integration HPOS enabled: 25 suites / 506 checks PASS, 0 failures (disposable `runtime/ci-repro`).
- Integration HPOS disabled/Legacy (`OSH_EXPECT_LEGACY_ORDERS=1`): 25 suites / 506 checks PASS, 0 failures.
- Browser Chromium/CDP on QA clone «فروشگاه جنگل» (`runtime/osh-1319`, `http://127.0.0.1:8098`): 47/47 PASS, 0 skipped, consoleErrors `[]`, networkFailures `[]`.
- Rendered all 13 admin slugs with admin cookies: all HTTP 200, no PHP warnings/notices, no remaining English UI jargon in visible main content.
- Updated suites: `test-completion.php`, `test-phase1.php`, `test-phase6.php`, `test-remediation-queries.php`, `test-pricing.php`, `tests/browser/cdp-smoke.mjs`.
- Packaging rebuilt with owner authorization: `dist/omniseller-hub-1.11.0.zip` (380,223 bytes, 40 files, SHA-256 `127467d7fe32657db17e8869096932056d8530e0697d527c240b8d59942e4294`); `unzip -t` clean, 40 files, tests excluded; copy saved at `~/storage/downloads/omniseller-hub-1.11.0.zip`. Commit/push to GitHub performed with this session.

- Pushed `feature/torob-removal-bale-support` commit `0241d81`; GitHub Actions run `49771744436` PASS all 3 jobs (PHP 8.1/8.3 lint+unit; WordPress integration and Chromium browser).

## 2026-12-17 — Session 6: product photo/video management and Telegram publish fix

### Root cause
- Owner-reported failed Telegram publish (QA job #30, product 629 «آموزش ویدیویی — دیجیتال») returned `HTTP 400 {"ok":false,"error_code":400,"description":"Bad Request: wrong type of the web page content"}` because the featured image attachment 628 is an SVG (`image/svg+xml`) that was sent to `sendPhoto`. Telegram/Bale only accept raster JPG/PNG/WebP photos.
- Review also found: HTTP 200 with `ok:false` or invalid JSON could be treated as success; sync only handled text/photo and could hide a changed photo behind a caption edit; no UI existed to change/remove product media.

### Code
- Added `includes/class-osh-media.php` (single source of truth): mode priority video > valid raster photo > text; raster MIME whitelist; explicit video extension→MIME map; direct video URL validation (no page links, no userinfo); video header sniffing and photo `getimagesize` validation for uploads; upload size limits (10MB photo, 50MB video); media-library upload handler; media warnings; per-channel remote media identity meta (`_osh_remote_media_<channel>`).
- `OSH_Templates`: mode/limit and media warnings now come from resolved media (1024 caption for photo/video, 4096 text).
- `OSH_Channel_State`: `video` added to allowed remote kinds; fingerprint includes media identity.
- `OSH_Messaging_Connector`: publish uses `sendVideo`/`sendPhoto`/`sendMessage`; definitive media rejection (400/413/415/422) falls back once to plain text; ambiguous outcomes never fallback; HTTP 200 `ok:false`/non-JSON is failure; sync uses `editMessageCaption` for photo/video and refuses caption edits when local mode/media identity differs from the published message (`retryable=false`, `media_changed=true`), keeping published state/drift visible.
- `processJob`: forgets remote media identity on unpublish; failed `sync_product` for a published message keeps `published` + error/fingerprint so drift remains visible.
- Admin product workspace: new «عکس و ویدیوی محصول» panel with photo/video preview, upload inputs, media-library pickers (`wp.media`), direct video URL, explicit remove checkboxes and guidance; media panel lists published channels when applicable. Handler `saveProductMedia()` (`admin_post_osh_save_product_media`) with capability+nonce guard, `upload_files` check for uploads, atomic apply (validation failure changes nothing and deletes fresh uploads), audit `product_media_saved`/`product_media_rejected`, and sync queueing.
- Readiness, channel/template previews and channel-state drift labels now show resolved media mode, video preview and media warnings. Added CSS for media panel/video preview.
- Added `tests/integration/test-media.php` (38 checks) and `media` to `tests/run-integration.sh` (26 suites); browser smoke adds product-workspace media panel checks (50 executed checks on QA).
- Fixed a browser-smoke-discovered UX gap: published-media change guidance is now always visible in the product panel (not only when the product already has published states).

### Verification executed (local disposable `runtime/ci-repro` + QA clone)
- PHP lint all files (51 files) PASS; JS/Node syntax PASS; unit 5 files / 95 checks PASS.
- Integration HPOS enabled: 26 suites / 544 checks PASS, 0 failures (`osh-media-full2.log`).
- Integration HPOS disabled/Legacy (`OSH_EXPECT_LEGACY_ORDERS=1`): 26 suites / 544 checks PASS, 0 failures (`osh-media-legacy2.log`); HPOS restored.
- Browser Chromium/CDP on QA clone «فروشگاه جنگل» (`runtime/osh-1319`, `http://127.0.0.1:8098`): 50/50 checks PASS, skipped [], consoleErrors [], networkFailures [] (`browser-media3.log`).
- Rebuilt `dist/omniseller-hub-1.11.0.zip` (owner-authorized): 41 files/entries (36 runtime files + folders; tests excluded), 392,890 bytes, SHA-256 `e8ed5b8b268d2ac917e68ab59238fac98a897f4c0fda3cb866b246e29d86605e`; `unzip -t` clean; copied to `/storage/emulated/0/Download/omniseller-hub-1.11.0.zip`.
- Plugin reinstalled on QA clone; production store untouched; no live Telegram/Bale send performed (HTTP mocks only).

### Documentation/control files
- Updated `readme.txt`, root `README.md`, `docs/ARCHITECTURE.md`, `docs/TEST_COVERAGE.md`, `docs/TESTING.md`, `docs/KNOWN_LIMITATIONS.md`, added `docs/MEDIA-MANAGEMENT-2026-12-17.md`, and updated `PROJECT_TEST_MATRIX.md`, `PROJECT_COMPLETION_STATUS.md`, `PROJECT_DECISIONS.md`, `PROJECT_BACKLOG.md`.

### Publish
- Pushed `feature/torob-removal-bale-support` commit `d27f88d`; GitHub Actions run `49952321974` PASS all 3 jobs (Lint and unit PHP 8.1/8.3; WordPress integration and Chromium browser).
