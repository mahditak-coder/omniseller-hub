# Architecture

## Layers
- `omniseller-hub.php` bootstrap: constants, schema, admin menu, handlers and channel admin pages.
- `includes/class-osh-upgrades.php` versioned, restartable schema migrations and integrity checks.
- `includes/class-osh-pricing.php` pure pricing domain (unit tested, no WordPress dependency in tests).
- `includes/class-osh-inventory.php` central stock mirror, reservations and stock ledger (single `main` warehouse).
- `includes/class-osh-batches.php` durable batch processor.
- `includes/class-osh-campaigns.php` campaign targeting, application and restoration.
- `includes/class-osh-templates.php` editable publication templates and safe product-variable rendering.
- `includes/class-osh-media.php` single source of truth for channel photo/video mode, upload validation, direct video links and per-channel remote media identity.
- `includes/class-osh-tracking.php` first-party channel attribution (UTM link, session/cookie, order meta).
- `assets/admin.css` design system for the admin UI.

## Admin and queue modules (product completion)
- `omniseller-hub.php` is a lightweight coordinator: constants/lifecycle, schema/upgrades bootstrap, shared input/audit/crypto/guard helpers, hook registration and thin public wrappers for backward compatibility.
- Admin rendering and handlers are split into `includes/class-osh-admin-ui.php`, `class-osh-admin-products.php`, `class-osh-admin-campaigns.php`, `class-osh-admin-reports.php`, `class-osh-admin-channels.php` and `class-osh-admin-operations.php`.
- `includes/class-osh-queue.php` owns job enqueue/processing/retry/reconcile/recovery, channel sync queueing and resumable tasks. Connector contracts in `class-osh-connectors.php` are unchanged.
- Every `admin_post_osh_*` handler wrapper still calls `guard()` (directly or through the guarded shared channel helper); AJAX handlers and capability checks are unchanged.

## Audit trail
- `OSH_Plugin::audit()` recursively scrubs sensitive keys (`token`, `password`, `secret`, API keys, authorization, cookies) and token/Bearer/encrypted-envelope patterns before persisting JSON details, and caps long strings.
- Channel job outcomes add product-scoped events: `channel_published`, `channel_publish_failed`, `channel_synced`, `channel_sync_failed`, `channel_message_deleted`, `channel_message_delete_failed`, each with channel/job/product/variation/status.
- State transitions are recorded once per real change as `channel_state_changed` (`from`/`to`), while retries wait without duplicate final-outcome rows. Queue cancellation (`job_cancelled`), crash recovery (`jobs_marked_unknown`) and product-delete unpublish queueing (`channel_unpublish_queued`) are audited too.
- `job_processed` and `job_reconciled` retain job rows while adding channel/product/variation identifiers. Reports page renders the latest 50 audit events with translated labels, user, object and sanitized details.

## Distribution and i18n
- Runtime package whitelist: `omniseller-hub.php`, `uninstall.php`, `readme.txt`, `LICENSE`, `includes/`, `assets/`, `languages/`. Tests, docs (`*.md`), `vendor/`, `bin/`, `dist/` and hidden files are excluded by `bin/build-plugin.sh`; the ZIP and `.sha256` are deterministic under `build/`.
- `load_plugin_textdomain('omniseller-hub', false, dirname(plugin_basename(OSH_FILE)) . '/languages')` runs in `init()`. `bin/build-pot.php` extracts all gettext calls for the `omniseller-hub` domain from the runtime PHP files (including JavaScript strings prepared via PHP gettext calls) into `languages/omniseller-hub.pot`; `composer pot:check` enforces freshness. Every fixed Persian UI string in PHP/JS/HTML is wrapped with the plugin gettext domain and covered by complete English PO/MO catalogs (see `docs/DEVELOPER.md`).
- Release automation lives in `.github/workflows/release.yml` (tag `v*` or manual dispatch): verify version match, run `composer check`, validate ZIP/checksum/package list, then `gh release create`. It never deploys to a server.

