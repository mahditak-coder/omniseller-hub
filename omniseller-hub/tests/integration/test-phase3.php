<?php
/** Phase 3: operation center, correlation/actor, unknown state and reconciliation. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$product = osh_make_product(['stock' => 8]);
$pid = $product->get_id();
$CP = OSH_Plugin::table('channel_prices');
$wpdb->replace($CP, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 90000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
$J = OSH_Plugin::table('jobs');
$B = OSH_Plugin::table('batches');
$BI = OSH_Plugin::table('batch_items');
$CS = OSH_Plugin::table('channel_product_state');
$jobIds = [];
$batchIds = [];
$telegram = OSH_Plugin::channel('telegram');
$oldSettings = $telegram ? (json_decode((string) $telegram->settings, true) ?: []) : [];
$oldStatus = $telegram->status ?? 'inactive';
try {
    // 1. Correlation and actor are recorded for both queues.
    $jobId = OSP_Enqueue('test_operation');
    $jobIds[] = $jobId;
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $jobId));
    osh_check('job has a correlation id', $job && (bool) preg_match('/^op_[a-f0-9]{32}$/', $job->correlation_id), $job->correlation_id ?? null);
    osh_check('job records its actor', $job && (int) $job->actor_id === get_current_user_id(), $job->actor_id ?? null);

    $batchId = OSH_Batches::create('test_operation', [['product_id' => $pid, 'variation_id' => 0, 'new_price' => 101000]]);
    $batchIds[] = $batchId;
    $batch = OSH_Batches::get($batchId);
    osh_check('batch has a correlation id', $batch && (bool) preg_match('/^op_[a-f0-9]{32}$/', $batch->correlation_id), $batch->correlation_id ?? null);
    osh_check('batch records its actor', $batch && (int) $batch->actor_id === get_current_user_id(), $batch->actor_id ?? null);

    // 2. A timeout becomes Unknown, not Failed, and cannot be retried blindly.
    $settings = $oldSettings;
    $settings['token'] = OSH_Plugin::encrypt('123456:TESTTOKEN');
    $settings['chat_id'] = '999';
    OSH_Plugin::updateChannel('telegram', $settings, 'active');
    $timeout = fn () => new WP_Error('http_request_failed', 'cURL error 28: Operation timed out');
    add_filter('pre_http_request', $timeout, 10, 3);
    $unknownJob = OSP_Enqueue('publish_product', ['product_id' => $pid]);
    $jobIds[] = $unknownJob;
    OSH_Plugin::processJob($unknownJob);
    remove_filter('pre_http_request', $timeout, 10);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $unknownJob));
    osh_check('ambiguous send is Unknown', $job && $job->status === 'unknown', $job->status ?? null);
    osh_check('Unknown is not retried blindly', empty(OSH_Plugin::retryJob($unknownJob)['ok']));
    $state = OSH_Channel_State::get($pid, 0, 'telegram');
    osh_check('channel state is Unknown', $state && $state->state === 'unknown', $state->state ?? null);

    // 3. Operator reconciliation is explicit and recorded.
    $reconciled = OSH_Plugin::reconcileJob($unknownJob, 'sent', '555', 'بررسی دستی کانال');
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $unknownJob));
    $state = OSH_Channel_State::get($pid, 0, 'telegram');
    osh_check('reconcile marks it sent', !empty($reconciled['ok']) && $job->status === 'done' && $job->external_id === '555', [$reconciled, $job]);
    osh_check('reconcile records the remote id', $state && $state->state === 'published' && $state->remote_id === '555', $state);
    osh_check('reconciled job cannot be reconciled twice', empty(OSH_Plugin::reconcileJob($unknownJob, 'not_sent')['ok']));

    add_filter('pre_http_request', $timeout, 10, 3);
    $notSentJob = OSP_Enqueue('publish_product', ['product_id' => $pid]);
    $jobIds[] = $notSentJob;
    OSH_Plugin::processJob($notSentJob);
    remove_filter('pre_http_request', $timeout, 10);
    $reconciled2 = OSH_Plugin::reconcileJob($notSentJob, 'not_sent', '', 'پیام در کانال نبود');
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $notSentJob));
    osh_check('reconcile can mark it not sent', !empty($reconciled2['ok']) && $job->status === 'failed', [$reconciled2, $job->status ?? null]);

    // 4. A stale worker is surfaced as Unknown, never silently resent.
    $wpdb->insert($J, ['created_at' => current_time('mysql'), 'channel_key' => 'telegram', 'action' => 'stale', 'payload' => '{}', 'status' => 'running', 'attempts' => 1, 'updated_at' => wp_date('Y-m-d H:i:s', time() - 1000), 'correlation_id' => 'op_stale_test', 'actor_id' => 1]);
    $staleId = (int) $wpdb->insert_id;
    $jobIds[] = $staleId;
    delete_transient('osh_job_recover');
    $recovered = OSH_Plugin::recoverJobs();
    $stale = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $staleId));
    osh_check('stale worker becomes Unknown', $recovered >= 1 && $stale->status === 'unknown', [$recovered, $stale->status ?? null]);

    // 5. The unified read model normalizes and filters both queues.
    osh_check('job status normalization', OSH_Operations::normalizeJob('unknown') === 'unknown' && OSH_Operations::normalizeJob('done') === 'succeeded');
    osh_check('batch status normalization', OSH_Operations::normalizeBatch((object) ['status' => 'done', 'success' => 1, 'failed' => 1]) === 'partial' && OSH_Operations::normalizeBatch((object) ['status' => 'done', 'success' => 2, 'failed' => 0]) === 'succeeded');
    $byCorrelation = OSH_Operations::list(['correlation' => $job->correlation_id ?? 'op_stale_test'], 10, 1);
    osh_check('operations filter by correlation', $byCorrelation['total'] >= 1, $byCorrelation['total']);
    $jobsOnly = OSH_Operations::list(['kind' => 'job'], 10, 1);
    osh_check('operations filter by kind', $jobsOnly['total'] >= 1 && array_reduce($jobsOnly['rows'], fn ($carry, $row) => $carry && $row->kind === 'job', true));
    $unknownOnly = OSH_Operations::list(['status' => 'unknown'], 10, 1);
    osh_check('operations filter by unknown', $unknownOnly['total'] >= 1, $unknownOnly['total']);
    $byActor = OSH_Operations::list(['actor' => 1], 10, 1);
    osh_check('operations filter by actor', $byActor['total'] >= 1);
    osh_check('operations are paginated', isset($jobsOnly['pages']) && $jobsOnly['pages'] >= 1);

    $_GET = ['page' => 'osh-sync'];
    ob_start();
    OSH_Plugin::pageSync();
    $html = ob_get_clean();
    osh_check('operation center renders', str_contains($html, 'عملیات اخیر') && !str_contains($html, 'Fatal error') && !str_contains($html, 'Warning:') && !str_contains($html, 'Notice:'));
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
    foreach ($batchIds as $batchId) {
        OSH_Batches::cancel($batchId);
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_batch', [$batchId], 'omniseller-hub');
        }
        $wpdb->delete($BI, ['batch_id' => $batchId]);
        $wpdb->delete($B, ['id' => $batchId]);
    }
    $wpdb->delete($CS, ['product_id' => $pid]);
    $wpdb->delete($CP, ['product_id' => $pid]);
    delete_transient('osh_job_recover');
    $p = wc_get_product($pid);
    if ($p) {
        $p->delete(true);
    }
    $_GET = [];
}
function OSP_Enqueue(string $action, array $payload = []): int
{
    return OSH_Plugin::enqueue('telegram', $action, $payload);
}
osh_summary();
