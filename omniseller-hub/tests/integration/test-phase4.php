<?php
/** Phase 4: connector capabilities, Telegram sync/edit, dedupe, idempotency and Unknown. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$product = osh_make_product(['stock' => 6]);
$pid = $product->get_id();
$CP = OSH_Plugin::table('channel_prices');
$wpdb->replace($CP, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 90000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
$J = OSH_Plugin::table('jobs');
$CS = OSH_Plugin::table('channel_product_state');
$jobIds = [];
$telegram = OSH_Plugin::channel('telegram');
$oldSettings = $telegram ? (json_decode((string) $telegram->settings, true) ?: []) : [];
$oldStatus = $telegram->status ?? 'inactive';
try {
    // 1. Capability declarations are explicit and honest.
    $telegramConnector = OSH_Connector_Registry::get('telegram');
    $caps = $telegramConnector->capabilities();
    osh_check('telegram declares publish and sync', in_array('push_product', $caps, true) && in_array('sync_product', $caps, true), $caps);
    osh_check('telegram does not claim order intake', !in_array('pull_orders', $caps, true), $caps);
    osh_check('woocommerce declares catalog', in_array('catalog', OSH_Connector_Registry::get('woocommerce')->capabilities(), true));
    $baleConnector = OSH_Connector_Registry::get('bale');
    osh_check('bale is registered', $baleConnector !== null);
    osh_check('bale declares the same publish/sync capabilities as telegram', $baleConnector && $baleConnector->capabilities() === $telegramConnector->capabilities(), $baleConnector ? $baleConnector->capabilities() : null);
    osh_check('retired channel is no longer registered', OSH_Connector_Registry::get('torob') === null);
    osh_check('caption shows availability', str_contains(OSH_Plugin::telegramCaption($product), 'موجود'), OSH_Plugin::telegramCaption($product));

    // 2. Publish records the remote id and message kind.
    $settings = $oldSettings;
    $settings['token'] = OSH_Plugin::encrypt('123456:TESTTOKEN');
    $settings['chat_id'] = '999';
    OSH_Plugin::updateChannel('telegram', $settings, 'active');
    $fake200 = fn () => ['response' => ['code' => 200, 'message' => 'OK'], 'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 321]]), 'headers' => [], 'cookies' => []];
    add_filter('pre_http_request', $fake200, 10, 3);
    $publishId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $pid], 'publish:telegram:' . $pid);
    $jobIds[] = $publishId;
    OSH_Plugin::processJob($publishId);
    remove_filter('pre_http_request', $fake200, 10);
    $state = OSH_Channel_State::get($pid, 0, 'telegram');
    osh_check('publish stores the remote id', $state && $state->remote_id === '321', $state);
    osh_check('publish stores the message kind', $state && $state->remote_kind === 'text', $state->remote_kind ?? null);

    // 3. A product save queues one deduplicated sync.
    $changed = wc_get_product($pid);
    $changed->set_regular_price((string) ((float) $changed->get_regular_price() + 1000));
    $changed->save();
    $syncRows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$J} WHERE dedupe_key = %s AND status = 'pending'", 'sync:telegram:' . $pid));
    osh_check('product save queues a sync', count($syncRows) === 1, count($syncRows));
    $syncId = (int) $syncRows[0]->id;
    $jobIds[] = $syncId;
    osh_check('sync job has a dedupe key', $syncRows[0]->dedupe_key === 'sync:telegram:' . $pid, $syncRows[0]->dedupe_key);
    OSH_Plugin::queueChannelSync($pid);
    $again = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$J} WHERE dedupe_key = %s AND status = 'pending'", 'sync:telegram:' . $pid));
    osh_check('repeated saves do not duplicate the sync', $again === 1, $again);

    // 4. Editing the existing message succeeds and refreshes the fingerprint.
    add_filter('pre_http_request', $fake200, 10, 3);
    OSH_Plugin::processJob($syncId);
    remove_filter('pre_http_request', $fake200, 10);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $syncId));
    $state = OSH_Channel_State::get($pid, 0, 'telegram');
    osh_check('sync job succeeds', $job && $job->status === 'done', $job);
    osh_check('sync keeps the same remote id', $state && $state->remote_id === '321', $state->remote_id ?? null);
    osh_check('sync refreshes the fingerprint', $state && !OSH_Channel_State::drifted($state));

    // 5. "message is not modified" is an idempotent success.
    $changed = wc_get_product($pid);
    $changed->set_regular_price((string) ((float) $changed->get_regular_price() + 1000));
    $changed->save();
    $sync2 = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$J} WHERE dedupe_key = %s AND status = 'pending' ORDER BY id DESC LIMIT 1", 'sync:telegram:' . $pid));
    $jobIds[] = $sync2;
    $notModified = fn () => ['response' => ['code' => 400, 'message' => 'Bad Request'], 'body' => wp_json_encode(['ok' => false, 'description' => 'Bad Request: message is not modified']), 'headers' => [], 'cookies' => []];
    add_filter('pre_http_request', $notModified, 10, 3);
    OSH_Plugin::processJob($sync2);
    remove_filter('pre_http_request', $notModified, 10);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $sync2));
    osh_check('not-modified edit is treated as success', $job && $job->status === 'done', $job->status ?? null);

    // 6. Ambiguous sync becomes Unknown and is reconciled by an operator.
    $changed = wc_get_product($pid);
    $changed->set_regular_price((string) ((float) $changed->get_regular_price() + 1000));
    $changed->save();
    $sync3 = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$J} WHERE dedupe_key = %s AND status = 'pending' ORDER BY id DESC LIMIT 1", 'sync:telegram:' . $pid));
    $jobIds[] = $sync3;
    $timeout = fn () => new WP_Error('http_request_failed', 'cURL error 28: Operation timed out');
    add_filter('pre_http_request', $timeout, 10, 3);
    OSH_Plugin::processJob($sync3);
    remove_filter('pre_http_request', $timeout, 10);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $sync3));
    $state = OSH_Channel_State::get($pid, 0, 'telegram');
    osh_check('ambiguous sync is Unknown', $job && $job->status === 'unknown' && $state->state === 'unknown', [$job->status ?? null, $state->state ?? null]);
    $reconcile = OSH_Plugin::reconcileJob($sync3, 'sent', '321', 'بررسی دستی');
    osh_check('unknown sync can be reconciled', !empty($reconcile['ok']), $reconcile);

    // 7. Deleting a product cancels its queued sync and removes channel state.
    $life = osh_make_product(['stock' => 2]);
    $lifeId = $life->get_id();
    OSH_Channel_State::record($lifeId, 0, 'telegram', 'published', ['remote_id' => '999', 'remote_kind' => 'text', 'fingerprint' => OSH_Channel_State::fingerprint($life)]);
    $lifeJob = OSH_Plugin::enqueue('telegram', 'sync_product', ['product_id' => $lifeId], 'sync:telegram:' . $lifeId);
    $jobIds[] = $lifeJob;
    $life->delete(true);
    $leftJob = $wpdb->get_row($wpdb->prepare("SELECT status FROM {$J} WHERE id = %d", $lifeJob));
    $leftState = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$CS} WHERE product_id = %d", $lifeId));
    osh_check('deleting a product cancels its queued sync', $leftJob && $leftJob->status === 'cancelled', $leftJob->status ?? null);
    osh_check('deleting a product removes channel state', $leftState === 0, $leftState);
} finally {
    remove_all_filters('pre_http_request');
    OSH_Plugin::updateChannel('telegram', $oldSettings, $oldStatus);
    foreach ($jobIds as $jobId) {
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_job', [$jobId], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_job', [$jobId]);
        $wpdb->delete($J, ['id' => $jobId]);
    }
    $wpdb->delete($CS, ['product_id' => $pid]);
    $wpdb->delete($CP, ['product_id' => $pid]);
    $p = wc_get_product($pid);
    if ($p) {
        $p->delete(true);
    }
}
osh_summary();
