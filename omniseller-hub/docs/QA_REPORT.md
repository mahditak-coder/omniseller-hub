# QA Report (1.3.32)

> **سند تاریخی:** این گزارش مربوط به نسخه ۱.۳.۳۲ است و وضعیت فعلی نسخه `1.16.3` نیست؛ چند انبار و تخصیص سهم موجودی کانال نیز از نسخه 1.16.0 بازنشسته شده‌اند و ردیف‌های تاریخی حفظ شده‌اند. آخرین نتایج در `TEST_COVERAGE.md`، `KNOWN_LIMITATIONS.md` و `TESTING.md` ثبت شده است.

Environment: the local Android/Termux test stack (WordPress, WooCommerce 11.3.2, MariaDB 13.1.2) and the existing 150-product store. Destructive and upgrade tests ran on an isolated database clone with a full dump/restore, not on the customer store.

| Test | Result |
|---|---|
| PHP lint (main file, every include, uninstall) | PASS |
| Pricing unit tests (`php tests/test-pricing.php`) | PASS (36 checks) |
| Automation unit tests (`php tests/test-automation.php`) | PASS (7 checks) |
| Jalali/utils unit tests (`php tests/test-utils.php`) | PASS (8 checks) |
| Release consistency (header, constant, readme, DB version) | PASS (5 checks) |
| Inventory integration on a DB clone: Woo CRUD mirror, main-warehouse adjustment, reserve/release, idempotent hold, paid-order deduction exactly once, settlement clears the hold, cancel restores stock, secondary warehouse, reject below reserved, ledger, full sync | PASS (11/11) |
| Upgrade lifecycle: idempotent re-run, concurrent lock (blocked for 5s), never downgrade, failed step blocks menus and retries | PASS |
| Fresh install on an empty schema | PASS (16 tables, 3 channels, feed key, reconcile 17 stock-managed items) |
| Uninstall with explicit opt-in | PASS (0 plugin tables, 0 `osh_` options remain) |
| HPOS compatibility declaration | PASS (WooCommerce reports the plugin compatible) |
| Batch queue integration on a DB clone: apply/retry/dead letter, derived counters, no double apply after a simulated crash, full rollback when a save fails, pause/resume/cancel, stale-worker recovery | PASS (21/21) |
| Two concurrent batch workers on one batch | PASS (exactly one ran; 6/6 rows, 0 duplicates) |
| Channel job queue: 429 retry, success with external id, no resend, 400 dead letter, unknown action, ambiguous timeout, manual retry, stale worker | PASS (8/8) |
| Two concurrent job workers on one job | PASS (attempts = 1, one message id) |
| Channel rule precedence: product > category > general, priority only inside a level (unit + live dry run) | PASS (7 unit, 6 integration) |
| Order/refund inventory: paid deduction, Woo mirror, partial refund releases only refunded units, full release, refund audit, order reconcile retires consumed main holds | PASS (8/8) |
| Durable price batch: paginated preview, queue-before-apply, worker apply, history linkage, undo, sale-price guard | PASS (11/11) |
| Connector contract: registry, declared capabilities, proof-based status, Bale registered, registration extension point | PASS (7/7) |
| Sync center: inventory repair, reservation repair, failed-job requeue, stale-job surfacing, stale-batch recovery, page render, no false connection claim | PASS (8/8) |
| Campaign conflicts: category expansion, category vs product, channel/date separation, variation vs parent, conflict map, apply blocking, blocked-start retry | PASS (14/14) |
| Channel allocations: shared stock, sum cap, negative/unknown/wrong variation, explicit zero blocks publishing, over-allocation detection, page render | PASS (13/13) |
| Allocation publish guards: positive share over stock, variation over-allocation, all-zero variation shares | PASS (5/5) |
| Two concurrent allocation writers | PASS (exactly one, sum = sellable stock) |
| Bale: registration, encrypted settings, connection proof, publish/edit on Bale host, independent channel price, purge of retired configuration | PASS (29/29, mocked HTTP) |
| Channel rules pagination | PASS (limit 1 row vs 140 full) |
| Reports: date/channel filters, 366-day cap, safe fallback, CSV rows match the DB, safe filename, page render | PASS (11/11) |
| Admin shell and dashboard: desktop sidebar layout, mobile nav without page overflow, all key pages, RTL, no JS/network errors | PASS (24/24 browser checks) |
| Local Vazirmatn (400/500/600/700) loads; CSS does not leak to other admin pages | PASS |
| Design tokens applied (font, navy sidebar, flat stat cards, 10px panels) | PASS |
| All 12 admin pages render without PHP notices | PASS |
| Browser smoke (Chromium/CDP on the clone): login, pricing, AJAX batch status, currency round-trip, campaigns, RTL, desktop and mobile overflow, JavaScript and network errors | PASS (11/11) |
| Telegram live delivery | BLOCKED (no verified bot token in the environment) |
| Bale live delivery | BLOCKED (no owner token) |
| Full checkout/payment/refund E2E | NOT TESTED (order status transitions tested without a payment gateway) |
| HPOS order CRUD suite | NOT TESTED |
| Performance with 10k products | NOT TESTED |
| Independent security review | NOT TESTED |

## Notes
- The browser test checks rendered pages and a real AJAX round-trip; it is not a full campaign or batch execution test.
- Inventory tests create an order and a temporary warehouse on the clone, then cancel/delete them and restore the original product stock.
- Upgrade tests deliberately broke a unique index to prove a failure is recorded, blocks the UI, and succeeds after cleanup.

## Verdict
The covered paths pass. The open items above must be closed before a commercial release claim.
