# OmniSeller Hub — Test Matrix

Last updated: 2026-12-18 (plugin 1.15.0 — Phase 10 packaging + real WordPress admin ZIP install verification)

## Current verified baseline — 2026-12-18 / plugin 1.15.0

| Layer | Tooling | Result | Evidence / notes |
|---|---|---|---|
| Lint | `bash bin/lint.sh` | **PASS — 20/20** | PHP syntax, JS/MJS syntax and focused PHPCS rules |
| Static analysis | PHPStan level 5 (PHP target 8.0) | **PASS — 0 errors** | Termux turbo extension warning is environmental only |
| PHP 8.0 syntax parser | `vendor/bin/php-parse --version=8.0` | **PASS — 81 files, 0 errors** | Plugin/tests PHP files |
| POT | `php bin/build-pot.php --check` | **PASS — 52 strings, up to date** | Domain `omniseller-hub`; partial i18n limitation documented |
| PHPUnit unit | `vendor/bin/phpunit --configuration phpunit.xml.dist` | **PASS — 42 tests, 523 assertions** | Includes `PackagingAndReleaseTest` |
| Legacy unit | `bash bin/run-legacy-unit-tests.sh` | **PASS — 5 files, 95 checks, 0 failures** | Release/pricing/automation/reports/utils |
| PHPUnit integration | `vendor/bin/phpunit --configuration phpunit-integration.xml.dist` | **PASS — 31 tests, 403 assertions** | PHP 8.5.13 / WP 7.2 / WC 11.3.2 / `osh_phpunit_test` |
| WP-CLI integration | `run-integration.sh` | **PASS — 30 suites, 600 checks, 0 failures** | Run on `runtime/ci-repro` (HPOS enabled), then re-run on the package installed from the ZIP |
| Browser Chromium/CDP | `cdp-smoke.mjs` | **PASS — 56/56** (+1 conditional skip) | 0 console errors, 0 network failures; re-run on installed ZIP |
| Build package | `bash bin/build-plugin.sh` | **PASS** | `build/omniseller-hub-1.15.0.zip`: 30 files, 347,041 bytes, SHA-256 `a92f3d30bd111d887b166bbc2954652e1d248b256876f411bab41d30da2edfe9`; deterministic, LICENSE + POT required, dev/docs/tests excluded |
| Real WP admin ZIP install | Chromium/CDP `plugin-install.php?tab=upload` on `runtime/ci-repro` | **PASS** | Uploaded `omniseller-hub-1.15.0.zip`, installed + activated via UI, 30 installed files SHA-256-identical to ZIP, active 1.15.0 / DB 1.13.0, 21 tables, 4 templates, 3 channels, 0 console/network errors |
| QA clone «فروشگاه جنگل» upgrade | WP-CLI local ZIP install on `runtime/osh-1319` (`/wp`, DB `osh_qa_1319`, URL `http://127.0.0.1:8098`) | **PASS** | DB dump + old plugin folder backed up before upgrade; 1.11.1/DB 1.11.0 -> 1.15.0/DB 1.13.0, `upgrade_failure=false`, 21 tables, 4 templates, channels `bale,telegram,woocommerce`, 120 published products and audit history preserved; 30 installed files SHA-256-identical to ZIP; browser smoke 59/59 PASS, 0 console/network errors. Production store `wordpress/` untouched |
| GitHub Actions / release workflow | `.github/workflows/tests.yml`, `release.yml` | **NOT TESTED after Phase 10** | No push/tag/release performed; release workflow structure covered by unit test only |
| External/production gates | live Telegram/Bale, SMTP, checkout, host cron, min versions, independent pentest, non-Chromium/a11y, 10k benchmark, real legacy fixtures, HPOS↔legacy migration, production uninstall | **BLOCKED / NOT TESTED** | Documented in `PHASE-10-REPORT.md` and `KNOWN_LIMITATIONS.md`; same as current release gates |

The historical matrix below is retained as a 2026-12-16/17 session ledger (plugins 1.9.0–1.11.0) and must not be read as current version status.

## Historical matrix — sessions through 2026-12-17 (plugins 1.9.0–1.11.0)