## Tables (prefix `wp_osh_`)
- `channels` per-channel settings (messenger token encrypted, chat id) and status.
- `audit` every privileged operation with user id and JSON details.
- `jobs` outbound channel operations with status/attempts/error.
- `inventory` central stock per product/variation with reservations; the `warehouse` column stays for historical secondary rows, which are no longer created or adjusted.
- `reservations` holds per order line; new holds only target `main`, while legacy secondary rows remain readable and releasable.
- `stock_ledger` append-only movements (opening, sync, repair, adjust, reserve, release).
- `channel_allocations` is a retired historical table only: no runtime code reads or writes it and it no longer gates publishing.
- `price_history`, `batches`, `batch_items` pricing history and durable jobs.
- `campaigns`, `campaign_products` scheduled discounts and their targets.
- `market_rates`, `product_market`, `price_rules`, `channel_prices`, `rules` pricing and automation data.
- `templates` editable publication texts (`is_system` rows can be restored, custom rows deleted) with optional per-channel scope.
- `channel_product_state` last confirmed remote message id/kind and fingerprint per product/channel.

## Inventory source of truth
1. WooCommerce owns physical stock for the single central warehouse (`main`). Direct admin changes go through `wc_update_product_stock()`/`OSH_Inventory::adjustWooStock()`; stock-change hooks mirror the value into `inventory`. The plugin never offers a direct stock write that bypasses WooCommerce.
2. Multi-warehouse operations are retired: there is no secondary-warehouse UI, no `adjustStock()` API and no warehouse selector. `syncProduct()`/`syncAll()` only mirror `main`, and `reserve()` stores new holds only in `main`.
3. A paid order deducts stock once in WooCommerce. OmniSeller's `woocommerce_reduce_order_stock` listener only retires matching pre-existing holds, so the same units are never counted twice.
4. Cancel/failure releases holds. Refunds release only the refunded quantity per line (`releaseItems()`); `reconcileOrder()` retires holds Woo has already consumed. Release helpers also clean active holds left on legacy secondary rows, marking reservation rows `released` and zeroing `reserved` without deleting the historical inventory/reservation rows. Every change writes a `stock_ledger` row in the same transaction.

## Batch queue
- Bulk price changes from the pricing page are queued as `price` batches instead of being written inline; the preview remains read-only.
- `OSH_Batches` creates a batch and its items in one transaction.
- Each item runs in `OSH_DB::transaction()`: it locks the Woo regular-price row, applies the price, writes history and marks the item done before commit. A crash leaves either the full result or a retryable item.
- An atomic `UPDATE ... WHERE status = 'pending' OR stale` is the worker lock. A second worker cannot process the same batch.
- Transient failures retry with backoff (60/300/900s, filterable); exhausted items become a dead letter that an admin can requeue.
- Counters are always recomputed from items. `recover()` requeues crashed workers and pending batches whose scheduled action disappeared.
- Action Scheduler is used when present; otherwise a single WP-Cron event, never a recursive in-request loop.

## Product media
- `OSH_Media::mediaFor($product)` is the single source of truth for a channel message: valid video wins, otherwise a valid raster photo, otherwise plain text. Invalid media never blocks the text fallback; it produces a clear warning shown in product details, readiness and previews.
- Photos must be real JPG/PNG/WebP attachments (magic-byte check via `getimagesize`). SVG placeholders and other formats are never sent to `sendPhoto`; Telegram/Bale would reject them with HTTP 400. Videos must be real MP4/M4V/MOV/WEBM attachments (header sniffing) or direct `http(s)` file links ending in those extensions; video page links such as YouTube/Aparat are rejected.
- Photo source of truth is the WooCommerce featured image (`_thumbnail_id`). Video uses `_osh_video_url` or `_osh_video_id`; saving one clears the other, and removal is an explicit manager choice. Uploads go through the WordPress media library behind capability, nonce, size/type validation and audit (`product_media_saved` / `product_media_rejected`).
- Caption limit is 1024 with photo/video and 4096 for plain text, selected from the resolved mode.
- Published remote messages remember their media identity per channel in `_osh_remote_media_<channel>`. Sync edits captions for photo/video (`editMessageCaption`) or text (`editMessageText`). If the local mode or media identity differs from the published message, sync fails honestly with `media_changed` and keeps the published state/drift visible; the plugin never silently deletes or reposts. The manager must remove the old post and publish again.
- Publish falls back once from photo/video to plain text only on a definitive media rejection (HTTP 400/413/415/422, not ambiguous/retryable). Ambiguous outcomes never fallback. A response with HTTP 200 but `ok:false` or non-JSON is classified as a failure.

