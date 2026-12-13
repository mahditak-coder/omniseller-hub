# Security Audit (self-review, 1.3.18)

| Control | Status |
|---|---|
| Capability checks (`manage_woocommerce`) on all handlers | PASS |
| Nonce (`check_admin_referer`) on all admin-post actions | PASS |
| Output escaping (`esc_html`, `wp_kses_post`, `esc_url`) | PASS |
| SQL prepared statements / no raw user SQL | PASS |
| Telegram token encrypted with sodium, key derived from `AUTH_KEY` | PASS |
| Token never printed in notices or logs | PASS |
| Feed requires a 24-char key; empty/wrong key returns 403 | PASS (bug fixed) |
| Rate limiting on the feed | FAIL |
| Independent penetration test | NOT TESTED |
| WordPress security plugin compatibility | NOT TESTED |
| Uninstall data policy | FAIL (no uninstall.php yet) |

## Known risks
- Encryption key comes from `wp-config.php`; if that file leaks, stored tokens leak.
- The feed key is in the URL and may appear in proxy/browser logs.
- `plain:` fallback exists if sodium is unavailable; it is labelled, not hidden.

## Verdict
Baseline hardening is present, but this is not a certified security audit. A critical review by an external reviewer is still required before sale.
