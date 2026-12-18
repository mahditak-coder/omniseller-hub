<?php
/**
 * Channel-source tracking: direct UTM links, first-party capture, order
 * attribution (classic + Store API), no overwrite and reporting separation.
 */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

$createdProducts = [];
$createdOrders = [];
$oldCookies = $_COOKIE;
$oldSession = null;
$hasSession = function_exists('WC') && WC()->session;
if ($hasSession) {
    $oldSession = [
        OSH_Tracking::SESSION_KEY => WC()->session->get(OSH_Tracking::SESSION_KEY, ''),
        OSH_Tracking::CAMPAIGN_SESSION_KEY => WC()->session->get(OSH_Tracking::CAMPAIGN_SESSION_KEY, 0),
    ];
}

$makeProduct = static function (): WC_Product {
    $product = new WC_Product_Simple();
    $product->set_name('OSH Tracking ' . wp_generate_password(6, false));
    $product->set_regular_price('150000');
    $product->set_manage_stock(true);
    $product->set_stock_quantity(20);
    $product->set_status('publish');
    $product->save();
    return wc_get_product($product->get_id());
};

try {
    $product = $makeProduct();
    $createdProducts[] = $product->get_id();
    $pid = $product->get_id();

    // 1. Links point at the exact product with channel attribution.
    $telegram = OSH_Tracking::link($product, 'telegram', ['campaign' => 12]);
    $bale = OSH_Tracking::link($pid, 'bale');
    $telegramArgs = [];
    $baleArgs = [];
    parse_str((string) parse_url($telegram, PHP_URL_QUERY), $telegramArgs);
    parse_str((string) parse_url($bale, PHP_URL_QUERY), $baleArgs);
    osh_check('telegram link is the exact product permalink', parse_url($telegram, PHP_URL_PATH) === parse_url(get_permalink($pid), PHP_URL_PATH) && (int) ($telegramArgs['osh_product'] ?? 0) === $pid, $telegram);
    osh_check('telegram link carries UTM source, channel and product', ($telegramArgs['utm_source'] ?? '') === 'telegram' && ($telegramArgs['osh_channel'] ?? '') === 'telegram' && (int) ($telegramArgs['osh_product'] ?? 0) === $pid, $telegramArgs);
    osh_check('campaign id is attached only when provided', (int) ($telegramArgs['osh_campaign'] ?? 0) === 12 && !isset($baleArgs['osh_campaign']), [$telegramArgs, $baleArgs]);
    osh_check('bale link carries its own source, not telegram', ($baleArgs['utm_source'] ?? '') === 'bale' && ($baleArgs['osh_channel'] ?? '') === 'bale', $baleArgs);
    $plain = OSH_Tracking::link($product, 'torob');
    osh_check('a retired/unknown channel produces no fake attribution', !str_contains($plain, 'osh_channel') && !str_contains($plain, 'utm_source'), $plain);
    osh_check('tracking class stores no IP address or user agent', !str_contains((string) file_get_contents(OSH_DIR . 'includes/class-osh-tracking.php'), 'REMOTE_ADDR') && !str_contains((string) file_get_contents(OSH_DIR . 'includes/class-osh-tracking.php'), 'HTTP_USER_AGENT'));

    // 2. A valid cookie is read back; invalid or missing stays unknown.
    unset($_COOKIE[OSH_Tracking::COOKIE], $_COOKIE[OSH_Tracking::CAMPAIGN_COOKIE]);
    if ($hasSession) {
        WC()->session->set(OSH_Tracking::SESSION_KEY, '');
        WC()->session->set(OSH_Tracking::CAMPAIGN_SESSION_KEY, 0);
    }
    osh_check('without any marker the source stays unknown', OSH_Tracking::source() === '');
    $_COOKIE[OSH_Tracking::COOKIE] = 'telegram';
    $_COOKIE[OSH_Tracking::CAMPAIGN_COOKIE] = '34';
    osh_check('a first-party cookie yields the real channel', OSH_Tracking::source() === 'telegram');
    osh_check('the campaign cookie is read as a positive integer', OSH_Tracking::campaign() === 34);
    $_COOKIE[OSH_Tracking::COOKIE] = 'torob';
    osh_check('an invalid channel cookie is never treated as telegram or bale', OSH_Tracking::source() === '');
    $_COOKIE[OSH_Tracking::COOKIE] = ['telegram'];
    $_COOKIE[OSH_Tracking::CAMPAIGN_COOKIE] = ['34'];
    osh_check('array-shaped tracking cookies stay unknown', OSH_Tracking::source() === '' && OSH_Tracking::campaign() === 0);
    $_COOKIE[OSH_Tracking::COOKIE] = 'bale';
    osh_check('bale is accepted as a first-party source', OSH_Tracking::source() === 'bale');

    // 3. Orders are tagged once; an explicit source is never overwritten.
    $orderTelegram = wc_create_order();
    $createdOrders[] = $orderTelegram;
    $_COOKIE[OSH_Tracking::COOKIE] = 'telegram';
    $_COOKIE[OSH_Tracking::CAMPAIGN_COOKIE] = '34';
    OSH_Tracking::tagOrder($orderTelegram);
    osh_check('checkout order receives the landing channel', OSH_Orders::source($orderTelegram) === 'telegram', OSH_Orders::source($orderTelegram));
    osh_check('campaign is stored beside the source', (int) $orderTelegram->get_meta('_osh_campaign_id') === 34);
    OSH_Orders::setSource($orderTelegram, 'phone');
    OSH_Tracking::tagOrder($orderTelegram);
    osh_check('an existing source is never overwritten by tracking', OSH_Orders::source($orderTelegram) === 'phone');

    $orderUnknown = wc_create_order();
    $createdOrders[] = $orderUnknown;
    unset($_COOKIE[OSH_Tracking::COOKIE], $_COOKIE[OSH_Tracking::CAMPAIGN_COOKIE]);
    if ($hasSession) {
        WC()->session->set(OSH_Tracking::SESSION_KEY, '');
        WC()->session->set(OSH_Tracking::CAMPAIGN_SESSION_KEY, 0);
    }
    OSH_Tracking::tagOrder($orderUnknown);
    osh_check('checkout without a channel stays unknown, never guessed', OSH_Orders::source($orderUnknown) === '', OSH_Orders::source($orderUnknown));

    // 4. Both checkout APIs and the landing capture are wired.
    osh_check('classic checkout tags the order', has_action('woocommerce_checkout_create_order', [OSH_Orders::class, 'tagCheckout']) !== false);
    osh_check('Store API checkout tags the order', has_action('woocommerce_store_api_checkout_order_processed', [OSH_Plugin::class, 'attributeOrder']) !== false);
    $pluginSource = (string) file_get_contents(OSH_FILE);
    $captureHook = "add_action('init', [OSH_Tracking::class, 'capture'], 5);";
    osh_check('landing capture is registered at plugin load, before OSH init priority 20', substr_count($pluginSource, $captureHook) === 1 && strpos($pluginSource, $captureHook) > strpos($pluginSource, 'register_activation_hook'), 'file scope');
    osh_check('landing URLs are captured on init', has_action('init', [OSH_Tracking::class, 'capture']) !== false);

    // 5. Reporting separates Telegram/Bale orders from unknown ones.
    $reportProduct = $product;
    foreach ([['telegram', 154000], ['bale', 205000], ['', 99000]] as [$source, $total]) {
        $order = wc_create_order();
        $order->add_product($reportProduct, 1);
        $order->set_total((float) $total);
        $order->set_status('processing');
        if ($source !== '') {
            OSH_Orders::setSource($order, $source);
        }
        $order->save();
        $createdOrders[] = $order;
    }
    $today = wp_date('Y-m-d');
    $report = OSH_Reports::salesReport($today, $today);
    osh_check('sales report still succeeds for the day', !empty($report['ok']), $report['error'] ?? null);
    osh_check('telegram orders are reported separately', (int) ($report['sources']['telegram']['orders'] ?? 0) >= 1, $report['sources']['telegram'] ?? null);
    osh_check('bale orders are reported separately', (int) ($report['sources']['bale']['orders'] ?? 0) >= 1, $report['sources']['bale'] ?? null);
    osh_check('orders without a source stay in the unknown bucket', (int) ($report['sources']['unknown']['orders'] ?? 0) >= 1, $report['sources']['unknown'] ?? null);
    osh_check('channel totals are per currency, not merged blindly', isset($report['sources']['telegram']['currencies']) && array_sum(array_map(static fn ($row) => (int) $row['orders'], $report['sources']['telegram']['currencies'])) === (int) $report['sources']['telegram']['orders'], $report['sources']['telegram'] ?? null);

    // 6. Source constants are messenger-only where required.
    osh_check('telegram and bale are first-class order sources', in_array('telegram', array_keys(OSH_Orders::SOURCES), true) && in_array('bale', array_keys(OSH_Orders::SOURCES), true));
} finally {
    foreach ($createdOrders as $order) {
        osh_delete_order($order);
    }
    foreach ($createdProducts as $productId) {
        $product = wc_get_product($productId);
        if ($product) {
            $product->delete(true);
        }
    }
    $_COOKIE = $oldCookies;
    if ($hasSession && is_array($oldSession)) {
        WC()->session->set(OSH_Tracking::SESSION_KEY, $oldSession[OSH_Tracking::SESSION_KEY]);
        WC()->session->set(OSH_Tracking::CAMPAIGN_SESSION_KEY, $oldSession[OSH_Tracking::CAMPAIGN_SESSION_KEY]);
    }
}

osh_summary();
