<?php
/**
 * Phase 2: remote message deletion on product deletion.
 * Success (Telegram + Bale), API failure with guarded retry, repeated processing
 * and unauthorized access to the retry endpoint.
 */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$J = OSH_Plugin::table('jobs');
$CS = OSH_Plugin::table('channel_product_state');
$AU = OSH_Plugin::table('audit');
$auditStart = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$AU}");

$telegram = OSH_Plugin::channel('telegram');
$oldTelegramSettings = $telegram ? (json_decode((string) $telegram->settings, true) ?: []) : [];
$oldTelegramStatus = $telegram->status ?? 'inactive';
$bale = OSH_Plugin::channel('bale');
$oldBaleSettings = $bale ? (json_decode((string) $bale->settings, true) ?: []) : [];
$oldBaleStatus = $bale->status ?? 'inactive';

$jobIds = [];
$productIds = [];
$subscriberId = 0;

$configure = static function (string $channel, string $token, string $chat): void {
    $settings = ['token' => OSH_Plugin::encrypt($token), 'chat_id' => $chat, 'stock_action' => 'update'];
    OSH_Plugin::updateChannel($channel, $settings, 'active');
};

$deleteJob = static function (string $channel, int $productId) use ($J, &$jobIds): ?object {
    $row = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        "SELECT * FROM {$J} WHERE channel_key = %s AND action = 'unpublish_product' AND payload LIKE %s ORDER BY id DESC LIMIT 1",
        $channel,
        '%"product_id":' . $productId . '%'
    ));
    if (!$row) {
        return null;
    }
    $jobIds[] = (int) $row->id;
    if ($row->status === 'pending') {
        OSH_Plugin::processJob((int) $row->id);
    }
    return $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT * FROM {$J} WHERE id = %d", (int) $row->id));
};

$captureHttp = static function (int $code, array $body, array &$requests): callable {
    return static function ($preempt, $args, $url) use ($code, $body, &$requests) {
        $requests[] = ['url' => (string) $url, 'body' => (array) ($args['body'] ?? [])];
        return [
            'response' => ['code' => $code, 'message' => $code === 200 ? 'OK' : 'Error'],
            'body' => wp_json_encode($body),
            'headers' => [],
            'cookies' => [],
        ];
    };
};

$invokeGuarded = static function (callable $handler, array $payload, int $userId): array {
    $oldPost = $_POST;
    $oldRequest = $_REQUEST;
    $_POST = $payload;
    $_REQUEST = $payload;
    $die = static function (): callable {
        return static function ($message, $title = '', $args = []): void {
            throw new RuntimeException('wp_die:' . (string) ($args['response'] ?? 0));
        };
    };
    add_filter('wp_die_handler', $die);
    wp_set_current_user($userId);
    $denied = false;
    $status = '';
    try {
        $handler();
    } catch (RuntimeException $error) {
        if (str_starts_with($error->getMessage(), 'wp_die:')) {
            $denied = true;
            $status = $error->getMessage();
        } else {
            throw $error;
        }
    } finally {
        remove_filter('wp_die_handler', $die);
        wp_set_current_user(1);
        $_POST = $oldPost;
        $_REQUEST = $oldRequest;
    }
    return [$denied, $status];
};