Last updated then: 2026-12-17 (session 6 — product photo/video management, Telegram SVG publish fix, plugin 1.11.0)

## Environments

| Env | Purpose | Safety | Notes |
|---|---|---|---|
| `runtime/ci-repro` (DB `osh_ci_repro`) | Local WordPress integration/browser/package/uninstall rehearsal | Disposable/test-writable | WP 7.2, WC 11.3.2, PHP 8.5.13, MariaDB 13.1.2. HPOS enabled for default runs; temporarily disabled for legacy run then restored. Never production. |
| GitHub Actions ubuntu-latest | CI unit + integration + Chromium CDP | Hosted disposable MySQL/WordPress | `.github/workflows/tests.yml`: PHP 8.1 & 8.3 lint/unit; PHP 8.3 integration + browser. |
| Production store `wordpress/` (DB `woo100`) | Owner live store | DO NOT TOUCH without explicit authorization | Untouched. |
| QA clone `runtime/osh-1319` | Older QA clone | DO NOT TOUCH | Untouched. |

## Baseline executed evidence (prior remediation)

- PHP lint: 44 files PASS.
- Unit tests: 5 files / 107 checks PASS.
- Integration tests: 22 suites / 382 checks PASS (HPOS enabled).
- GitHub Actions run `49640827428` on `329b702` = success all 3 jobs.

## Completion test layers and status

| Layer | Tooling | Status | Evidence / notes |
|---|---|---|---|
| 1. Syntax/static analysis | `php -l`, `node --check`, source scans | **PASS** | All plugin/test PHP files lint clean; `admin.js`/`cdp-smoke.mjs` syntax clean; extended security/source assertions pass. |
| 2. Unit tests | `tests/test-*.php` | **PASS** | 5 files / 107 checks: automation 7, pricing 51, release 5, reports 29, utils 15. |
| 3. Integration tests | WP-CLI `run-integration.sh` | **PASS** | 25 suites / 519 checks, 0 failures on disposable DB (HPOS enabled). Includes `templates` 36, `tracking` 25, `bale` 30, `completion` 57 and remediation suites. |
| 4. Security tests | `test-security.php` + handler/completion tests + source review | **PASS (self-review)** | Guard/nonce/capability checks 15/15 (delegated channel helpers followed one hop); real handler validation tests in completion; static scans. Independent pentest NOT TESTED. |
| 5. Regression tests | `test-bale.php`, `test-completion.php`, `test-remediation-misc.php` | **PASS** | Bale publish/edit/verification/purge and every CM issue have automated regression assertions; CM-11 verified via browser suite; CM-10 via lint. |
| 6. DB/migration tests | `test-activation.php`, `test-upgrade.php`, clean zip install | **PASS (simulated/clean)** | Activation 24/24, upgrade 11/11 incl. checkpoint 1.6.0 simulation, 1.10.0 cleanup and 1.11.0 templates/defaults; clean zip install recreated 19 tables/3 channels at db 1.11.0. Real legacy fixtures NOT TESTED. |
| 7. Failure recovery | `test-remediation.php`, `test-queue.php`, flash/retry tests | **PASS** | Campaign apply/end fault resume, queue 429 retry/dead-letter/no duplicate. |
| 8. Concurrency/idempotency | disposable integration suites | **PASS (covered cases)** | Advisory lock/journal, atomic batch/job claims, idempotency tests pass; real multi-process/host benchmark NOT TESTED. |
| 9. Browser/admin workflow | `tests/browser/cdp-smoke.mjs` (Chromium/CDP) | **PASS (local)** | 38/38 executed checks PASS, 1 conditional skip where the demo catalog has fewer than two pages, 0 console/network errors against `ci-repro` 1.11.0 (templates page, channel readiness, source report, first-party cookie, admin pages, RTL, mobile, fonts, AJAX, truthful wording, no CSS leak). |
| 10. Accessibility/usability | browser/static review | **PARTIAL** | Chromium desktop 1280×900 + mobile 390×844 overflow/RTL/labels checked; screen-reader/keyboard and non-Chromium browsers NOT TESTED. |
| 11. Compatibility matrix | HPOS on/off; PHP/WP/WC versions | **PASS (HPOS both modes) / NOT TESTED (lower bounds)** | HPOS enabled: 25/519 PASS. HPOS disabled/Legacy (`OSH_EXPECT_LEGACY_ORDERS=1`): 25/519 PASS (including orders/phase2/phase7b sales report). Min WP 6.0/WC 8.0/PHP 8.0 NOT TESTED. |
| 12. Performance/load | benchmark | **NOT TESTED** | Query bounds/pagination verified; 10k products/orders, refund/audit cost and Audit composite-index benchmark not run. |
| 12b. Adversarial diff/self-review | Manual source review + regression tests | **PASS (internal)** | Reviewed full completion diff and admin handlers; found/fixed CM-13 (campaign product existence/dedupe, direct batch finite guard), CM-14 (market/campaign write-result guards) and CM-15 (deterministic catalog pagination); tests extended to 57 checks. Independent pentest remains NOT TESTED. |
| 13. Packaging/install | zip build + clean install | **PASS** | `dist/omniseller-hub-1.11.0.zip` (40 files, 386,996 bytes, SHA-256 `a70cc63…`, excludes tests). Dropped all 19 plugin tables/options/meta to simulate a fresh site, installed from the ZIP: active 1.11.0, 19 tables, 4 system templates, defaults 1/1, channels `woocommerce,telegram,bale`, db 1.11.0, no upgrade failure; activation/upgrade/bale/templates/tracking/security/uninstall suites 155/155 PASS. |
| 14. Upgrade/rollback/backup/restore | disposable DB export/import + uninstall rehearsal | **PASS (disposable)** | Default uninstall policy kept all data; explicit opt-in removed 19→0 plugin tables, all plugin options/transients, `_osh_%` product and HPOS order meta, and 455 plugin AS actions; full mysqldump restore recovered 19 tables and 2439 audit rows, plugin reactivated. Production uninstall not performed. |
| 13b. Packaging (media session) | zip rebuild + QA reinstall | **PASS** | `dist/omniseller-hub-1.11.0.zip` rebuilt after media changes: 41 entries (36 runtime files + folders), 392,890 bytes, SHA-256 `e8ed5b8b268d2ac917e68ab59238fac98a897f4c0fda3cb866b246e29d86605e`, tests excluded, `unzip -t` clean; copied to `/storage/emulated/0/Download/omniseller-hub-1.11.0.zip`; reinstalled on QA clone. |