## Channel pricing
- Rule precedence is lexicographic: product rule, then category rule, then general rule; numeric priority only breaks ties inside one level; newest id breaks a full tie (`OSH_Pricing::bestRule()`).
- Channel prices are independent of WooCommerce and are never derived from a missing WooCommerce price.

## Sync center
- `pageSync()` is read-only evidence: per-channel last real success, queue counts, inventory vs Woo, reservation counters, stale workers, blocked campaigns and invalid channel prices.
- A channel is never shown as connected because a token exists; Telegram stays "configured, unconfirmed" until a successful job exists.
- Actions are separate testable methods behind nonce+capability handlers: `syncRepair()` (only divergent rows, ledgered), `syncRetryJobs()` (dead letters only), `syncRecover()` (stale workers; ambiguous sends stay failed for review).

## Campaigns
- One targeting function (`OSH_Campaigns::targetKeys()`) expands a campaign to `product:variation` keys. A category filters the selection, and a selected variation overrides its parent, matching what `targets()` applies.
- Conflict means: overlapping dates, at least one shared channel, and at least one shared item. Category-only campaigns are expanded, so they are no longer invisible to the check.
- Policy is explicit no-stacking: applying a conflicting campaign is refused. A scheduled campaign that cannot start becomes `blocked`; it is retried every five minutes while its window is open and applies when the conflict ends.
- The campaign table uses the same pairwise engine for its warning column.

## Channel jobs
- `jobs` rows are claimed with one conditional `UPDATE` (`pending` -> `running`), so concurrent workers cannot both send.
- A successful send stores Telegram's `message_id` in `external_id`; a job with an external id is never sent again.
- 429/5xx responses retry with backoff (using `retry_after` for 429). Permanent 4xx errors and unknown actions become dead letters.
- Timeouts are ambiguous: the request may have reached the channel, so they are marked failed for manual review instead of being resent. The reports page can requeue a dead letter after an operator checks the channel.
- A crashed `running` job older than 15 minutes is marked failed with an explicit warning, never silently resent.

## Upgrades
- `OSH_Upgrades::ensure()` runs after WooCommerce registers product types (`init` priority 20) and before admin menus.
- It takes a connection-owned `GET_LOCK`, checks `osh_db_version`, runs numbered steps, and only then checkpoints the version.
- Failures leave the old version, set `osh_upgrade_failure` with a retry time, and stop plugin operations. DDL is not transactional, so each step is idempotent and a dry `dbDelta` pass must converge before a checkpoint.
- A newer database version than the plugin is refused (no downgrade).

## Flows
1. Admin action -> `guard()` (capability + nonce) -> domain work -> `audit()` -> redirect with a real notice.
2. Pricing: WooCommerce CRUD (`wc_get_products`, `$product->save()`), pure math in `OSH_Pricing`.
3. Messengers (Telegram and Bale): token decrypted at use time, `wp_remote_post` to the messenger host, result stored in `jobs` and `channel_product_state`.

## Publication templates
- `OSH_Templates` stores plain text only. `sanitizeBody()` removes tags, shortcodes and control characters; there is no PHP, HTML, JavaScript or remote AI call.
- `render()` resolves an allowlisted token set from the live `WC_Product`: title, descriptions, channel price, valid previous price/discount, stock, SKU, categories, attributes (all or `{attribute:slug}`), brand, link, shop name, CTA, hashtags and campaign data.
- Unknown tokens fail the render. A line whose only value is empty is removed, so missing data never prints `NULL`, a placeholder or an invented price.
- `renderFitted()` tries the real API limit: 1024 characters for a photo caption, 4096 for a text message. It removes optional sections in a documented order and returns an explicit error instead of silently cutting the text.
- The template is resolved in this order: explicit request -> per-product meta -> per-channel default -> shared `standard`. Per-product caption meta overrides only that product.
- `queueChannelSync` and campaign apply/end rely on the state fingerprint, which includes channel price, template and caption, so a published post becomes stale when its real inputs change.

