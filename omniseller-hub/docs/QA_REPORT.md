# QA Report (1.3.18)

| Test | Result |
|---|---|
| PHP lint (main + pricing class) | PASS |
| Pricing unit tests (`php tests/test-pricing.php`) | PASS (12/12) |
| Torob feed with valid key | PASS (120 items, HTTP 200) |
| Torob feed with wrong/empty key | PASS (403) |
| ZIP install on WordPress (delete + install + activate) | PASS |
| Admin menu registration | PASS (6 -> 7 pages) |
| Telegram live connection | BLOCKED (no real bot token in the environment) |
| Orders page rendering | NOT TESTED (browser login not automated) |
| Permission/CSRF negative tests | NOT TESTED |
| HPOS compatibility suite | NOT TESTED |
| Performance with 10k products | NOT TESTED |
| RTL/mobile UI screenshots | NOT TESTED |
| Upgrade from an older version | NOT TESTED |

## Verdict
Core paths are verified. The open items above must be closed before a release claim.
