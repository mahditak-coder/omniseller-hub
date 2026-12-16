# OmniSeller Hub — Completion Status

Last updated: 2026-12-16 (session 3 — retired channel removal + Bale)
Branch: `feature/torob-removal-bale-support`
Baseline: `0418209c0d6a69eb3d81c7835ce2845af6d05495`
Plugin version: `1.10.0` (migration `1.10.0 => removeRetiredChannel`)

## Mission phase

Phase D — Owner-requested change implemented on a dedicated branch: the retired marketplace channel is fully removed from product UI/code/docs, and Telegram + Bale are the only messaging channels with a shared connector, queue and channel page. Locally verified and packaged. **Not merged, tagged, released, deployed, or claimed fully production-certified.**

## Verified baseline

- Remote: `origin` = `https://github.com/mahditak-coder/omniseller-hub.git`.
- Work branch starts from verified completion HEAD `0418209`.
- Disposable environment only: `runtime/ci-repro` (DB `osh_ci_repro`, WP 7.2, WC 11.3.2, PHP 8.5.13, MariaDB 13.1.2). Real store `wordpress/` (DB `woo100`) and QA clone `runtime/osh-1319` untouched.
- Owner instruction superseded ADR-010 gating for the retired channel; recorded in ADR-011 and D-016/D-017/D-018.

## Completed work (this session)

- B-01 High: removed the retired channel everywhere — connector registry, feed endpoint and methods, admin page/submenu/menu icon, dashboard readiness row, feed key/options/transients, every channel select/allowlist/label, uninstall entries and shipped docs.
- B-02 High: added `OSH_Bale_Connector` on shared `OSH_Messaging_Connector`; Bale now supports encrypted token storage, save/test/preview/publish, `sendMessage`/`sendPhoto`, `editMessageText`/`editMessageCaption`, queue sync/cancel, independent channel price and a dedicated channels panel.
- B-03 Medium: `1.10.0` migration `purgeRetiredChannelData()` deletes only retired config/rules/feed options and sanitizes campaign channel lists; channel prices, allocations, states, jobs and audit history are preserved.
- B-04 Low: security suite now follows one level of channel-handler delegation to the guarded shared helper.
- Bale verification is proof-based: `getMe` + `getChat`, plus `getChatMember` when supported. If the deployment lacks `getChatMember`, token/destination are verified and posting permission is explicitly marked unverified.
- Replaced the retired test suite with `test-bale.php` (29 checks). Suite total is now 23 suites / 457 checks.

## Verification evidence (local disposable)

| Check | Result |
|---|---|
| PHP lint all files | PASS |
| JS/Node syntax | PASS |
| Unit tests (5 files) | 107/107 PASS |
| Integration HPOS enabled | 23 suites / 457 checks PASS, 0 failures (`osh-full-suite.log`) |
| Integration HPOS disabled (legacy) | 23 suites / 457 checks PASS, 0 failures (`osh-legacy-suite.log`, `OSH_EXPECT_LEGACY_ORDERS=1`; HPOS restored) |
| Bale connector suite (mocked HTTP) | 29/29 PASS |
| Browser Chromium/CDP | 30/30 executed PASS, 1 conditional skip (catalog <2 pages), 0 console/network errors |
| Admin menu introspection | 11 OmniSeller items, no retired channel entry |
| Shipped package grep | No retired-channel mention in plugin docs/readme (only the purge function's legacy keys in code) |
| Clean install from zip | PASS (active 1.10.0, 18 tables, channels `woocommerce,telegram,bale`, db 1.10.0) |
| Upgrade/migration suite | PASS (11/11 including `1.10.0` cleanup) |
| GitHub Actions | **PASS** — run `49693251765` on code commit `783bc40`; all 3 jobs success (PHP 8.1/8.3 lint+unit; WordPress integration+browser) |
| Release/deploy | NOT PERFORMED (requires explicit owner authorization) |

Full details and per-finding records: `PROJECT_BACKLOG.md`, `PROJECT_TEST_MATRIX.md`, `PROJECT_DECISIONS.md`, `docs/DECISIONS/ADR-011-retire-legacy-channel-and-ship-bale.md`.

## Remaining external/environmental gates (NOT TESTED / BLOCKED)

- Live Telegram API/delivery — BLOCKED (no authorized credentials).
- Live Bale connection/delivery, media upload and posting-rights behavior — BLOCKED/NOT TESTED (no owner token).
- Real SMTP/inbox delivery — BLOCKED/NOT TESTED.
- Real checkout/payment gateway — BLOCKED/NOT TESTED.
- Independent third-party security review/pentest — NOT TESTED.
- PHPCS/WPCS — NOT TESTED (tools unavailable).
- Minimum WP 6.0 / WC 8.0 / PHP 8.0 — NOT TESTED.
- 10k products/orders + refund/audit benchmark — NOT TESTED.
- Real legacy published-package upgrade fixtures — NOT TESTED (simulated checks pass).
- Real-host Action Scheduler/cron reliability — NOT TESTED.
- Production destructive uninstall — not performed (requires owner approval + backup).
- HPOS ↔ legacy data migration — NOT TESTED.
- Non-Chromium browsers/full accessibility audit — NOT TESTED.
- Sales-report product/accounting definition sign-off — pending human decision.
- Merge to main, tag/release/deploy, Phase 8 — BLOCKED pending explicit owner authorization.

## Artifact

`dist/omniseller-hub-1.10.0.zip` — 38 files, 365,420 bytes, SHA-256 `c6b2e120be5c7df85d51acff568f8a91d388c37b242db3cb1c08b50b8f999a33`; installable runtime package (excludes tests); upload via WordPress Plugins → Add New → Upload Plugin on a staging site after backup.

## Next action

Commit and push `feature/torob-removal-bale-support`, verify GitHub Actions, then report to the owner in Persian with the new download link. Do not merge/release/deploy/start Phase 8 without explicit owner authorization.