## Source attribution
- Every rendered `{link}` is the exact product permalink plus `utm_source`, `utm_medium`, `osh_channel`, `osh_product` and an optional `osh_campaign`.
- `OSH_Tracking::capture()` accepts only `telegram`/`bale` from `osh_channel` and stores it in the WooCommerce session and a first-party HttpOnly cookie; arbitrary UTM values are not trusted.
- Checkout copies the source once to `_osh_order_source` (classic `woocommerce_checkout_create_order` and Store API meta hook). An existing source is never overwritten. No attribution stays `unknown` in reports.
- `salesReport()` groups eligible orders by source and currency. It reports attributed orders, not clicks or visits; no click stream is recorded.
- The reports page shows Telegram/Bale rows next to website/other/unknown, labelled as attributed orders.

## Retired channel allocations
- Multi-warehouse stock and per-channel stock allocation are out of scope and retired as of 1.16.0. The `OSH_Allocations` class, its admin handlers/forms/table rows and the allocation gates in `canPublish()` were removed.
- `channel_allocations` and historical secondary-warehouse rows are retained unchanged for upgrade/audit safety. They are not read for publish readiness, inventory summaries or sync-center conflicts and no new rows are written.
- Historical audit actions `allocation_set` and `allocation_removed` keep their labels so old audit records stay legible. `uninstall.php` still lists `channel_allocations` in the explicit opt-in full cleanup.

## Reports
- `reportFilters()` is the single validator for the page and the CSV export: dates must be `Y-m-d`, reversed ranges are swapped, invalid input falls back to the last 30 days, and a range is capped at 366 days.
- Aggregates (price changes, batches, jobs) are bounded to the selected range and optional channel; the channel-price snapshot is labelled as current state.
- The CSV export streams a UTF-8 BOM file, is capability+nonce guarded, and is audited.

## Admin UI
- One shell (`shell()`) renders an RTL sidebar on desktop and a horizontal scrollable nav below 960px.
- `assets/admin.css` is a scoped design system (`.osh-wrap`): local Vazirmatn, navy sidebar, flat surfaces, semantic status colors. Fonts and their OFL license live in `assets/fonts/`.
- The pricing page includes a paginated catalog table (search/filter) that is read-only; bulk changes still go through the existing price form.
- Navigation uses Dashicons, not emoji; the dashboard surfaces actionable counts that link to the owning page.
- Channel state on the dashboard comes from `OSH_Connector_Registry`, never from the `channels.status` column.
- Out-of-stock counts use WooCommerce's `wc_product_meta_lookup` table instead of loading every product id.

## Connector contract
- `includes/class-osh-connectors.php` defines `OSH_Connector_Contract` with `key()`, `label()`, `capabilities()`, `status()`, `test()` and `deliver()`.
- `OSH_Messaging_Connector` owns the Telegram-compatible transport (send, edit, verification) and each messenger supplies only its API host, label and storage key.
- `OSH_Connector_Registry` holds the built-ins (WooCommerce, Telegram, Bale) and exposes `register()` so an add-on can add a channel from server-side PHP on `init`.
- `status()` returns `configured` separately from `verified`. Verified requires real evidence (a successful job or a working native integration), never the presence of a secret.
- Jobs dispatch through `deliver()`; unsupported actions fail explicitly instead of succeeding by default.

## Decisions
- Server-rendered admin pages (fast on shared hosting, no SPA build step).
- WooCommerce CRUD + HPOS-friendly order reads, with HPOS declared before WooCommerce initializes.
- No forced license server.
