# OmniSeller Hub — Completion Status

Last updated: 2026-12-18 (Phase 10 — sale-ready packaging and real WordPress admin ZIP install verification)
Branch: `main`
Plugin version: `1.15.0` (schema `1.13.0`)
Baseline: `bf00308` (Phase 10 commits `c900559`..`bf00308`) plus local follow-up ZIP-install verification/status documentation commits

## Current status (Phases 0–10)

- Phases 0–10 are complete in the local workspace: performance (Phase 8), UI/UX design system (Phase 9) and sale-ready packaging/documentation/i18n/release workflow (Phase 10) are all committed on `main`.
- Plugin version `1.15.0`; database schema remains `1.13.0`; Telegram and Bale are the only messaging channels and the retired marketplace channel remains removed.
- Local verification (2026-12-18): lint 20/20 PASS, PHPStan 0 errors, PHP 8.0 parser 81 files PASS, POT 52 strings up to date, PHPUnit unit 42 tests/523 assertions PASS, legacy unit 5 files/95 checks PASS, PHPUnit integration 31 tests/403 assertions PASS, WP-CLI 30 suites/600 checks/0 failures PASS, Chromium/CDP 56/56 PASS (+1 conditional skip), deterministic build PASS.
- Real WordPress admin upload of `build/omniseller-hub-1.15.0.zip` on disposable `runtime/ci-repro`: upload page selected the ZIP, WordPress reported "Plugin installed successfully.", activation succeeded, all 30 installed files matched the ZIP SHA-256 exactly, plugin active at `1.15.0` / DB `1.13.0`, 21 `wp_osh_*` tables, 4 system templates, channels `bale,telegram,woocommerce`, and browser smoke (56/56) + WP-CLI suites (30/600/0) passed on the installed package.
- Artifact (local, not published): `build/omniseller-hub-1.15.0.zip` — 30 runtime files, 347,041 bytes, SHA-256 `a92f3d30bd111d887b166bbc2954652e1d248b256876f411bab41d30da2edfe9`; checksum sidecar `build/omniseller-hub-1.15.0.zip.sha256`. Historical `dist/` archives were not touched.
- **No push, tag, release, deploy, live channel/email send, or production data change was performed.** Release workflow and GitHub Actions after Phase 10 remain NOT TESTED/BLOCKED pending explicit owner authorization.
- Remaining gates and honest limitations are recorded in `PHASE-10-REPORT.md`, `omniseller-hub/docs/KNOWN_LIMITATIONS.md`, `docs/PROJECT-STATUS.md` and `THINKTANK.md`. Key open gates: Staging/Production install with backup and third-party plugins, live Telegram/Bale, real SMTP, real checkout/payment, minimum PHP/WP/WC runtime matrix, real-host cron/Action Scheduler, independent security review, full WCAG AA/non-Chromium browsers, 10k benchmark, real legacy upgrade fixtures, HPOS↔legacy data migration, sales-report accounting definition sign-off, and full i18n (`.po/.mo` + remaining historical strings).
- Phase 10 commits: `c900559` license, `32374bf` i18n/1.15.0 metadata, `d14375a` build/release workflow, `1f88c15` docs, `bf00308` tests/report; earlier Phase 8–9 commits `3685dd8`..`f8905a2` are on the same branch.

## Historical session snapshot — 2026-12-17 (plugin 1.11.0; superseded by 1.15.0)

The sections below are preserved as the 2026-12-17 session ledger and must not be read as current version/status claims.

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

### Session 4 additions (1.11.0)

- `includes/class-osh-templates.php`: four editable system templates, channel-scoped/custom templates, safe variable rendering, empty-line removal, unknown-token blocking, 1024/4096 length fitting, per-channel defaults and per-product template/caption overrides.
- `includes/class-osh-tracking.php`: exact product link with UTM + source markers, session/HttpOnly-cookie capture, HPOS/classic order meta, no overwrite, no IP/user-agent storage; report separates Telegram/Bale/website/unknown attributed orders and explicitly does not measure clicks.
- Preview now uses the real product, image, link, price/stock and length; publish readiness blocks draft/private/deleted products, missing channel price, out-of-stock, invalid links and invalid templates.
- Published messages are edited on real title/description/image/price/campaign/stock changes; unpublish requires a saved remote id after a real publish; product deletion enqueues remote removal; unknown sends are not blindly retried. Automatic sync re-renders the template so a saved manual caption cannot freeze an old price.
- Out-of-stock default updates the message to “ناموجود”; removing the post is an explicit manager choice.
- Tests: `templates` 36 and `tracking` 25 added; suite total is now 25 suites / 519 checks.

## Verification evidence (local disposable)

