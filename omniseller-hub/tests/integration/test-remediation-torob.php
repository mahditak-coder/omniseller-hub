<?php
/** RC remediation P0: Torob deprecation/gating preserves data, default 410, rate limit/cache/no option writes, truthful page. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$CP = OSH_Plugin::table('channel_prices');
$CA = OSH_Plugin::table('channel_allocations');
$CS = OSH_Plugin::table('channel_product_state');
$H = OSH_Plugin::table('price_history');
$suffix = wp_generate_password(6, false);
$productIds = [];
$attachmentIds = [];
$oldOptions = [];
foreach (['osh_torob_feed_enabled', 'osh_feed_key', 'osh_feed_last_build', 'osh_feed_last_pages', 'osh_feed_last_items'] as $option) {
    $oldOptions[$option] = get_option($option, null);
}
$oldGet = $_GET;
$oldServer = $_SERVER;

try {
    $imageId = wp_insert_attachment([
        'post_title' => 'OSHR Torob Image ' . $suffix,
        'post_mime_type' => 'image/jpeg',
        'post_status' => 'inherit',
    ]);
    if ($imageId && !is_wp_error($imageId)) {
        $attachmentIds[] = (int) $imageId;
        update_post_meta((int) $imageId, '_wp_attached_file', '2026/12/oshr-' . $suffix . '.jpg');
    }
    $makeTorobProduct = static function (string $label, int $stock, string $stockStatus, float $price) use (&$productIds, $imageId, $wpdb, $CP, $suffix): int {
        $product = osh_make_product(['name' => 'OSHR Torob ' . $label . ' ' . $suffix, 'regular_price' => 100000, 'stock' => $stock]);
        $product->set_stock_status($stockStatus);
        if ($imageId && !is_wp_error($imageId)) {
            $product->set_image_id((int) $imageId);
        }
        $product->save();
        $pid = $product->get_id();
        $productIds[] = $pid;
        $wpdb->replace($CP, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'torob', 'price' => $price, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
        return $pid;
    };
    $includedName = 'OSHR Torob Included ' . $suffix;
    $includedPid = $makeTorobProduct('Included', 5, 'instock', 51000);
    global $wpdb;
    $includedPost = get_post($includedPid);
    if ($includedPost) {
        wp_update_post(['ID' => $includedPid, 'post_title' => $includedName]);
    }
    $outPid = $makeTorobProduct('Out', 0, 'outofstock', 62000);
    $blockedPid = $makeTorobProduct('Blocked', 5, 'instock', 73000);
    OSH_Channel_State::record($blockedPid, 0, 'torob', 'blocked', ['error' => 'rule:987|soft block test']);
    $wpdb->replace($CA, ['product_id' => $includedPid, 'variation_id' => 0, 'channel_key' => 'torob', 'allocated' => 1, 'updated_at' => current_time('mysql')]);

    // 1. Default is disabled, returns 410 and performs no catalog scan/writes.
    delete_option('osh_torob_feed_enabled');
    update_option('osh_feed_key', 'torob-legacy-' . $suffix, false);
    update_option('osh_feed_last_build', 'sentinel-build', false);
    update_option('osh_feed_last_pages', 77, false);
    update_option('osh_feed_last_items', 88, false);
    $disabled = OSH_Plugin::torobFeedResponse();
    osh_check('Torob feed endpoint is disabled by default with HTTP 410', !OSH_Plugin::torobFeedEnabled() && ($disabled['status'] ?? 0) === 410 && str_contains((string) ($disabled['body'] ?? ''), 'deprecated'), $disabled);

    // 2. Explicit legacy opt-in requires the stored key, supports header auth, rate limits and caching.
    update_option('osh_torob_feed_enabled', 'yes', false);
    $_GET = ['osh_torob_feed' => '1', 'key' => 'wrong-' . $suffix];
    $_SERVER['REMOTE_ADDR'] = '203.0.113.21';
    unset($_SERVER['HTTP_X_OSH_FEED_KEY']);
    $forbidden = OSH_Plugin::torobFeedResponse();
    osh_check('legacy Torob endpoint rejects a wrong key', ($forbidden['status'] ?? 0) === 403, $forbidden);

    $_GET = ['osh_torob_feed' => '1', 'key' => 'torob-legacy-' . $suffix];
    $_SERVER['REMOTE_ADDR'] = '203.0.113.22';
    $allowed = OSH_Plugin::torobFeedResponse();
    osh_check('legacy Torob endpoint serves RSS when explicitly enabled and authorized', ($allowed['status'] ?? 0) === 200 && str_contains((string) ($allowed['headers']['Content-Type'] ?? ''), 'application/rss+xml') && str_contains((string) ($allowed['body'] ?? ''), 'OSHR Torob Included ' . $suffix), mb_substr((string) ($allowed['body'] ?? ''), 0, 300));
    osh_check('legacy Torob endpoint consistently sends no-store cache headers on every response', ($disabled['headers']['Cache-Control'] ?? '') === 'no-store, max-age=0' && ($forbidden['headers']['Cache-Control'] ?? '') === 'no-store, max-age=0' && ($allowed['headers']['Cache-Control'] ?? '') === 'no-store, max-age=0' && !str_contains((string) ($allowed['headers']['Cache-Control'] ?? ''), 'max-age=600'), [$disabled['headers'] ?? null, $forbidden['headers'] ?? null, $allowed['headers'] ?? null]);
    osh_check('legacy feed starts with XML/RSS wrapper', str_starts_with((string) ($allowed['body'] ?? ''), '<?xml version="1.0" encoding="UTF-8"?>') && str_contains((string) ($allowed['body'] ?? ''), '<rss version="2.0">'), mb_substr((string) ($allowed['body'] ?? ''), 0, 120));

    $_GET = ['osh_torob_feed' => '1'];
    $_SERVER['HTTP_X_OSH_FEED_KEY'] = 'torob-legacy-' . $suffix;
    $_SERVER['REMOTE_ADDR'] = '203.0.113.23';
    $headerAuth = OSH_Plugin::torobFeedResponse();
    osh_check('legacy Torob endpoint accepts the key through the X-OSH-Feed-Key header', ($headerAuth['status'] ?? 0) === 200, $headerAuth['status'] ?? null);

    $optionAfter = [
        (string) get_option('osh_feed_last_build'),
        (int) get_option('osh_feed_last_pages'),
        (int) get_option('osh_feed_last_items'),
        (string) get_option('osh_feed_key'),
    ];
    osh_check('feed GET has no persistent option side effects and preserves the stored key', $optionAfter === ['sentinel-build', 77, 88, 'torob-legacy-' . $suffix], $optionAfter);
    $cacheExists = (bool) get_transient('osh_tfc_' . substr(hash('sha256', home_url('/') . '|torob-legacy-' . $suffix), 0, 24));
    osh_check('feed response is cached in a short-lived transient', $cacheExists, $cacheExists);

    $limitFilter = static function () {
        return 2;
    };
    add_filter('osh_torob_rate_limit', $limitFilter, 10, 0);
    $_GET = ['osh_torob_feed' => '1', 'key' => 'torob-legacy-' . $suffix];
    unset($_SERVER['HTTP_X_OSH_FEED_KEY']);
    $_SERVER['REMOTE_ADDR'] = '203.0.113.24';
    $r1 = OSH_Plugin::torobFeedResponse();
    $r2 = OSH_Plugin::torobFeedResponse();
    $r3 = OSH_Plugin::torobFeedResponse();
    remove_filter('osh_torob_rate_limit', $limitFilter, 10);
    osh_check('legacy Torob endpoint enforces a rate limit with Retry-After', ($r1['status'] ?? 0) === 200 && ($r2['status'] ?? 0) === 200 && ($r3['status'] ?? 0) === 429 && ($r3['headers']['Retry-After'] ?? '') === '60', [$r1['status'] ?? null, $r2['status'] ?? null, $r3]);

    // 3. Feed content truthfulness: out-of-stock and soft-blocked products are omitted, price/allocation data is preserved.
    $xml = OSH_Plugin::torobFeedXml();
    osh_check('feed omits out-of-stock products instead of zero stock', !str_contains($xml, 'OSHR Torob Out ' . $suffix) && !str_contains($xml, 'OSHR Torob Out'));
    osh_check('feed omits soft-blocked channel products', !str_contains($xml, 'OSHR Torob Blocked ' . $suffix));
    $preservedPrice = OSH_Plugin::channelPriceRow($outPid, 'torob');
    $preservedBlockedPrice = OSH_Plugin::channelPriceRow($blockedPid, 'torob');
    $preservedAllocation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$CA} WHERE product_id = %d AND channel_key = 'torob'", $includedPid));
    osh_check('Torob price and allocation data remains preserved', $preservedPrice && abs((float) $preservedPrice->price - 62000) < 0.01 && $preservedBlockedPrice && abs((float) $preservedBlockedPrice->price - 73000) < 0.01 && $preservedAllocation && (int) $preservedAllocation->allocated === 1, [$preservedPrice, $preservedBlockedPrice, $preservedAllocation]);

    // 4. Deprecated page wording, no key exposure, no rebuild button misleading action.
    $_GET = ['page' => 'osh-torob'];
    ob_start();
    OSH_Plugin::pageTorob();
    $html = (string) ob_get_clean();
    osh_check('Torob page declares deprecation/out-of-v1 scope and truthful out-of-stock behavior', str_contains($html, 'منسوخ') && str_contains($html, 'خارج از محدوده نسخه ۱') && str_contains($html, 'ناموجود') && !str_contains($html, 'در فید با موجودی صفر') && !str_contains($html, 'Warning:') && !str_contains($html, 'Fatal error'), mb_substr($html, 0, 240));
    osh_check('Torob page never exposes the feed key or feed URL and has no misleading rebuild button', !str_contains($html, 'torob-legacy-' . $suffix) && !str_contains($html, 'osh_torob_feed=1') && !str_contains($html, 'osh_sync_inventory'), mb_substr($html, 0, 240));
    $source = (string) file_get_contents(OSH_DIR . 'omniseller-hub.php');
    $pageBody = osh_method_body($source, 'pageTorob') ?? '';
    osh_check('Torob page no longer caps out-of-stock count with limit 5', !preg_match("/'limit'\\s*=>\\s*5/", $pageBody));
} finally {
    remove_all_filters('osh_torob_rate_limit');
    $_GET = $oldGet;
    $_SERVER = $oldServer;
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_osh_tfc_%' OR option_name LIKE '_transient_timeout_osh_tfc_%' OR option_name LIKE '_transient_osh_tr_%' OR option_name LIKE '_transient_timeout_osh_tr_%' OR option_name = '_transient_osh_torob_feed_last' OR option_name = '_transient_timeout_osh_torob_feed_last'");
    foreach ($productIds as $productId) {
        $wpdb->delete($CS, ['product_id' => $productId]);
        $wpdb->delete($CP, ['product_id' => $productId]);
        $wpdb->delete($CA, ['product_id' => $productId]);
        $wpdb->delete($H, ['product_id' => $productId]);
        $product = wc_get_product($productId);
        if ($product) {
            $product->delete(true);
        }
    }
    foreach ($attachmentIds as $attachmentId) {
        wp_delete_attachment($attachmentId, true);
    }
    foreach ($oldOptions as $option => $value) {
        if ($value === null) {
            delete_option($option);
        } else {
            update_option($option, $value, false);
        }
    }
}
osh_summary();
