# Security Audit (self-review, 1.3.31)

> **سند تاریخی:** این خودارزیابی مربوط به نسخه ۱.۳.۳۱ است و جای بازبینی امنیتی مستقل را نمی‌گیرد. برای محدودیت‌ها و Release Gateهای فعلی `docs/PHASE-7A-REPORT.md` و `KNOWN_LIMITATIONS.md` را ببینید.

| Control | Status |
|---|---|
| Capability checks (`manage_woocommerce`) on admin handlers | PASS |
| Nonce (`check_admin_referer`) on admin-post actions | PASS |
| AJAX endpoint requires nonce and capability | PASS (unauthenticated request returns HTTP 400) |
| Output escaping (`esc_html`, `wp_kses_post`, `esc_url`) | PASS |
| SQL prepared statements / no raw user SQL | PASS |
| Telegram token encrypted with sodium, key derived from `AUTH_KEY` | PASS |
| Secret storage fails closed when sodium or a strong `AUTH_KEY` is missing | PASS (no reversible fallback; legacy `plain:` values are rejected and must be re-entered) |
| Token never printed in notices or logs | PASS |
| Feed requires a 24-char key; empty/wrong key returns 403 | PASS |
| Uninstall data policy | PASS (opt-in deletes every plugin table and option) |
| Failed schema upgrade fails closed | PASS (plugin operations stop, retry backoff, no version bump) |
| Inventory and reservation writes are transactional | PASS (row locks, ledger, rollback) |
| Batch items are atomic (price, history and status commit together) | PASS (rollback verified) |
| Batch workers cannot run the same batch twice | PASS (atomic lock, concurrent test) |
| Channel jobs are claimed atomically and never resent after success | PASS (concurrent test) |
| Ambiguous network timeouts are not retried automatically | PASS (marked for manual review) |
| Sync-center actions require capability and nonce | PASS |
| Channel health never infers a connection from a stored token | PASS |
| Connector registry only accepts server-side code, never a user-supplied class | PASS (registration is a PHP API) |
| CSV export requires nonce+capability and uses validated dates/sanitized channel in the filename | PASS |
| Live channel rate limiting | NOT TESTED (queue retries 429; no live messenger token) |
| Independent penetration test | NOT TESTED |
| WordPress security plugin compatibility | NOT TESTED |

## Known risks
- The encryption key is derived from `wp-config.php`; if that file leaks, stored tokens can be decrypted.
- Messenger tokens are redacted from transport errors, but third-party API logs and CDN/proxy layers are outside this review.
- Third-party channel APIs are outside this review.

## Verdict
Baseline hardening is present, but this is not a certified security audit. An external review is still required before sale.