## Completion test run log

| Date | Commit | Environment | Result | Notes |
|---|---|---|---|---|
| 2026-12-16 | `329b702` baseline | GitHub Actions `49640827428` | PASS | Prior remediation branch; inspected via `gh run list`. |
| 2026-12-16 | working tree (pre-commit) | local `osh_ci_repro`, HPOS enabled | **PASS** | 23 suites / 440 checks, 0 failures (`osh-completion-integration-final.log`). |
| 2026-12-16 | working tree (pre-commit) | local `osh_ci_repro`, HPOS disabled legacy | **PASS** | 23 suites / 440 checks, 0 failures (`osh-completion-hpos-off-final.log`), `OSH_EXPECT_LEGACY_ORDERS=1`. |
| 2026-12-16 | working tree (pre-commit) | local Chromium/CDP | **PASS** | 33/33 checks, skipped [], consoleErrors [], networkFailures []. |
| 2026-12-16 | working tree (pre-commit) | local packaging/uninstall/backup-restore | **PASS** | Clean zip install, destructive uninstall opt-in, DB restore verified on disposable. |
| 2026-12-16 | `b58e87f` (code/package completion commit) | GitHub Actions run `49676777655` | **PASS** | All 3 jobs success: PHP 8.1 & 8.3 lint+unit; WordPress integration + Chromium browser (completed in ~2 min). |
| 2026-12-16 | `461257e` (final HEAD: docs/package metadata) | GitHub Actions run `49677417537` | **PASS** | All 3 jobs success on final HEAD; runtime ZIP unchanged (`21b1466…`, 38 files). |
| 2026-12-16 | working tree 1.10.0 (pre-commit) | local `osh_ci_repro`, HPOS enabled | **PASS** | 23 suites / 457 checks, 0 failures (`osh-full-suite.log`). |
| 2026-12-16 | working tree 1.10.0 (pre-commit) | local `osh_ci_repro`, HPOS disabled legacy | **PASS** | 23 suites / 457 checks, 0 failures (`osh-legacy-suite.log`), `OSH_EXPECT_LEGACY_ORDERS=1`; HPOS restored afterwards. |
| 2026-12-16 | working tree 1.10.0 (pre-commit) | local Chromium/CDP | **PASS** | 30/30 executed, 1 conditional skip (catalog <2 pages), consoleErrors [], networkFailures []. |
| 2026-12-16 | working tree 1.10.0 (pre-commit) | local layout + clean zip install | **PASS** | PHP lint all; unit 107/107; JS syntax; `dist/omniseller-hub-1.10.0.zip` (38 files, `c6b2e12…`); reinstall from zip active 1.10.0, 18 tables, channels `woocommerce,telegram,bale`; activation/upgrade/bale/security/uninstall PASS. |
| 2026-12-16 | `783bc40` (feat: remove retired channel and ship full Bale support) | GitHub Actions run `49693251765` | **PASS** | All 3 jobs success: PHP 8.1 & 8.3 lint+unit; WordPress integration + Chromium browser. |
| 2026-12-16 | working tree 1.11.0 (pre-commit) | local `osh_ci_repro`, HPOS enabled | **PASS** | 25 suites / 519 checks, 0 failures (`osh-integration-7.log`). |
| 2026-12-16 | working tree 1.11.0 (pre-commit) | local `osh_ci_repro`, HPOS disabled legacy | **PASS** | 25 suites / 519 checks, 0 failures (`osh-legacy-2.log`), `OSH_EXPECT_LEGACY_ORDERS=1`; HPOS restored afterwards. |
| 2026-12-16 | working tree 1.11.0 (pre-commit) | local Chromium/CDP | **PASS** | 38/38 executed, 1 conditional skip (catalog <2 pages), consoleErrors [], networkFailures [] (`osh-browser-3.log`). |
| 2026-12-16 | working tree 1.11.0 (pre-commit) | local fresh install from `dist/omniseller-hub-1.11.0.zip` | **PASS** | Dropped-schema install: 19 tables, 4 templates, defaults 1/1, db 1.11.0; lifecycle suites 155/155 (`osh-zipinst-suite.log`). |
| 2026-12-16 | working tree 1.11.0 (pre-commit) | local uninstall + DB restore | **PASS** | Opt-in uninstall removed 19 tables/options/transients/meta/455 AS actions; default policy kept data; restore recovered 19 tables/2439 audit rows. |
| 2026-12-16 | `dad3c16` (feat/test/docs 1.11.0) | GitHub Actions run `49727386267` | **PASS** | All 3 jobs success: PHP 8.1 & 8.3 lint+unit; WordPress integration + Chromium browser. |
| 2026-12-16 | working tree 1.11.0 | QA clone `runtime/osh-1319` (150 products) | **PASS** | In-place migration to 1.11.0; CDP 41/41 with no skips (bulk selection across catalog pages executed), console/network errors []; real-data renders 428–528 chars with no placeholders; readiness blocks out-of-stock, missing channel price and draft products. |
| 2026-12-16 | `52dc837` (CI evidence docs) | GitHub Actions run `49727782655` | **PASS** | All 3 jobs success on the docs commit. |

