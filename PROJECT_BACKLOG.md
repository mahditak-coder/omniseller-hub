# OmniSeller Hub — Completion Backlog

Legend: `OPEN / IN_PROGRESS / FIXED / VERIFIED / BLOCKED / NOT_APPLICABLE`.
Completion requires verification evidence (code + tests + run), not just implementation.

## Prior audit findings — independent verification queue

Each item must be independently confirmed against current source and tests before disposition.

| ID | Severity | Finding (source audit) | Status | Verification evidence | Notes |
|---|---|---|---|---|---|
| CD-01 | High | Campaign apply/end non-atomic/unserialized; partial recovery | OPEN (verify) | Pending independent source/test review | Fix claimed in `4ff694c` |
| CD-02 | Medium | Campaign apply overwrites non-campaign channel ownership | OPEN (verify) | Pending | Fix claimed in `cc40537` |
| CD-03 | High | Campaign lifecycle/expiry/delayed callback/delete guards | OPEN (verify) | Pending | Fix claimed in `4ff694c` |
| CD-04 | High | Automation block_channel deletes channel_prices; unbounded product load | OPEN (verify) | Pending | Fix claimed in `c470863` |
| CD-05 | Medium | Notification duplicate spam/counters double-count | OPEN (verify) | Pending | Fix claimed in `c470863` |
| CD-06 | Medium | `jdate()` PHP timezone vs site timezone | OPEN (verify) | Pending | Fix claimed in `dad24c2` |
| CD-07 | Medium | Torob page contradicts feed/caps count | OPEN (verify) | Pending | Fix claimed in `0fd1262` |
| CD-08 | High | Torob endpoint rate-limit/key exposure/side effects/scope | OPEN (verify) | Pending | Fix claimed in `0fd1262` |
| CD-09 | Medium | Telegram verification inference/token redaction | OPEN (verify) | Pending | Fix claimed in `02e4cfe` |
| CD-10 | Low | Uninstall/deactivation leaves AS actions/transients; destructive untested | OPEN (verify) | Pending | Fix claimed in `09e63a2` |
| CD-11 | Low | CSV formula injection | OPEN (verify) | Pending | Fix claimed in `78180bb` |
| CD-12 | Low | Query bounds/pagination/audit index review | OPEN (verify) | Pending | Fix claimed in `aa52447` |

## New audit findings (discovered in completion mission)

To be populated during full audit with: ID, severity, reproduction/evidence, business impact, root cause, selected solution/rationale, implementation status, test coverage, verification evidence.

## Release gates / external blockers

| ID | Gate | Status | Evidence / required action |
|---|---|---|---|
| RG-01 | HPOS-disabled compatibility suite | OPEN | All prior tests ran with HPOS enabled. Need genuine legacy/CPT order mode run on disposable env before any compatibility claim. |
| RG-02 | Independent security review / pentest | OPEN | Self-review and automated tests are not independent review. Conduct structured adversarial review; disclose absence of third-party pentest. |
| RG-03 | PHPCS/WPCS | OPEN | Standard tools not installed locally; evaluate availability/composer or disclose NOT RUN. |
| RG-04 | 10k products/orders benchmark + refund/audit cost | OPEN | Need measured local/disposable benchmark and documented limitations; real-host validation remains deployment gate. |
| RG-05 | Real legacy upgrade fixtures + interrupted migration recovery | OPEN | Existing tests simulate schema/checkpoint; real published-package upgrade fixtures not available. |
| RG-06 | Real-host Action Scheduler/cron reliability | OPEN | Local Action Scheduler behavior tested; real shared-host cron cannot be verified from this environment. |
| RG-07 | Live Telegram connection/delivery | BLOCKED | No real token/channel/authorization; mocked HTTP tests only. |
| RG-08 | Real SMTP/inbox delivery | BLOCKED | No authorized recipient/SMTP; mock `wp_mail` only. |
| RG-09 | Destructive uninstall + backup/restore rehearsal | OPEN | May run only on disposable DB with backup/restore; production uninstall untested. |
| RG-10 | Non-Chromium browsers + accessibility audit | OPEN | Need evaluate available tools; document coverage honestly. |
| RG-11 | Real checkout/payment flow | OPEN/BLOCKED | No real payment gateway/credentials; Woo order flow covered locally. |
| RG-12 | Minimum declared WP/WC/PHP versions | OPEN | Local/CI versions are newer (PHP 8.1/8.3, latest WP/WC); lower-bound claim requires matrix run or narrowing claim. |
| RG-13 | Torob marketplace acceptance / live rate limit | NOT_APPLICABLE / BLOCKED | Torob deprecated/out of v1 per ADR-010; legacy endpoint gated off by default, data preserved. |
| RG-14 | Product/accounting sign-off on sales report definitions | OPEN | Definitional decision; UI/docs expose semantics; no accounting-grade claim. |
| RG-15 | Human go-live approval / Phase 8 | BLOCKED | Explicit owner authorization required; do not merge to main/deploy/tag. |