try {
    osh_check('UI labels unpublish_product jobs', OSH_Plugin::jobActionLabel('unpublish_product') === 'برداشتن پیام');

    // 1. Telegram success: deleting a product sends deleteMessage with the stored remote id.
    $configure('telegram', '123456:PHASE2TOKEN', '999');
    $tgProduct = osh_make_product(['stock' => 4]);
    $tgPid = $tgProduct->get_id();
    $productIds[] = $tgPid;
    OSH_Channel_State::record($tgPid, 0, 'telegram', 'published', [
        'remote_id' => '4242',
        'remote_kind' => 'text',
        'fingerprint' => OSH_Channel_State::fingerprint($tgProduct, 'telegram'),
    ]);
    $requests = [];
    $successFilter = $captureHttp(200, ['ok' => true, 'result' => true], $requests);
    add_filter('pre_http_request', $successFilter, 10, 3);
    $tgProduct->delete(true);
    $tgJob = $deleteJob('telegram', $tgPid);
    remove_filter('pre_http_request', $successFilter, 10);
    $deleteCalls = array_values(array_filter($requests, static fn ($request) => str_ends_with($request['url'], '/deleteMessage')));
    osh_check('deleting a product queues one Telegram unpublish job', $tgJob && $tgJob->action === 'unpublish_product' && str_contains((string) $tgJob->payload, '"remote_id":"4242"'), $tgJob);
    osh_check('Telegram deleteMessage succeeds with stored chat and message id', $tgJob && $tgJob->status === 'done' && $tgJob->error === null && $tgJob->external_id === '4242' && count($deleteCalls) === 1 && str_contains($deleteCalls[0]['url'], '/bot123456:PHASE2TOKEN/deleteMessage') && (string) ($deleteCalls[0]['body']['chat_id'] ?? '') === '999' && (string) ($deleteCalls[0]['body']['message_id'] ?? '') === '4242', [$tgJob, $deleteCalls]);
    osh_check('deleting a product removes its channel state after successful unpublish', (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$CS} WHERE product_id = %d", $tgPid)) === 0);

    // Repeated execution of a completed unpublish job must not send a duplicate delete.
    if ($tgJob) {
        OSH_Plugin::processJob((int) $tgJob->id);
        $afterRepeat = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", (int) $tgJob->id));
        $deleteCallsAfter = array_values(array_filter($requests, static fn ($request) => str_ends_with($request['url'], '/deleteMessage')));
        osh_check('repeated processing of a successful delete is idempotent', $afterRepeat && $afterRepeat->status === 'done' && (int) $afterRepeat->attempts === 1 && count($deleteCallsAfter) === 1, [$afterRepeat, count($deleteCallsAfter)]);
    }

    // A product that was never published must not produce a deletion call.
    $plainProduct = osh_make_product(['stock' => 1]);
    $plainPid = $plainProduct->get_id();
    $productIds[] = $plainPid;
    $requests = [];
    $plainFilter = $captureHttp(200, ['ok' => true, 'result' => true], $requests);
    add_filter('pre_http_request', $plainFilter, 10, 3);
    $plainProduct->delete(true);
    $plainJob = $deleteJob('telegram', $plainPid);
    remove_filter('pre_http_request', $plainFilter, 10);
    osh_check('deleting a never-published product creates no unpublish job or HTTP call', $plainJob === null && $requests === [], [$plainJob, $requests]);

    // 2. Bale uses the same deletion contract on the Bale host.
    $configure('bale', '998877:BALEPHASE2', '-100123');
    $baleProduct = osh_make_product(['stock' => 2]);
    $balePid = $baleProduct->get_id();
    $productIds[] = $balePid;
    OSH_Channel_State::record($balePid, 0, 'bale', 'published', [
        'remote_id' => '8484',
        'remote_kind' => 'text',
        'fingerprint' => OSH_Channel_State::fingerprint($baleProduct, 'bale'),
    ]);
    $requests = [];
    $baleFilter = $captureHttp(200, ['ok' => true, 'result' => true], $requests);
    add_filter('pre_http_request', $baleFilter, 10, 3);
    $baleProduct->delete(true);
    $baleJob = $deleteJob('bale', $balePid);
    remove_filter('pre_http_request', $baleFilter, 10);
    $baleCalls = array_values(array_filter($requests, static fn ($request) => str_ends_with($request['url'], '/deleteMessage')));
    osh_check('Bale deleteMessage uses the Bale endpoint and stored ids', $baleJob && $baleJob->status === 'done' && count($baleCalls) === 1 && str_starts_with($baleCalls[0]['url'], 'https://tapi.bale.ai/bot998877:BALEPHASE2/deleteMessage') && (string) ($baleCalls[0]['body']['chat_id'] ?? '') === '-100123' && (string) ($baleCalls[0]['body']['message_id'] ?? '') === '8484', [$baleJob, $baleCalls]);

    // 3. API failure is recorded honestly and remains retryable after product deletion.
    $configure('telegram', '123456:PHASE2TOKEN', '999');
    $failProduct = osh_make_product(['stock' => 1]);
    $failPid = $failProduct->get_id();
    $productIds[] = $failPid;
    OSH_Channel_State::record($failPid, 0, 'telegram', 'published', [
        'remote_id' => '5555',
        'remote_kind' => 'text',
        'fingerprint' => OSH_Channel_State::fingerprint($failProduct, 'telegram'),
    ]);
    $requests = [];
    $failFilter = $captureHttp(403, ['ok' => false, 'description' => 'Forbidden: bot is not a member of the channel chat'], $requests);
    add_filter('pre_http_request', $failFilter, 10, 3);
    $failProduct->delete(true);
    $failJob = $deleteJob('telegram', $failPid);
    remove_filter('pre_http_request', $failFilter, 10);
    osh_check('Telegram API error leaves the unpublish job failed with the API reason', $failJob && $failJob->status === 'failed' && (int) $failJob->attempts === 1 && str_contains((string) $failJob->error, 'HTTP 403'), $failJob);

    // Unauthorized retry: subscriber lacks capability; admin with forged nonce is rejected.
    require_once ABSPATH . 'wp-admin/includes/user.php';
    $suffix = wp_generate_password(6, false);
    $subscriberId = (int) wp_insert_user([
        'user_login' => 'osh_del_sub_' . $suffix,
        'user_pass' => wp_generate_password(16),
        'user_email' => 'del_sub_' . $suffix . '@example.test',
        'role' => 'subscriber',
    ]);
    $retryPayload = ['job_id' => (string) $failJob->id, 'osh_nonce' => wp_create_nonce('osh_retry_job')];
    [$denied, $deniedStatus] = $invokeGuarded([OSH_Plugin::class, 'retryJobHandler'], $retryPayload, $subscriberId);
    $stillFailed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", (int) $failJob->id));
    osh_check('subscriber cannot retry a failed message deletion', $denied && $deniedStatus === 'wp_die:403' && $stillFailed && $stillFailed->status === 'failed' && (int) $stillFailed->attempts === 1, [$denied, $deniedStatus, $stillFailed]);

    $forgedPayload = ['job_id' => (string) $failJob->id, 'osh_nonce' => 'forged-nonce'];
    [$deniedForged, $forgedStatus] = $invokeGuarded([OSH_Plugin::class, 'retryJobHandler'], $forgedPayload, 1);
    $stillFailed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", (int) $failJob->id));
    osh_check('forged nonce cannot retry a failed message deletion', $deniedForged && $forgedStatus === 'wp_die:403' && $stillFailed && $stillFailed->status === 'failed' && (int) $stillFailed->attempts === 1, [$deniedForged, $forgedStatus, $stillFailed]);

    // 4. Operator retry from the UI endpoint recovers once the channel issue is fixed.
    $retryResult = osh_post([OSH_Plugin::class, 'retryJobHandler'], [
        'job_id' => (string) $failJob->id,
        'osh_nonce' => wp_create_nonce('osh_retry_job'),
    ]);
    $queued = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", (int) $failJob->id));
    osh_check('authorized retry resets the failed unpublish job to pending', ($retryResult['type'] ?? '') === 'success' && ($retryResult['page'] ?? '') === 'osh-reports' && $queued && $queued->status === 'pending' && (int) $queued->attempts === 0, [$retryResult, $queued]);
    $requests = [];
    $retryFilter = $captureHttp(200, ['ok' => true, 'result' => true], $requests);
    add_filter('pre_http_request', $retryFilter, 10, 3);
    OSH_Plugin::processJob((int) $failJob->id);
    remove_filter('pre_http_request', $retryFilter, 10);
    $recovered = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", (int) $failJob->id));
    $retryCalls = array_values(array_filter($requests, static fn ($request) => str_ends_with($request['url'], '/deleteMessage')));
    osh_check('retry sends deleteMessage with the original stored remote id', $recovered && $recovered->status === 'done' && $recovered->error === null && count($retryCalls) === 1 && (string) ($retryCalls[0]['body']['message_id'] ?? '') === '5555', [$recovered, $retryCalls]);
} finally {
    remove_all_filters('pre_http_request');
    OSH_Plugin::updateChannel('telegram', $oldTelegramSettings, $oldTelegramStatus);
    OSH_Plugin::updateChannel('bale', $oldBaleSettings, $oldBaleStatus);
    wp_set_current_user(1);
    if ($subscriberId > 0) {
        wp_delete_user($subscriberId);
    }
    foreach (array_unique($jobIds) as $jobId) {
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_job', [$jobId], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_job', [$jobId]);
        $wpdb->delete($J, ['id' => $jobId]);
    }
    foreach (array_unique($productIds) as $productId) {
        $wpdb->delete($CS, ['product_id' => $productId]);
        $product = wc_get_product($productId);
        if ($product) {
            $product->delete(true);
        }
    }
    $wpdb->query($wpdb->prepare("DELETE FROM {$AU} WHERE id > %d AND object_type = 'job'", $auditStart));
}
osh_summary();