## Explicitly excluded / blocked validations

- Live Telegram delivery/connection (BLOCKED: no token/authorization; mocked HTTP only).
- Real SMTP/inbox delivery (BLOCKED: mock only).
- Real checkout/payment gateway (BLOCKED/NOT TESTED).
- Independent third-party pentest (NOT TESTED).
- PHPCS/WPCS (NOT TESTED, tools unavailable).
- Lower-bound WP/WC/PHP versions (NOT TESTED).
- 10k scale benchmark (NOT TESTED).
- Real legacy upgrade packages/interrupted migration on real data (NOT TESTED).
- Real-host Action Scheduler/cron (NOT TESTED).
- Production destructive uninstall (not performed; disposable rehearsal only).
- HPOS ↔ legacy data migration (NOT TESTED).
- Non-Chromium browsers/full accessibility (NOT TESTED).
- Bale live delivery/verification against `tapi.bale.ai` (BLOCKED: no owner token; mocked HTTP only).
- Bale real media upload and live rate-limit behavior (NOT TESTED).
- Live Telegram/Bale photo/video publish, public-URL media fetch on a real host and live caption edit (BLOCKED: mocked HTTP only; no live send).
- Browser form upload of a multi-megabyte photo/video on QA (NOT TESTED; upload/validation handler covered by integration tests and sample files).
- Sales report product/accounting definitions (pending human sign-off).

