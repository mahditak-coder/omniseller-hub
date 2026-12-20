<?php
/** Phase 2: canonical manual orders, source attribution, channel state and stock lifecycle. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();

global $wpdb;
$product = osh_make_product(['stock' => 10]);
$pid = $product->get_id();
$CP = OSH_Plugin::table('channel_prices');
$wpdb->replace($CP, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 90000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
$orders = [];
$jobIds = [];
$telegram = OSH_Plugin::channel('telegram');
$oldSettings = $telegram ? (json_decode((string) $telegram->settings, true) ?: []) : [];
$oldStatus = $telegram->status ?? 'inactive';
$reservations = OSP_Res();
try {
    $expectLegacy = getenv('OSH_EXPECT_LEGACY_ORDERS') === '1';
    osh_check($expectLegacy ? 'legacy order storage is active for Phase 2 order tests' : 'HPOS is enabled for Phase 2 order tests', $expectLegacy ? !osh_hpos_enabled() : osh_hpos_enabled(), $expectLegacy ? 'HPOS must be disabled for this run' : 'HPOS must be enabled');

    // 1. A manual phone order is a canonical WooCommerce order with attribution.
    $manual = OSH_Orders::createManual([
        'source' => 'phone', 'customer' => 'مشتری تلفنی', 'phone' => '09120000000',
        'product_id' => $pid, 'variation_id' => 0, 'qty' => 2, 'status' => 'processing', 'note' => 'تست Phase 2',
    ]);
    osh_check('manual order is created', !empty($manual['ok']) && $manual['order_id'] > 0, $manual);
    $order = wc_get_order($manual['order_id']);
    $orders[] = $order;
    osh_check('manual order keeps its source', OSH_Orders::source($order) === 'phone', OSH_Orders::source($order));
    $item = array_values($order->get_items())[0];
    osh_check('manual order contains the product', (int) $item->get_quantity() === 2);
    osh_check('processing reduces Woo stock once', (int) wc_get_product($pid)->get_stock_quantity() === 8, wc_get_product($pid)->get_stock_quantity());
    $mainQty = (int) $wpdb->get_var($wpdb->prepare("SELECT qty FROM " . OSH_Plugin::table('inventory') . " WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'", $pid));
    osh_check('central main row follows Woo', $mainQty === 8, $mainQty);
    $order->update_status('completed');
    osh_check('completed does not deduct a second time', (int) wc_get_product($pid)->get_stock_quantity() === 8, wc_get_product($pid)->get_stock_quantity());
    $order->update_status('pending');
    osh_check('pending restores Woo stock', (int) wc_get_product($pid)->get_stock_quantity() === 10, wc_get_product($pid)->get_stock_quantity());

    // 2. Native checkout orders without a first-party marker stay unknown.
    $checkout = wc_create_order(['status' => 'pending']);
    OSH_Orders::tagCheckout($checkout);
    osh_check('checkout without a channel stays unknown rather than being guessed', OSH_Orders::source($checkout) === '', OSH_Orders::source($checkout));
    $checkout->delete(true);

    // 3. Restoring stock releases remaining holds, including a preserved legacy secondary-warehouse hold.
    $order2 = wc_create_order(['status' => 'pending']);
    $order2->add_product(wc_get_product($pid), 1);
    $order2->calculate_totals();
    $order2->save();
    $order2->update_status('processing');
    $orders[] = $order2;
    $legacyWh = 'phase2_wh';
    $inventoryTable = OSH_Plugin::table('inventory');
    $wpdb->insert($inventoryTable, ['product_id' => $pid, 'variation_id' => 0, 'warehouse' => $legacyWh, 'qty' => 3, 'reserved' => 2, 'updated_at' => current_time('mysql')]);
    $wpdb->insert($reservations, ['order_id' => $order2->get_id(), 'product_id' => $pid, 'variation_id' => 0, 'warehouse' => $legacyWh, 'qty' => 2, 'status' => 'reserved', 'created_at' => current_time('mysql')]);
    osh_check('legacy secondary hold exists before restore', (int) $wpdb->get_var($wpdb->prepare("SELECT reserved FROM {$inventoryTable} WHERE product_id = %d AND variation_id = 0 AND warehouse = %s", $pid, $legacyWh)) === 2);
    $order2->update_status('pending');
    $holdRow = $wpdb->get_row($wpdb->prepare("SELECT qty, status FROM {$reservations} WHERE order_id = %d AND warehouse = %s", $order2->get_id(), $legacyWh));
    $whReserved = (int) $wpdb->get_var($wpdb->prepare("SELECT reserved FROM {$inventoryTable} WHERE product_id = %d AND variation_id = 0 AND warehouse = %s", $pid, $legacyWh));
    osh_check('restoring stock releases the legacy hold and preserves its rows', $holdRow && $holdRow->status === 'released' && $whReserved === 0, [$holdRow, $whReserved]);

    // 4. A refund with restock increases stock and the central row follows.
    $order3 = wc_create_order(['status' => 'pending']);
    $order3->add_product(wc_get_product($pid), 2);
    $order3->calculate_totals();
    $order3->save();
    $order3->update_status('processing');
    $orders[] = $order3;
    $beforeRefund = (int) wc_get_product($pid)->get_stock_quantity();
    $refundItemId = array_key_first($order3->get_items());
    $refund = wc_create_refund(['order_id' => $order3->get_id(), 'amount' => 1000, 'line_items' => [$refundItemId => ['qty' => 1, 'refund_total' => 1000]], 'restock_items' => true]);
    $afterRefund = (int) wc_get_product($pid)->get_stock_quantity();
    $mainAfterRefund = (int) $wpdb->get_var($wpdb->prepare("SELECT qty FROM " . OSH_Plugin::table('inventory') . " WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'", $pid));
    osh_check('restocked refund increases stock by one', !is_wp_error($refund) && $afterRefund === $beforeRefund + 1, [$beforeRefund, $afterRefund]);
    osh_check('central row follows the refund', $mainAfterRefund === $afterRefund, [$mainAfterRefund, $afterRefund]);

    // 5. Channel product state records outcomes and detects drift.
    $record = OSH_Channel_State::record($pid, 0, 'telegram', 'queued', ['fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($pid))]);
    $state = OSH_Channel_State::get($pid, 0, 'telegram');
    osh_check('channel state is recorded', $record && $state && $state->state === 'queued', $state);
    osh_check('channel state appears in the summary', (bool) array_filter(OSH_Channel_State::summary(), fn ($row) => $row->channel_key === 'telegram'), OSH_Channel_State::summary());

    // 6. A publish job records the remote id, and a later price change is drift.
    $settings = $oldSettings;
    $settings['token'] = OSH_Plugin::encrypt('123456:TESTTOKEN');
    $settings['chat_id'] = '999';
    OSH_Plugin::updateChannel('telegram', $settings, 'active');
    $fake200 = fn () => ['response' => ['code' => 200, 'message' => 'OK'], 'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 777]]), 'headers' => [], 'cookies' => []];
    add_filter('pre_http_request', $fake200, 10, 3);
    $jobId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $pid]);
    $jobIds[] = $jobId;
    OSH_Plugin::processJob($jobId);
    remove_filter('pre_http_request', $fake200, 10);
    $state = OSH_Channel_State::get($pid, 0, 'telegram');
    osh_check('publish job marks the channel published', $state && $state->state === 'published' && $state->remote_id === '777', $state);
    osh_check('published state is confirmed', $state && $state->last_confirmed_at !== null);
    $changed = wc_get_product($pid);
    $changed->set_regular_price((string) ((float) $changed->get_regular_price() + 1000));
    $changed->save();
    osh_check('later product change is detected as drift', OSH_Channel_State::drifted($state));

    // 7. An ambiguous timeout is recorded as unknown, not retried blindly.
    $timeout = fn () => new WP_Error('http_request_failed', 'cURL error 28: Operation timed out');
    add_filter('pre_http_request', $timeout, 10, 3);
    $job2 = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $pid]);
    $jobIds[] = $job2;
    OSH_Plugin::processJob($job2);
    remove_filter('pre_http_request', $timeout, 10);
    $state = OSH_Channel_State::get($pid, 0, 'telegram');
    osh_check('ambiguous timeout is marked unknown', $state && $state->state === 'unknown', $state);
} finally {
    remove_all_filters('pre_http_request');
    OSH_Plugin::updateChannel('telegram', $oldSettings, $oldStatus);
    foreach ($jobIds as $jobId) {
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_job', [$jobId], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_job', [$jobId]);
        $wpdb->delete(OSH_Plugin::table('jobs'), ['id' => $jobId]);
    }
    $wpdb->delete(OSH_Plugin::table('channel_product_state'), ['product_id' => $pid]);
    $wpdb->delete($CP, ['product_id' => $pid]);
    foreach ($orders as $savedOrder) {
        osh_delete_order($savedOrder);
    }
    $wpdb->delete($reservations, ['warehouse' => 'phase2_wh']);
    $wpdb->delete(OSH_Plugin::table('inventory'), ['warehouse' => 'phase2_wh']);
    $wpdb->delete($reservations, ['product_id' => $pid]);
    $wpdb->delete(OSH_Plugin::table('inventory'), ['product_id' => $pid]);
    $p = wc_get_product($pid);
    if ($p) {
        $p->delete(true);
    }
}
function OSP_Res(): string
{
    return OSH_Plugin::table('reservations');
}
osh_summary();
