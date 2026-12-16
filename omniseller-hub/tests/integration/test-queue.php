<?php
/** Batch and channel-job queues: retry, dead letter, idempotency, no duplicate apply. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();

global $wpdb;
$productA = osh_make_product(['stock' => 5]);
$productB = osh_make_product(['stock' => 5]);
$a = $productA->get_id();
$b = $productB->get_id();
$oldA = (float) $productA->get_regular_price();
$oldB = (float) $productB->get_regular_price();
$batches = OSH_Plugin::table('batches');
$items = OSH_Plugin::table('batch_items');
$history = OSH_Plugin::table('price_history');
$jobs = OSH_Plugin::table('jobs');
$batchId = '';
$jobIds = [];
add_filter('osh_batch_max_attempts', fn () => 2);
add_filter('osh_batch_backoff', fn () => [0]);
$telegram = OSH_Plugin::channel('telegram');
$oldSettings = $telegram ? (json_decode((string) $telegram->settings, true) ?: []) : [];
$oldStatus = $telegram->status ?? 'inactive';
try {
    $batchId = OSH_Batches::create('integration', [
        ['product_id' => $a, 'variation_id' => 0, 'new_price' => $oldA + 1000],
        ['product_id' => $b, 'variation_id' => 0, 'new_price' => $oldB + 2000],
        ['product_id' => 999999999, 'variation_id' => 0, 'new_price' => 5000],
    ]);
    osh_check('batch is created', $batchId !== '');
    $first = OSH_Batches::process($batchId);
    osh_check('first chunk applies two and retries one', ($first['success'] ?? 0) === 2 && ($first['retrying'] ?? 0) === 1, $first);
    osh_check('price A is applied once', abs((float) wc_get_product($a)->get_regular_price() - ($oldA + 1000)) < 0.01);
    osh_check('history has one row for A', (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$history} WHERE batch_id = %s AND product_id = %d", $batchId, $a)) === 1);
    $second = OSH_Batches::process($batchId);
    $batch = OSH_Batches::get($batchId);
    $bad = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$items} WHERE batch_id = %s AND product_id = 999999999", $batchId));
    osh_check('exhausted item is a dead letter', $bad && $bad->status === 'failed' && (int) $bad->attempts === 2, $bad);
    osh_check('batch counters are exact', $batch->status === 'done' && (int) $batch->success === 2 && (int) $batch->failed === 1 && (int) $batch->total === 3, $batch);
    $noop = OSH_Batches::process($batchId);
    osh_check('a finished batch cannot run again', empty($noop['ok']), $noop);
    osh_check('history is not duplicated', (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$history} WHERE batch_id = %s", $batchId)) === 2);

    // Channel job: 429 retry, then success with an external id, never resent.
    $settings = $oldSettings;
    $settings['token'] = OSH_Plugin::encrypt('123456:TESTTOKEN');
    $settings['chat_id'] = '999';
    OSH_Plugin::updateChannel('telegram', $settings, 'active');
    $wpdb->replace(OSH_Plugin::table('channel_prices'), ['product_id' => $a, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 90000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    $fake429 = fn () => ['response' => ['code' => 429, 'message' => 'Too Many Requests'], 'body' => wp_json_encode(['ok' => false, 'parameters' => ['retry_after' => 1]]), 'headers' => [], 'cookies' => []];
    add_filter('pre_http_request', $fake429, 10, 3);
    $jobId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $a]);
    $jobIds[] = $jobId;
    OSH_Plugin::processJob($jobId);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
    osh_check('429 is retried with a due time', $job->status === 'pending' && (int) $job->attempts === 1 && $job->next_attempt_at !== null, $job);
    remove_filter('pre_http_request', $fake429, 10);
    $wpdb->update($jobs, ['next_attempt_at' => wp_date('Y-m-d H:i:s', time() - 5)], ['id' => $jobId]);
    $fake200 = fn () => ['response' => ['code' => 200, 'message' => 'OK'], 'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 4242]]), 'headers' => [], 'cookies' => []];
    add_filter('pre_http_request', $fake200, 10, 3);
    OSH_Plugin::processJob($jobId);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
    osh_check('success stores the external id', $job->status === 'done' && $job->external_id === '4242', $job);
    OSH_Plugin::processJob($jobId);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
    osh_check('a successful job is never resent', (int) $job->attempts === 2, $job->attempts);
    remove_filter('pre_http_request', $fake200, 10);

    $unknown = OSH_Plugin::enqueue('telegram', 'unknown_action');
    $jobIds[] = $unknown;
    OSH_Plugin::processJob($unknown);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $unknown));
    osh_check('an unknown action fails', $job->status === 'failed' && str_contains((string) $job->error, 'اقدام ناشناخته'), $job);
} finally {
    remove_all_filters('pre_http_request');
    remove_all_filters('osh_batch_max_attempts');
    remove_all_filters('osh_batch_backoff');
    if ($batchId) {
        foreach ($wpdb->get_results($wpdb->prepare("SELECT * FROM {$history} WHERE batch_id = %s", $batchId)) as $row) {
            $item = (int) $row->variation_id ? wc_get_product((int) $row->variation_id) : wc_get_product((int) $row->product_id);
            if ($item && abs((float) $item->get_regular_price() - (float) $row->new_price) < 0.01) {
                $item->set_regular_price((string) $row->old_price);
                $item->save();
            }
        }
        OSH_Batches::cancel($batchId);
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_batch', [$batchId], 'omniseller-hub');
        }
        $wpdb->delete($history, ['batch_id' => $batchId]);
        $wpdb->delete($items, ['batch_id' => $batchId]);
        $wpdb->delete($batches, ['id' => $batchId]);
    }
    foreach ($jobIds as $jobId) {
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_job', [$jobId], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_job', [$jobId]);
        $wpdb->delete($jobs, ['id' => $jobId]);
    }
    OSH_Plugin::updateChannel('telegram', $oldSettings, $oldStatus);
    $wpdb->delete(OSH_Plugin::table('channel_prices'), ['product_id' => $a]);
    $productA->delete(true);
    $productB->delete(true);
}
osh_summary();