## UX simplification run (2026-12-16, uncommitted working tree)

| Check | Environment | Result | Evidence |
|---|---|---|---|
| PHP/JS lint | all plugin PHP + admin.js + cdp-smoke.mjs | **PASS** | `php -l`, `node --check`. |
| Unit tests | local CLI | **PASS** | 5 files / 95 checks, 0 failures. |
| Integration HPOS enabled | local disposable `runtime/ci-repro` | **PASS** | 25 suites / 506 checks, 0 failures. |
| Integration HPOS disabled/Legacy | same, `OSH_EXPECT_LEGACY_ORDERS=1` | **PASS** | 25 suites / 506 checks, 0 failures; HPOS re-enabled afterwards. |
| Browser Chromium/CDP | QA clone `runtime/osh-1319` (150 products) | **PASS** | 47/47 checks, skipped [], consoleErrors [], networkFailures []. |
| Page render smoke | all 13 admin slugs with admin cookie | **PASS** | HTTP 200, no PHP Warning/Fatal/Notice, no leftover English UI jargon in visible main content. |
| Packaging | `dist/omniseller-hub-1.11.0.zip` | **PASS** | Rebuilt after owner authorization: 380,223 bytes, 40 files, SHA-256 `127467d7fe32657db17e8869096932056d8530e0697d527c240b8d59942e4294`; `unzip -t` clean, 40 files (tests excluded), copied to `~/storage/downloads/`. |
| GitHub push / CI | `feature/torob-removal-bale-support` `0241d81` | **PASS** | Push run `49771744436` PASS all 3 jobs (Lint and unit PHP 8.1/8.3; WordPress integration and browser). |

## Product media run (2026-12-17)

| Check | Environment | Result | Evidence |
|---|---|---|---|
| PHP lint / JS syntax | all 51 plugin PHP files + admin.js + cdp-smoke.mjs | **PASS** | `php -l`, `node --check`. |
| Unit tests | local CLI | **PASS** | 5 files / 95 checks, 0 failures. |
| Integration HPOS enabled | local disposable `runtime/ci-repro` | **PASS** | 26 suites / 544 checks, 0 failures (`osh-media-full2.log`); new `test-media.php` 38 checks. |
| Integration HPOS disabled/Legacy | same, `OSH_EXPECT_LEGACY_ORDERS=1` | **PASS** | 26 suites / 544 checks, 0 failures (`osh-media-legacy2.log`); HPOS re-enabled afterwards. |
| Browser Chromium/CDP | QA clone `runtime/osh-1319` (150 products) | **PASS** | 50/50 checks, skipped [], consoleErrors [], networkFailures [] (`browser-media3.log`); includes product-workspace media panel checks. |
| Initial failing check caught and fixed | QA browser run | **FIXED** | Published-media change guidance was only shown when a product already had published channel states; now always visible in product panel; rerun 50/50 PASS. |
| Packaging | `dist/omniseller-hub-1.11.0.zip` | **PASS** | 41 entries (36 runtime files + folders), 392,890 bytes, SHA-256 `e8ed5b8b268d2ac917e68ab59238fac98a897f4c0fda3cb866b246e29d86605e`; tests excluded; copied to Downloads; QA reinstalled. |
| GitHub push / CI | `feature/torob-removal-bale-support` `d27f88d` | **PASS** | GitHub Actions run `49952321974` PASS all 3 jobs (Lint and unit PHP 8.1/8.3; WordPress integration and Chromium browser). |
