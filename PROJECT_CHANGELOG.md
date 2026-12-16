# OmniSeller Hub — Completion Changelog

All notable changes made during the completion mission are recorded here with commit/branch/evidence references. Historical Phase 0–7B/RC remediation history remains in `docs/IMPLEMENTATION-LOG.md` and git history.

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
