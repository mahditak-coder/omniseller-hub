<?php
/** Product completion: channel audit trail, secret scrubbing and deduplicated outcome events. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$jobs = OSH_Plugin::table('jobs');
$audit = OSH_Plugin::table('audit');
$states = OSH_Plugin::table('channel_product_state');
$maxAuditId = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$audit}");
$jobIds = [];
$productIds = [];

$latestAudit = static function (string $action, int $objectId = 0, int $after = 0) use ($wpdb, $audit) {
    if ($objectId > 0) {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$audit} WHERE action = %s AND object_id = %d AND id > %d ORDER BY id DESC LIMIT 1", $action, $objectId, $after));
    } else {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$audit} WHERE action = %s AND id > %d ORDER BY id DESC LIMIT 1", $action, $after));
    }
    return $row ?: null;
};

try {
    // 1. Defense-in-depth sanitization of sensitive keys/values.
    $rawToken = '123456789:' . str_repeat('AbC_', 10);
    $rawEnc = 'enc:' . base64_encode(random_bytes(24));
    OSH_Plugin::audit('audit_test_scrub', 'product', 77, [
        'channel' => 'telegram',
        'product_id' => 77,
        'token' => $rawToken,
        'chat_id' => '@osh_secret_destination',
        'nested' => ['password' => 'super-secret-pass', 'safe' => 'kept'],
        'error' => 'HTTP 401 bot' . $rawToken . ' Bearer ' . str_repeat('x', 24) . ' ' . $rawEnc,
        'long' => str_repeat('a', 900),
    ]);
    $scrub = $latestAudit('audit_test_scrub', 77, $maxAuditId);
    $scrubJson = $scrub ? (string) $scrub->details : '';
    $scrubDetails = $scrub ? (json_decode($scrubJson, true) ?: []) : [];
    osh_check('audit scrubs raw tokens, chat destinations, passwords, bearer and encrypted envelopes', $scrub && !str_contains($scrubJson, $rawToken) && !str_contains($scrubJson, '@osh_secret_destination') && !str_contains($scrubJson, 'super-secret-pass') && !str_contains($scrubJson, 'Bearer ' . str_repeat('x', 24)) && !str_contains($scrubJson, $rawEnc) && str_contains($scrubJson, 'enc:[REDACTED]') && ($scrubDetails['token'] ?? '') === '[REDACTED]' && ($scrubDetails['chat_id'] ?? '') === '[REDACTED]' && ($scrubDetails['nested']['password'] ?? '') === '[REDACTED]' && ($scrubDetails['nested']['safe'] ?? '') === 'kept' && ($scrubDetails['channel'] ?? '') === 'telegram', $scrubJson);
    osh_check('audit caps very long detail strings', isset($scrubDetails['long']) && strlen((string) $scrubDetails['long']) === 500, strlen((string) ($scrubDetails['long'] ?? '')));

    // 2. Finalized channel outcomes record explicit product/channel operations (retries do not spam outcome rows).
    $before = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$audit}");
    OSH_Queue::auditChannelOutcome(4242, 'telegram', 'publish_product', ['product_id' => 1234, 'variation_id' => 5, 'template_id' => 7], ['ok' => true, 'external_id' => '55', 'remote_kind' => 'photo', 'media_fallback' => true], 'done', false, 1, 1234);
    $published = $latestAudit('channel_published', 1234, $before);
    $publishedDetails = $published ? (json_decode((string) $published->details, true) ?: []) : [];
    osh_check('channel publish success is audited with product and channel', $published && $published->object_type === 'product' && ($publishedDetails['channel'] ?? '') === 'telegram' && ($publishedDetails['product_id'] ?? 0) === 1234 && ($publishedDetails['variation_id'] ?? 0) === 5 && ($publishedDetails['job'] ?? 0) === 4242 && ($publishedDetails['remote_id'] ?? '') === '55' && !empty($publishedDetails['media_fallback']), $publishedDetails);

    $before = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$audit}");
    OSH_Queue::auditChannelOutcome(4243, 'bale', 'sync_product', ['product_id' => 1234], ['ok' => false, 'error' => 'HTTP 401 ' . $rawToken], 'failed', false, 3, 1234);
    $syncFailed = $latestAudit('channel_sync_failed', 1234, $before);
    $syncJson = $syncFailed ? (string) $syncFailed->details : '';
    osh_check('channel sync failure is audited for product/channel and redacts secrets', $syncFailed && $syncFailed->object_type === 'product' && str_contains($syncJson, '"channel":"bale"') && str_contains($syncJson, '"product_id":1234') && str_contains($syncJson, '"status":"failed"') && !str_contains($syncJson, $rawToken) && str_contains($syncJson, '[REDACTED]'), $syncJson);

    $before = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$audit}");
    OSH_Queue::auditChannelOutcome(4244, 'telegram', 'publish_product', ['product_id' => 1234], ['ok' => false, 'error' => 'busy', 'retryable' => true], 'pending', true, 1, 1234);
    $retryEvent = $latestAudit('channel_publish_failed', 1234, $before);
    osh_check('pending retry does not create a duplicate final failure audit row', $retryEvent === null, $retryEvent);

    $before = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$audit}");
    OSH_Queue::auditChannelOutcome(4245, 'bale', 'unpublish_product', ['product_id' => 1234], ['ok' => true, 'state' => 'unpublished'], 'done', false, 1, 1234);
    $deleted = $latestAudit('channel_message_deleted', 1234, $before);
    osh_check('channel message deletion success is audited for product/channel', $deleted && $deleted->object_type === 'product' && str_contains((string) $deleted->details, '"channel":"bale"') && str_contains((string) $deleted->details, '"job":4245'), (string) ($deleted->details ?? ''));

    // 3. State transitions are audited once and unchanged states are not repeated.
    $product = osh_make_product(['stock' => 3]);
    $pid = $product->get_id();
    $productIds[] = $pid;
    $before = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$audit}");
    OSH_Channel_State::record($pid, 0, 'telegram', 'queued');
    OSH_Channel_State::record($pid, 0, 'telegram', 'published', ['remote_id' => 'r1', 'remote_kind' => 'text']);
    OSH_Channel_State::record($pid, 0, 'telegram', 'published', ['remote_id' => 'r1', 'remote_kind' => 'text']);
    $stateEvents = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$audit} WHERE action = 'channel_state_changed' AND object_type = 'product' AND object_id = %d AND id > %d ORDER BY id ASC", $pid, $before));
    $lastState = $stateEvents ? (json_decode((string) end($stateEvents)->details, true) ?: []) : [];
    osh_check('channel state transitions audit only real changes with channel/from/to', count($stateEvents) === 2 && ($lastState['channel'] ?? '') === 'telegram' && ($lastState['from'] ?? '') === 'queued' && ($lastState['to'] ?? '') === 'published', $lastState);

    // 4. Real processJob path adds product/channel outcome events and product_id to job_processed.
    $product2 = osh_make_product(['stock' => 2]);
    $pid2 = $product2->get_id();
    $productIds[] = $pid2;
    $wpdb->insert($jobs, ['created_at' => current_time('mysql'), 'channel_key' => 'telegram', 'action' => 'publish_product', 'payload' => wp_json_encode(['product_id' => $pid2]), 'status' => 'pending', 'attempts' => 0, 'updated_at' => current_time('mysql'), 'dedupe_key' => 'audit-test-' . wp_generate_password(6, false), 'correlation_id' => 'audit_test']);
    $jobId = (int) $wpdb->insert_id;
    $jobIds[] = $jobId;
    $before = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$audit}");
    OSH_Plugin::processJob($jobId);
    $processed = $latestAudit('job_processed', 0, $before);
    $processedDetails = $processed ? (json_decode((string) $processed->details, true) ?: []) : [];
    $failedEvent = $latestAudit('channel_publish_failed', $pid2, $before);
    $failedDetails = $failedEvent ? (json_decode((string) $failedEvent->details, true) ?: []) : [];
    osh_check('processJob records product/channel failure outcome without secrets', $failedEvent && $failedEvent->object_type === 'product' && ($failedDetails['channel'] ?? '') === 'telegram' && ($failedDetails['product_id'] ?? 0) === $pid2 && ($failedDetails['job'] ?? 0) === $jobId && ($processedDetails['product_id'] ?? 0) === $pid2 && ($processedDetails['channel'] ?? '') === 'telegram', [$processedDetails, $failedDetails]);

    // 5. Cancellation writes a job audit row with channel/product and status.
    $wpdb->insert($jobs, ['created_at' => current_time('mysql'), 'channel_key' => 'bale', 'action' => 'sync_product', 'payload' => wp_json_encode(['product_id' => $pid2]), 'status' => 'pending', 'attempts' => 0, 'updated_at' => current_time('mysql'), 'dedupe_key' => 'audit-cancel-' . wp_generate_password(6, false), 'correlation_id' => 'audit_test']);
    $cancelId = (int) $wpdb->insert_id;
    $jobIds[] = $cancelId;
    $before = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$audit}");
    $cancelled = OSH_Plugin::cancelJob($cancelId);
    $cancelEvent = $latestAudit('job_cancelled', 0, $before);
    $cancelDetails = $cancelEvent ? (json_decode((string) $cancelEvent->details, true) ?: []) : [];
    osh_check('job cancellation is audited with channel/product/status', $cancelled && $cancelEvent && $cancelEvent->object_type === 'job' && (int) $cancelEvent->object_id === $cancelId && ($cancelDetails['channel'] ?? '') === 'bale' && ($cancelDetails['product_id'] ?? 0) === $pid2 && ($cancelDetails['status'] ?? '') === 'cancelled', $cancelDetails);

    // 6. Existing management UI exposes the recent audit trail with safe details.
    $_GET = ['page' => 'osh-reports'];
    ob_start();
    OSH_Plugin::pageReports();
    $reportsHtml = (string) ob_get_clean();
    $_GET = [];
    osh_check('reports management UI renders recent audit events without warnings', str_contains($reportsHtml, 'رویدادهای اخیر (Audit)') && str_contains($reportsHtml, 'انتشار در کانال') && str_contains($reportsHtml, 'job=' . $jobId) && !str_contains($reportsHtml, $rawToken) && !str_contains($reportsHtml, 'Fatal error') && !str_contains($reportsHtml, 'Warning:'), mb_substr($reportsHtml, -600));
} finally {
    foreach (array_filter(array_unique($productIds)) as $pid) {
        $wpdb->delete($states, ['product_id' => $pid]);
        $p = wc_get_product($pid);
        if ($p) {
            $p->delete(true);
        }
    }
    foreach (array_filter(array_unique($jobIds)) as $jid) {
        $wpdb->delete($jobs, ['id' => $jid]);
    }
    $wpdb->query($wpdb->prepare("DELETE FROM {$audit} WHERE id > %d", $maxAuditId));
}
osh_summary();