| Check | Result |
|---|---|
| PHP lint all files | PASS |
| JS/Node syntax | PASS |
| Unit tests (5 files) | 107/107 PASS |
| Integration HPOS enabled | 25 suites / 519 checks PASS, 0 failures (`osh-integration-7.log`) |
| Integration HPOS disabled (legacy) | 25 suites / 519 checks PASS, 0 failures (`osh-legacy-2.log`, `OSH_EXPECT_LEGACY_ORDERS=1`; HPOS restored) |
| Bale connector suite (mocked HTTP) | 30/30 PASS |
| Browser Chromium/CDP | 38/38 executed PASS, 1 conditional skip (catalog <2 pages), 0 console/network errors |
| Admin menu introspection | 11 OmniSeller items, no retired channel entry |
| Shipped package grep | No retired-channel mention in plugin docs/readme (only the purge function's legacy keys in code) |
| Clean install from zip | PASS on a dropped-schema site: active 1.11.0, 19 tables, 4 system templates, per-channel defaults 1/1, channels `woocommerce,telegram,bale`, db 1.11.0, no upgrade failure; lifecycle suites 155/155. |
| Upgrade/migration suite | PASS (11/11 including `1.10.0` cleanup and `1.11.0` templates/defaults) |
| QA store smoke (150 test products) | PASS — `runtime/osh-1319` migrated to 1.11.0; browser suite 41/41 with no skips; real-data template render and readiness gates verified. |
| Uninstall rehearsal | PASS on disposable DB: default policy keeps all data; explicit `osh_delete_data_on_uninstall=yes` removed 19 tables, all plugin options/transients, `_osh_%` product/HPOS order meta and 455 plugin AS actions; DB restore recovered 19 tables and 2439 audit rows. |
| GitHub Actions | **PASS** — code commit `dad3c16` run `49727386267` and docs commit `52dc837` run `49727782655`; all 3 jobs success each (PHP 8.1/8.3 lint+unit; WordPress integration + Chromium browser) |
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
- Real checkout/payment attribution and live template delivery/edit/unpublish — BLOCKED/NOT TESTED (tokens/gateway absent; HTTP/order mocks only).
- Measured click analytics — intentionally not implemented; reported numbers are attributed orders, never clicks.
- UX simplification (2026-12-16) verified locally: unit 95/95, integration 25 suites/506 checks both HPOS modes, browser 47/47, 13 pages HTTP 200 with no warnings. Changes committed/pushed to GitHub with rebuilt dist ZIP (2026-12-16).
- Merge to main, tag/release/deploy/package rebuild, Phase 8 — BLOCKED pending explicit owner authorization.

## Artifact

`dist/omniseller-hub-1.11.0.zip` — 392,890 bytes, 41 entries (36 runtime files + folders), SHA-256 `e8ed5b8b268d2ac917e68ab59238fac98a897f4c0fda3cb866b246e29d86605e`; rebuilt after the 2026-12-17 media changes and copied to `/storage/emulated/0/Download/omniseller-hub-1.11.0.zip` (`~/storage/downloads`). Installable runtime package (excludes tests); upload via WordPress Plugins → Add New → Upload Plugin on a staging site after backup.

## Next action

Commit and push `feature/torob-removal-bale-support`, verify GitHub Actions, then report to the owner in Persian with the new download link. Do not merge/release/deploy/start Phase 8 without explicit owner authorization.

## 2026-12-17 media management session

- Root cause of failed Telegram publish (QA job #30, product 629): SVG placeholder featured image was sent to `sendPhoto`; Telegram returned HTTP 400 wrong type of web page content.
- Added `OSH_Media` single source of truth (video > raster photo > text), product workspace photo/video panel (upload / media library / direct video URL / explicit remove), validated atomic save handler with audit and sync queueing, media-aware readiness/preview/template caption limits, caption-edit sync with honest `media_changed` guard, definitive-400 text fallback and HTTP 200 `ok:false` failure classification.
- Verification: PHP lint 51 files PASS; unit 95/95; integration 26 suites/544 checks PASS in HPOS enabled and legacy modes; QA browser 50/50 PASS; ZIP rebuilt, copied to Downloads and reinstalled on QA clone; production store untouched; no live Telegram/Bale send performed.


## 2026-12-16 UX simplification publish

- Commit `0241d81` pushed to `feature/torob-removal-bale-support`; GitHub Actions run `49771744436` PASS all 3 jobs.
- Rebuilt `dist/omniseller-hub-1.11.0.zip` (40 files, 380,223 bytes, SHA-256 `127467d7fe32657db17e8869096932056d8530e0697d527c240b8d59942e4294`); copy saved to `~/storage/downloads/omniseller-hub-1.11.0.zip`. Production deploy not performed.

### Media management publish (2026-12-17)

- Commit `d27f88d` pushed to `feature/torob-removal-bale-support`; GitHub Actions run `49952321974` PASS all 3 jobs (Lint and unit PHP 8.1/8.3; WordPress integration and Chromium browser).
- Artifact `dist/omniseller-hub-1.11.0.zip` (392,890 bytes, 41 entries, SHA-256 `e8ed5b8b268d2ac917e68ab59238fac98a897f4c0fda3cb866b246e29d86605e`) copied to Downloads and installed on QA clone; production untouched.
