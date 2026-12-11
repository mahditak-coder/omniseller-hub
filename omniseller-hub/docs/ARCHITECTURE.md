# Architecture

## Layers
- `omniseller-hub.php` bootstrap: constants, activation (dbDelta), admin menu, handlers, Torob endpoint.
- `includes/class-osh-pricing.php` pure pricing domain (unit tested, no WordPress dependency in tests).
- `assets/admin.css` design system for the admin UI.

## Tables (prefix `wp_osh_`)
- `channels` per-channel settings (Telegram token encrypted, chat id) and status.
- `audit` every privileged operation with user id and JSON details.
- `jobs` outbound channel operations with status/attempts/error.
- `inventory` central stock per product/variation/warehouse with reservations.

## Flows
1. Admin action -> `guard()` (capability + nonce) -> domain work -> `audit()` -> redirect with a real notice.
2. Pricing: WooCommerce CRUD (`wc_get_products`, `$product->save()`), pure math in `OSH_Pricing`.
3. Telegram: token decrypted at use time, `wp_remote_post`, result stored in `jobs`.
4. Torob: signed-key RSS endpoint reading published products with price and image.

## Extension contract (planned)
`connect()`, `testConnection()`, `pushProduct()`, `pushPrice()`, `pushStock()`, `pullOrders()`, `capabilities()` per channel class.

## Decisions
- Server-rendered admin pages (fast on shared hosting, no SPA build step).
- WooCommerce CRUD + HPOS-friendly order reads.
- No forced license server.
