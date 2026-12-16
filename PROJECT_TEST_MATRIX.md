# OmniSeller Hub — Test Matrix

Last updated: 2026-12-16 (session 3 — legacy channel removal + Bale, plugin 1.10.0)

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
| 3. Integration tests | WP-CLI `run-integration.sh` | **PASS** | 23 suites / 457 checks, 0 failures on disposable DB (HPOS enabled). Includes `bale` 29 checks, `completion` 57 checks and remediation suites; retired-channel suite removed. |
| 4. Security tests | `test-security.php` + handler/completion tests + source review | **PASS (self-review)** | Guard/nonce/capability checks 15/15 (delegated channel helpers followed one hop); real handler validation tests in completion; static scans. Independent pentest NOT TESTED. |
| 5. Regression tests | `test-bale.php`, `test-completion.php`, `test-remediation-misc.php` | **PASS** | Bale publish/edit/verification/purge and every CM issue have automated regression assertions; CM-11 verified via browser suite; CM-10 via lint. |
| 6. DB/migration tests | `test-activation.php`, `test-upgrade.php`, clean zip install | **PASS (simulated/clean)** | Activation 24/24, upgrade 11/11 incl. checkpoint 1.6.0 simulation and 1.10.0 retired-channel cleanup; clean zip install recreated 18 tables/3 channels (`woocommerce,telegram,bale`) at db 1.10.0. Real legacy fixtures NOT TESTED. |
| 7. Failure recovery | `test-remediation.php`, `test-queue.php`, flash/retry tests | **PASS** | Campaign apply/end fault resume, queue 429 retry/dead-letter/no duplicate. |
| 8. Concurrency/idempotency | disposable integration suites | **PASS (covered cases)** | Advisory lock/journal, atomic batch/job claims, idempotency tests pass; real multi-process/host benchmark NOT TESTED. |
| 9. Browser/admin workflow | `tests/browser/cdp-smoke.mjs` (Chromium/CDP) | **PASS (local)** | 30/30 executed checks PASS, 1 conditional skip (catalog <2 pages; demo has 6 products), 0 console/network errors against `ci-repro` 1.10.0 (admin pages, RTL, mobile, fonts, AJAX, currency round-trip, truthful wording, no CSS leak). Login wait race fixed (CM-11). |
| 10. Accessibility/usability | browser/static review | **PARTIAL** | Chromium desktop 1280×900 + mobile 390×844 overflow/RTL/labels checked; screen-reader/keyboard and non-Chromium browsers NOT TESTED. |
| 11. Compatibility matrix | HPOS on/off; PHP/WP/WC versions | **PASS (HPOS both modes) / NOT TESTED (lower bounds)** | HPOS enabled: 23/457 PASS. HPOS disabled/Legacy (`OSH_EXPECT_LEGACY_ORDERS=1`): 23/457 PASS (including orders/phase2/phase7b sales report). Min WP 6.0/WC 8.0/PHP 8.0 NOT TESTED. |
| 12. Performance/load | benchmark | **NOT TESTED** | Query bounds/pagination verified; 10k products/orders, refund/audit cost and Audit composite-index benchmark not run. |
| 12b. Adversarial diff/self-review | Manual source review + regression tests | **PASS (internal)** | Reviewed full completion diff and admin handlers; found/fixed CM-13 (campaign product existence/dedupe, direct batch finite guard), CM-14 (market/campaign write-result guards) and CM-15 (deterministic catalog pagination); tests extended to 57 checks. Independent pentest remains NOT TESTED. |
| 13. Packaging/install | zip build + clean install | **PASS** | `dist/omniseller-hub-1.10.0.zip` (38 files, excludes tests); removed plugin dir, installed from zip via WP-CLI, active 1.10.0, 18 tables, 3 channels (`woocommerce,telegram,bale`), db 1.10.0; activation/upgrade/bale/security/uninstall suites PASS. No retired-channel docs/UI in package. |
| 14. Upgrade/rollback/backup/restore | disposable DB export/import + uninstall rehearsal | **PASS (disposable)** | Opt-in destructive uninstall on `osh_ci_repro`: 18→0 plugin tables, 8→0 plugin options/transients, 0 plugin AS actions, plugin inactive; fresh zip install recreated schema; restore recovered 18 tables/8 options/1487 audit rows and active plugin. Production uninstall not performed. |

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
- Sales report product/accounting definitions (pending human sign-off).
