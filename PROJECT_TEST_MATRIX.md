# OmniSeller Hub — Test Matrix

Last updated: 2026-12-16 (session start)

## Environments

| Env | Purpose | Safety | Notes |
|---|---|---|---|
| `runtime/ci-repro` (DB `osh_ci_repro`) | Local WordPress integration/browser testing | Disposable/test-writable | WP 7.2, WC 11.3.2, PHP 8.5.13, MariaDB, HPOS enabled baseline. Never production. |
| GitHub Actions ubuntu-latest | CI unit + integration + Chromium CDP | Hosted disposable MySQL/WordPress | PHP 8.1 & 8.3 unit matrix; PHP 8.3 integration matrix; HPOS enabled. |
| Production store `wordpress/` (DB `woo100`) | Owner live store | DO NOT TOUCH without explicit authorization | Must remain untouched. |
| QA clone `runtime/osh-1319` | Older QA clone | DO NOT TOUCH | Preserve existing data. |

## Baseline executed evidence (prior remediation, inspected run)

- PHP lint: 44 files PASS.
- Unit tests: 5 files / 107 checks PASS.
- Integration tests: 22 suites / 382 checks PASS on `osh_ci_repro` (HPOS enabled).
- Browser: GitHub Actions Chromium/CDP smoke PASS; local rerun not executed in that session.
- GitHub Actions run `49640827428` on `329b702` = **success** all 3 jobs.

## Completion mission planned test layers

| Layer | Tooling | Status | Notes |
|---|---|---|---|
| 1. Syntax/static analysis | `php -l`, scans | IN_PROGRESS | Extend to full source audit; check JS/CSS syntax. |
| 2. Unit tests | `tests/test-*.php` | OPEN | Keep existing, add new unit cases (pricing, reports, utils, automation). |
| 3. Integration tests | WP-CLI `run-integration.sh` | OPEN | Existing 22 suites; add completion suites for fixes. |
| 4. Security tests | `test-security.php` + dedicated checks | OPEN | Handler guards, nonces, caps, SQL/XSS/SSRF/redaction/CSV. |
| 5. Regression tests | Existing + new | OPEN | Every fixed issue gets regression check. |
| 6. DB/migration tests | activation/upgrade suites | OPEN | Verify interrupted/partial recovery simulation; real fixtures still open. |
| 7. Failure recovery | remediation suites | OPEN | Extend fault injection, partial writes, retries, timeouts. |
| 8. Concurrency/idempotency | disposable integration | OPEN | Advisory lock/lifecycle/queue/campaign/job duplicate scenarios. |
| 9. Browser/admin workflow | `tests/browser/cdp-smoke.mjs` | OPEN | Local Chromium availability check; CI runs CDP smoke. Add workflows for new fixes if needed. |
| 10. Accessibility/usability | browser/static audit | OPEN | Keyboard focus, labels, contrast, RTL, status wording; document limits. |
| 11. Compatibility matrix | HPOS on/off; PHP/WP/WC versions | OPEN | HPOS disabled needs dedicated disposable run; lower-bound versions may be constrained. |
| 12. Performance/load | benchmark scripts | OPEN | Generate large catalog/orders on disposable DB safely; measure and document; cleanup. |
| 13. Packaging/install | zip build + clean install | OPEN | Produce installable artifact and validate activation/upgrade. |
| 14. Upgrade/rollback/backup/restore | disposable DB backup + test | OPEN | Backup/restore rehearsal only on disposable env; never production. |

## Completion test run log

| Date | Commit | Environment | Result | Notes |
|---|---|---|---|---|
| 2026-12-16 | `329b702` baseline | GitHub Actions `49640827428` | PASS | Prior remediation branch; inspected via `gh run list`. |
| 2026-12-16 | pending | local `osh_ci_repro` | Pending | Run after completion fixes. |
