<?php
/** Phase 7A: ambiguous delivery, channel ownership, campaign end, Telegram permission test and real notifications. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$J = OSH_Plugin::table('jobs');
$CP = OSH_Plugin::table('channel_prices');
$H = OSH_Plugin::table('price_history');
$C = OSH_Plugin::table('campaigns');
$CPD = OSH_Plugin::table('campaign_products');
$R = OSH_Plugin::table('price_rules');
$AR = OSH_Plugin::table('rules');
$A = OSH_Plugin::table('audit');
$suffix = wp_generate_password(6, false);
$telegram = OSH_Plugin::channel('telegram');
$oldSettings = $telegram ? (json_decode((string) $telegram->settings, true) ?: []) : [];
$oldStatus = $telegram->status ?? 'inactive';
$maxAuditId = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$A}");
$productIds = [];
$jobIds = [];
$campaignIds = [];
$ruleIds = [];
$autoRuleIds = [];
$termIds = [];
$historyIds = [];
$pausedRules = [];

// Create products while Telegram is inactive so product saves do not queue unrelated sync jobs.
OSH_Plugin::updateChannel('telegram', $oldSettings, 'inactive');

$make = function (string $label, float $regular = 100000, int $stock = 5) use (&$productIds, $suffix): int {
    $product = osh_make_product(['name' => 'OSH7 ' . $label . ' ' . $suffix, 'regular_price' => $regular, 'stock' => $stock]);
    $productIds[] = $product->get_id();
    return $product->get_id();
};
$makePublishable = function (string $label) use ($make, $wpdb, $CP): int {
    $productId = $make($label);
    $wpdb->replace($CP, ['product_id' => $productId, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 90000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    return $productId;
};
$makeCampaign = function (int $productId, string $channel, string $type, float $amount, string $status = 'scheduled') use ($wpdb, $C, $CPD, &$campaignIds, $suffix): int {
    $now = current_time('mysql');
    $wpdb->insert($C, [
        'name' => 'OSH7 Campaign ' . $suffix . ' ' . wp_generate_password(4, false),
        'description' => '',
        'start_at' => wp_date('Y-m-d H:i:s', time() - 3600),
        'end_at' => wp_date('Y-m-d H:i:s', time() + 3600),
        'type' => $type,
        'amount' => $amount,
        'round_to' => 1000,
        'channels' => $channel,
        'category_id' => 0,
        'show_label' => 1,
        'show_strikethrough' => 1,
        'status' => $status,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $id = (int) $wpdb->insert_id;
    $campaignIds[] = $id;
    $wpdb->insert($CPD, ['campaign_id' => $id, 'product_id' => $productId, 'variation_id' => 0]);
    OSH_Campaigns::setOwnershipPolicy($id, 'overwrite');
    return $id;
};
$makeRule = function (int $productId, string $channel, string $mode, float $amount, int $priority = 100, string $action = 'block_channel') use ($wpdb, $R, &$ruleIds): int {
    $wpdb->insert($R, [
        'channel_key' => $channel,
        'category_id' => 0,
        'product_id' => $productId,
        'priority' => $priority,
        'mode' => $mode,
        'amount' => $amount,
        'round_to' => 1000,
        'active' => 1,
        'created_at' => current_time('mysql'),
    ]);
    $id = (int) $wpdb->insert_id;
    $ruleIds[] = $id;
    return $id;
};
$sendResponse = static function (int $code, array $payload): array {
    return [
        'response' => ['code' => $code, 'message' => $code === 200 ? 'OK' : 'Error'],
        'body' => wp_json_encode($payload),
        'headers' => [],
        'cookies' => [],
    ];
};

try {
    // 1. Telegram connection test verifies token, chat and actual posting permission.
    OSH_Plugin::updateChannel('telegram', ['token' => OSH_Plugin::encrypt('123456:TESTTOKEN'), 'chat_id' => '@osh_test_channel'], 'active');
    $apiCalls = [];
    $telegramMode = 'ok';
    $telegramHttp = function ($pre, $args, $url) use (&$apiCalls, &$telegramMode, $sendResponse) {
        if (strpos((string) $url, 'https://api.telegram.org/') !== 0) {
            return $pre;
        }
        $path = (string) parse_url((string) $url, PHP_URL_PATH);
        $method = basename($path);
        $apiCalls[] = $method;
        if ($telegramMode === 'timeout') {
            return new WP_Error('http_request_failed', 'cURL error 28: https://api.telegram.org/bot123456:TESTTOKEN/getMe timed out');
        }
        if ($method === 'getMe') {
            if ($telegramMode === 'badtoken') {
                return $sendResponse(401, ['ok' => false, 'description' => 'Unauthorized']);
            }
            return $sendResponse(200, ['ok' => true, 'result' => ['id' => 123456, 'username' => 'osh_test_bot']]);
        }
        if ($method === 'getChat') {
            return $sendResponse(200, ['ok' => true, 'result' => [
                'id' => -100123,
                'type' => in_array($telegramMode, ['group', 'restricted_ok', 'restricted_no'], true) ? 'supergroup' : 'channel',
                'title' => 'کانال آزمایشی',
            ]]);
        }
        if ($method === 'getChatMember') {
            if ($telegramMode === 'group') {
                return $sendResponse(200, ['ok' => true, 'result' => ['status' => 'member']]);
            }
            if ($telegramMode === 'restricted_ok') {
                return $sendResponse(200, ['ok' => true, 'result' => ['status' => 'restricted', 'can_send_messages' => true]]);
            }
            if ($telegramMode === 'restricted_no') {
                return $sendResponse(200, ['ok' => true, 'result' => ['status' => 'restricted', 'can_send_messages' => false]]);
            }
            if ($telegramMode === 'noperm') {
                return $sendResponse(200, ['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => false]]);
            }
            if ($telegramMode === 'left') {
                return $sendResponse(200, ['ok' => true, 'result' => ['status' => 'left']]);
            }
            if ($telegramMode === 'notmember') {
                return $sendResponse(400, ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: user not found']);
            }
            return $sendResponse(200, ['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => true]]);
        }
        return $sendResponse(404, ['ok' => false, 'description' => 'Not Found']);
    };
    add_filter('pre_http_request', $telegramHttp, 10, 3);
    $connector = OSH_Connector_Registry::get('telegram');
    $test = $connector->test();
    osh_check('telegram test succeeds with verified channel posting permission', !empty($test['ok']) && str_contains($test['detail'] ?? '', 'osh_test_bot') && str_contains($test['detail'] ?? '', 'کانال آزمایشی'), $test);
    osh_check('telegram test checks getMe, getChat and getChatMember without sending', $apiCalls === ['getMe', 'getChat', 'getChatMember'], $apiCalls);

    // Publish gate: verified connection required; already-published product is not re-sent.
    $gateProduct = $makePublishable('PublishGate');
    $gateVerified = OSH_Admin_Channels::publishGate('telegram', $gateProduct);
    osh_check('verified Telegram connection passes the publish gate', !empty($gateVerified['ok']), $gateVerified);
    OSH_Channel_State::record($gateProduct, 0, 'telegram', 'published', ['remote_id' => '777', 'remote_kind' => 'text']);
    $gateDuplicate = OSH_Admin_Channels::publishGate('telegram', $gateProduct);
    osh_check('already published product is blocked by duplicate publish gate', empty($gateDuplicate['ok']) && ($gateDuplicate['code'] ?? '') === 'already_published' && str_contains((string) ($gateDuplicate['reason'] ?? ''), '777'), $gateDuplicate);
    OSH_Channel_State::record($gateProduct, 0, 'telegram', 'queued', ['remote_id' => '778', 'remote_kind' => 'text', 'error' => 'HTTP 429']);
    $gateSyncQueued = OSH_Admin_Channels::publishGate('telegram', $gateProduct);
    osh_check('sync 429 queued state with surviving remote id still blocks duplicate publish', empty($gateSyncQueued['ok']) && ($gateSyncQueued['code'] ?? '') === 'already_published' && str_contains((string) ($gateSyncQueued['reason'] ?? ''), '778'), $gateSyncQueued);
    OSH_Channel_State::record($gateProduct, 0, 'telegram', 'unknown', ['remote_id' => '779', 'remote_kind' => 'text', 'error' => 'timeout']);
    $gateSyncUnknown = OSH_Admin_Channels::publishGate('telegram', $gateProduct);
    osh_check('ambiguous sync timeout with surviving remote id still blocks duplicate publish', empty($gateSyncUnknown['ok']) && ($gateSyncUnknown['code'] ?? '') === 'already_published' && str_contains((string) ($gateSyncUnknown['reason'] ?? ''), '779'), $gateSyncUnknown);
    OSH_Channel_State::record($gateProduct, 0, 'telegram', 'failed', ['remote_id' => '780', 'error' => 'HTTP 400']);
    $gateDeleteFailed = OSH_Admin_Channels::publishGate('telegram', $gateProduct);
    osh_check('failed unpublish with surviving remote id blocks duplicate publish', empty($gateDeleteFailed['ok']) && ($gateDeleteFailed['code'] ?? '') === 'already_published' && str_contains((string) ($gateDeleteFailed['reason'] ?? ''), '780'), $gateDeleteFailed);
    OSH_Channel_State::record($gateProduct, 0, 'telegram', 'unknown', ['remote_id' => '', 'error' => 'timeout before send']);
    $gatePublishUnknown = OSH_Admin_Channels::publishGate('telegram', $gateProduct);
    osh_check('ambiguous first publish without remote id blocks republish until reconciled', empty($gatePublishUnknown['ok']) && ($gatePublishUnknown['code'] ?? '') === 'publish_pending_or_unknown', $gatePublishUnknown);
    OSH_Channel_State::record($gateProduct, 0, 'telegram', 'failed', ['remote_id' => '', 'error' => 'definitive 400']);
    $gateFailedFirstPublish = OSH_Admin_Channels::publishGate('telegram', $gateProduct);
    osh_check('definitive failed first publish without remote id can be retried', !empty($gateFailedFirstPublish['ok']), $gateFailedFirstPublish);
    OSH_Channel_State::record($gateProduct, 0, 'telegram', 'unpublished', ['remote_id' => '']);
    $gateAfterUnpublish = OSH_Admin_Channels::publishGate('telegram', $gateProduct);
    osh_check('unpublished product can be published again', !empty($gateAfterUnpublish['ok']), $gateAfterUnpublish);

    $makeUnknownReconcileJob = function (string $action, int $targetProduct) use ($wpdb, $J, $suffix, &$jobIds): int {
        $wpdb->insert($J, [
            'created_at' => current_time('mysql'),
            'channel_key' => 'telegram',
            'action' => $action,
            'payload' => wp_json_encode(['product_id' => $targetProduct]),
            'status' => 'unknown',
            'attempts' => 1,
            'updated_at' => current_time('mysql'),
            'correlation_id' => 'op_' . str_replace('-', '', wp_generate_uuid4()),
            'actor_id' => 1,
            'dedupe_key' => 'reconcile-gate-' . $action . '-' . $targetProduct . '-' . $suffix . '-' . wp_generate_password(4, false),
        ]);
        $created = (int) $wpdb->insert_id;
        $jobIds[] = $created;
        return $created;
    };
    OSH_Channel_State::record($gateProduct, 0, 'telegram', 'published', ['remote_id' => '781', 'remote_kind' => 'text']);
    $syncNotSentJob = $makeUnknownReconcileJob('sync_product', $gateProduct);
    $syncNotSent = OSH_Queue::reconcileJob($syncNotSentJob, 'not_sent', '', 'ویرایش ارسال نشد');
    $syncNotSentState = OSH_Channel_State::get($gateProduct, 0, 'telegram');
    $syncNotSentGate = OSH_Admin_Channels::publishGate('telegram', $gateProduct);
    osh_check('reconciled not-sent sync keeps original remote id and blocks duplicate publish', !empty($syncNotSent['ok']) && $syncNotSentState && $syncNotSentState->state === 'published' && $syncNotSentState->remote_id === '781' && empty($syncNotSentGate['ok']) && ($syncNotSentGate['code'] ?? '') === 'already_published', [$syncNotSent, $syncNotSentState, $syncNotSentGate]);
    OSH_Channel_State::record($gateProduct, 0, 'telegram', 'unknown', ['remote_id' => '782', 'remote_kind' => 'text']);
    $deleteNotSentJob = $makeUnknownReconcileJob('unpublish_product', $gateProduct);
    $deleteNotSent = OSH_Queue::reconcileJob($deleteNotSentJob, 'not_sent', '', 'پیام حذف نشد');
    $deleteNotSentState = OSH_Channel_State::get($gateProduct, 0, 'telegram');
    $deleteNotSentGate = OSH_Admin_Channels::publishGate('telegram', $gateProduct);
    osh_check('reconciled not-sent unpublish keeps message ownership and blocks duplicate publish', !empty($deleteNotSent['ok']) && $deleteNotSentState && $deleteNotSentState->state === 'published' && $deleteNotSentState->remote_id === '782' && empty($deleteNotSentGate['ok']) && ($deleteNotSentGate['code'] ?? '') === 'already_published', [$deleteNotSent, $deleteNotSentState, $deleteNotSentGate]);
    $deleteSentJob = $makeUnknownReconcileJob('unpublish_product', $gateProduct);
    $deleteSent = OSH_Queue::reconcileJob($deleteSentJob, 'sent', '', 'پیام حذف شد');
    $deleteSentState = OSH_Channel_State::get($gateProduct, 0, 'telegram');
    $deleteSentGate = OSH_Admin_Channels::publishGate('telegram', $gateProduct);
    osh_check('reconciled sent unpublish clears remote id and allows later publish', !empty($deleteSent['ok']) && $deleteSentState && $deleteSentState->state === 'unpublished' && $deleteSentState->remote_id === '' && !empty($deleteSentGate['ok']), [$deleteSent, $deleteSentState, $deleteSentGate]);
    OSH_Channel_State::record($gateProduct, 0, 'telegram', 'unknown', ['remote_id' => '783', 'remote_kind' => 'text']);
    $syncSentJob = $makeUnknownReconcileJob('sync_product', $gateProduct);
    $syncSent = OSH_Queue::reconcileJob($syncSentJob, 'sent', '783', 'ویرایش اعمال شد');
    $syncSentState = OSH_Channel_State::get($gateProduct, 0, 'telegram');
    osh_check('reconciled sent sync keeps published remote id', !empty($syncSent['ok']) && $syncSentState && $syncSentState->state === 'published' && $syncSentState->remote_id === '783', [$syncSent, $syncSentState]);
    OSH_Channel_State::record($gateProduct, 0, 'telegram', 'unknown', ['remote_id' => '784', 'remote_kind' => 'text']);
    $publishNotSentJob = $makeUnknownReconcileJob('publish_product', $gateProduct);
    $publishNotSent = OSH_Queue::reconcileJob($publishNotSentJob, 'not_sent', '', 'ارسال نشد');
    $publishNotSentState = OSH_Channel_State::get($gateProduct, 0, 'telegram');
    $publishNotSentGate = OSH_Admin_Channels::publishGate('telegram', $gateProduct);
    osh_check('reconciled not-sent publish never erases a pre-existing remote message', !empty($publishNotSent['ok']) && $publishNotSentState && $publishNotSentState->state === 'published' && $publishNotSentState->remote_id === '784' && empty($publishNotSentGate['ok']), [$publishNotSent, $publishNotSentState, $publishNotSentGate]);
    OSH_Plugin::updateChannel('telegram', ['token' => OSH_Plugin::encrypt('123456:TESTTOKEN'), 'chat_id' => '@osh_gate_unverified'], 'active');
    $gateUnverified = OSH_Admin_Channels::publishGate('telegram', $gateProduct);
    osh_check('unverified Telegram destination is blocked by publish gate', empty($gateUnverified['ok']) && ($gateUnverified['code'] ?? '') === 'not_verified', $gateUnverified);
    OSH_Plugin::updateChannel('telegram', ['token' => OSH_Plugin::encrypt('123456:TESTTOKEN'), 'chat_id' => '@osh_test_channel'], 'active');

    $telegramMode = 'notmember';
    $apiCalls = [];
    $test = $connector->test();
    osh_check('telegram getChatMember user-not-found denial rejects verification', empty($test['ok']) && str_contains((string) ($test['error'] ?? ''), 'user not found') && empty(get_option(OSH_Telegram_Connector::VERIFIED_OPTION, [])), $test);

    $telegramMode = 'noperm';
    $apiCalls = [];
    $test = $connector->test();
    osh_check('telegram test rejects a bot without can_post_messages', empty($test['ok']) && str_contains($test['error'] ?? '', 'can_post_messages=false'), $test);
    $telegramMode = 'left';
    $apiCalls = [];
    $test = $connector->test();
    osh_check('telegram test rejects a bot that is not in the channel', empty($test['ok']) && str_contains($test['error'] ?? '', 'دسترسی ندارد'), $test);
    $telegramMode = 'group';
    $apiCalls = [];
    $test = $connector->test();
    osh_check('telegram test allows a normal member in a supergroup', !empty($test['ok']), $test);
    $telegramMode = 'restricted_ok';
    $test = $connector->test();
    osh_check('telegram test allows a restricted group member with send permission', !empty($test['ok']), $test);
    $telegramMode = 'restricted_no';
    $test = $connector->test();
    osh_check('telegram test rejects a restricted group member without send permission', empty($test['ok']) && str_contains($test['error'] ?? '', 'محدود شده'), $test);
    $telegramMode = 'badtoken';
    $apiCalls = [];
    $test = $connector->test();
    osh_check('telegram test rejects an invalid token at getMe', empty($test['ok']) && str_contains($test['error'] ?? '', 'توکن') && $apiCalls === ['getMe'], $test);
    osh_check('telegram test error never leaks the token', !str_contains(wp_json_encode($test), '123456:TESTTOKEN'), $test);

    OSH_Plugin::updateChannel('telegram', ['token' => OSH_Plugin::encrypt('123456:TESTTOKEN'), 'chat_id' => ''], 'active');
    $telegramMode = 'ok';
    $apiCalls = [];
    $test = $connector->test();
    osh_check('telegram test fails when destination chat is missing', empty($test['ok']) && str_contains($test['error'] ?? '', 'شناسه کانال') && $apiCalls === ['getMe'], $test);
    osh_check('telegram test does not treat token-only validity as success', empty($test['ok']) && !array_intersect($apiCalls, ['sendMessage', 'sendPhoto']), $test);

    OSH_Plugin::updateChannel('telegram', ['token' => OSH_Plugin::encrypt('123456:TESTTOKEN'), 'chat_id' => '@osh_test_channel'], 'active');
    $telegramMode = 'timeout';
    $apiCalls = [];
    $test = $connector->test();
    osh_check('telegram test redacts the token from transport errors', empty($test['ok']) && str_contains($test['error'] ?? '', '[REDACTED]') && !str_contains($test['error'] ?? '', 'TESTTOKEN'), $test);
    remove_filter('pre_http_request', $telegramHttp, 10);

    $_GET = ['page' => 'osh-channels'];
    ob_start();
    OSH_Plugin::pageChannels();
    $channelsHtml = (string) ob_get_clean();
    osh_check('channels page states connection test verifies channel access without sending', str_contains($channelsHtml, 'آزمایش اتصال و دسترسی کانال') && str_contains($channelsHtml, 'به معنی ارسال پیام آزمایشی نیست') && !str_contains($channelsHtml, 'Warning:'), mb_substr($channelsHtml, 0, 120));
    $_GET = [];

    // 2. Ambiguous 5xx outcome becomes Unknown immediately, never retries and blocks duplicate enqueue.
    OSH_Plugin::updateChannel('telegram', ['token' => OSH_Plugin::encrypt('123456:TESTTOKEN'), 'chat_id' => '999'], 'active');
    $sendCalls = 0;
    $jobHttpMode = '500';
    $jobHttp = function ($pre, $args, $url) use (&$sendCalls, &$jobHttpMode, $sendResponse) {
        if (strpos((string) $url, 'https://api.telegram.org/') !== 0) {
            return $pre;
        }
        $sendCalls++;
        if ($jobHttpMode === '500') {
            return $sendResponse(500, ['ok' => false, 'description' => 'Internal Server Error']);
        }
        if ($jobHttpMode === 'timeout') {
            return new WP_Error('http_request_failed', 'cURL error 28: Operation timed out');
        }
        if ($jobHttpMode === '429') {
            return $sendResponse(429, ['ok' => false, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 7]]);
        }
        if ($jobHttpMode === '429nohdr') {
            return $sendResponse(429, ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests']);
        }
        if ($jobHttpMode === '400') {
            return $sendResponse(400, ['ok' => false, 'description' => 'Bad Request: chat not found']);
        }
        return $sendResponse(200, ['ok' => true, 'result' => ['message_id' => 555]]);
    };
    add_filter('pre_http_request', $jobHttp, 10, 3);

    $jobProduct = $makePublishable('Ambiguous');
    $jobId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $jobProduct], 'publish:telegram:' . $jobProduct);
    $jobIds[] = $jobId;
    OSH_Plugin::processJob($jobId);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $jobId));
    $state = OSH_Channel_State::get($jobProduct, 0, 'telegram');
    osh_check('HTTP 5xx becomes unknown on first attempt', $job && $job->status === 'unknown' && (int) $job->attempts === 1, $job);
    osh_check('HTTP 5xx has no automatic retry timestamp', $job && $job->next_attempt_at === null);
    osh_check('HTTP 5xx marks channel state unknown', $state && $state->state === 'unknown', $state->state ?? null);
    osh_check('HTTP 5xx issued exactly one network call', $sendCalls === 1, $sendCalls);

    OSH_Plugin::processJob($jobId);
    osh_check('unknown job cannot be reprocessed by another worker', $sendCalls === 1, $sendCalls);
    $duplicateId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $jobProduct], 'publish:telegram:' . $jobProduct);
    $duplicateCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$J} WHERE dedupe_key = %s", 'publish:telegram:' . $jobProduct));
    osh_check('duplicate enqueue is blocked while an unknown send exists', $duplicateId === $jobId && $duplicateCount === 1, [$duplicateId, $jobId, $duplicateCount]);

    $timeoutProduct = $makePublishable('Timeout');
    $jobHttpMode = 'timeout';
    $sendCalls = 0;
    $timeoutId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $timeoutProduct], 'publish:telegram:' . $timeoutProduct);
    $jobIds[] = $timeoutId;
    OSH_Plugin::processJob($timeoutId);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $timeoutId));
    osh_check('transport timeout becomes unknown without retry', $job && $job->status === 'unknown' && $job->next_attempt_at === null && $sendCalls === 1, [$job, $sendCalls]);

    $retryProduct = $makePublishable('Retry429');
    $jobHttpMode = '429';
    $sendCalls = 0;
    $retryId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $retryProduct], 'publish:telegram:' . $retryProduct);
    $jobIds[] = $retryId;
    OSH_Plugin::processJob($retryId);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $retryId));
    osh_check('HTTP 429 remains retryable pending', $job && $job->status === 'pending' && (int) $job->attempts === 1 && $job->next_attempt_at !== null && $sendCalls === 1, [$job, $sendCalls]);
    OSH_Plugin::processJob($retryId);
    osh_check('pending retry is not resent before next_attempt_at', $sendCalls === 1, $sendCalls);
    $wpdb->update($J, ['next_attempt_at' => wp_date('Y-m-d H:i:s', time() - 60)], ['id' => $retryId]);
    $jobHttpMode = '200';
    OSH_Plugin::processJob($retryId);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $retryId));
    osh_check('HTTP 429 retry succeeds once and records remote id', $job && $job->status === 'done' && (int) $job->attempts === 2 && $job->external_id === '555' && $sendCalls === 2, [$job, $sendCalls]);

    $noHdrProduct = $makePublishable('Retry429NoHeader');
    $jobHttpMode = '429nohdr';
    $sendCalls = 0;
    $noHdrId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $noHdrProduct], 'publish:telegram:' . $noHdrProduct);
    $jobIds[] = $noHdrId;
    OSH_Plugin::processJob($noHdrId);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $noHdrId));
    $delay = $job && $job->next_attempt_at ? OSH_Utils::toTimestamp((string) $job->next_attempt_at) - time() : -1;
    osh_check('HTTP 429 without Retry-After uses the 60s backoff instead of immediate retry', $job && $job->status === 'pending' && (int) $job->attempts === 1 && $sendCalls === 1 && $delay >= 50 && $delay <= 70, [$job, $delay, $sendCalls]);

    $failProduct = $makePublishable('Fail400');
    $jobHttpMode = '400';
    $sendCalls = 0;
    $failId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $failProduct], 'publish:telegram:' . $failProduct);
    $jobIds[] = $failId;
    OSH_Plugin::processJob($failId);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $failId));
    osh_check('HTTP 400 is a definite failure, not ambiguous', $job && $job->status === 'failed' && $job->next_attempt_at === null && $sendCalls === 1, [$job, $sendCalls]);
    remove_filter('pre_http_request', $jobHttp, 10);

    // 3. Migration from pre-1.9 schema adds ownership columns, backfills legacy rows and stops legacy 5xx retries.
    $migCampaignProduct = $make('MigCampaign');
    $migRuleProduct = $make('MigRule');
    $migManualProduct = $make('MigManual');
    $migExplicitProduct = $make('MigExplicit');
    $migStaleCampaignProduct = $make('MigStaleCampaign');
    $migCampaign = $makeCampaign($migCampaignProduct, 'telegram', 'percent', 10, 'running');
    $migStaleCampaign = $makeCampaign($migStaleCampaignProduct, 'telegram', 'percent', 10, 'ended');
    $migRule = $makeRule($migRuleProduct, 'bale', 'percent', 10);
    $wpdb->replace($CP, ['product_id' => $migCampaignProduct, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 90000, 'rule_id' => $migCampaign, 'updated_at' => current_time('mysql')]);
    $wpdb->insert($H, [
        'batch_id' => 'cmp_backfill_' . $suffix,
        'created_at' => current_time('mysql'),
        'user_id' => 1,
        'channel_key' => 'telegram',
        'rule_id' => $migCampaign,
        'product_id' => $migCampaignProduct,
        'variation_id' => 0,
        'old_price' => 100000,
        'new_price' => 90000,
        'status' => 'applied',
    ]);
    $historyIds[] = (int) $wpdb->insert_id;
    $wpdb->replace($CP, ['product_id' => $migStaleCampaignProduct, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 65000, 'rule_id' => $migStaleCampaign, 'updated_at' => current_time('mysql')]);
    $wpdb->insert($H, [
        'batch_id' => 'cmp_stale_' . $suffix,
        'created_at' => current_time('mysql'),
        'user_id' => 1,
        'channel_key' => 'telegram',
        'rule_id' => $migStaleCampaign,
        'product_id' => $migStaleCampaignProduct,
        'variation_id' => 0,
        'old_price' => 72000,
        'new_price' => 65000,
        'status' => 'skipped',
    ]);
    $historyIds[] = (int) $wpdb->insert_id;
    $wpdb->replace($CP, ['product_id' => $migRuleProduct, 'variation_id' => 0, 'channel_key' => 'bale', 'price' => 50000, 'rule_id' => $migRule, 'updated_at' => current_time('mysql')]);
    $wpdb->replace($CP, ['product_id' => $migManualProduct, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 70000, 'rule_id' => 0, 'updated_at' => current_time('mysql')]);

    $legacy500 = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$J}") + 1;
    $legacy429 = $legacy500 + 1;
    $now = current_time('mysql');
    foreach ([[$legacy500, 'HTTP 500 Internal Server Error'], [$legacy429, 'HTTP 429 Too Many Requests']] as [$legacyId, $legacyError]) {
        $wpdb->insert($J, [
            'id' => $legacyId,
            'created_at' => $now,
            'channel_key' => 'telegram',
            'action' => 'publish_product',
            'payload' => wp_json_encode(['product_id' => $migManualProduct]),
            'status' => 'pending',
            'attempts' => 1,
            'error' => $legacyError,
            'external_id' => '',
            'next_attempt_at' => wp_date('Y-m-d H:i:s', time() + 60),
            'updated_at' => $now,
            'correlation_id' => 'op_' . str_replace('-', '', wp_generate_uuid4()),
            'actor_id' => 1,
            'dedupe_key' => 'legacy:' . $legacyId . ':' . $suffix,
        ]);
        $jobIds[] = $legacyId;
    }

    $hadOwnerColumns = (bool) $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$CP} LIKE 'owner_type'"));
    if ($hadOwnerColumns) {
        $index = $wpdb->get_results("SHOW INDEX FROM {$CP} WHERE Key_name = 'owner'");
        if ($index) {
            $wpdb->query("ALTER TABLE {$CP} DROP INDEX owner");
        }
        $wpdb->query("ALTER TABLE {$CP} DROP COLUMN owner_type, DROP COLUMN owner_id");
    }
    osh_check('legacy schema simulation removed ownership columns', !$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$CP} LIKE 'owner_type'")));
    update_option('osh_db_version', '1.8.0', false);
    $upgraded = OSH_Upgrades::ensure();
    osh_check('migration completes on legacy schema', $upgraded === true && get_option('osh_db_version') === OSH_Upgrades::VERSION && !get_option('osh_upgrade_failure'), [get_option('osh_db_version'), get_option('osh_upgrade_failure')]);
    $columns = $wpdb->get_col("SHOW COLUMNS FROM {$CP}", 0);
    osh_check('migration adds owner_type and owner_id columns', in_array('owner_type', $columns, true) && in_array('owner_id', $columns, true), $columns);

    $row = OSH_Plugin::channelPriceRow($migCampaignProduct, 'telegram');
    osh_check('legacy running campaign row is backfilled as campaign-owned', $row && $row->owner_type === 'campaign' && (int) $row->owner_id === $migCampaign, $row);
    $row = OSH_Plugin::channelPriceRow($migRuleProduct, 'bale');
    osh_check('legacy rule row is backfilled as rule-owned', $row && $row->owner_type === 'rule' && (int) $row->owner_id === $migRule, $row);
    $row = OSH_Plugin::channelPriceRow($migManualProduct, 'telegram');
    osh_check('legacy manual row is backfilled as manual', $row && $row->owner_type === 'manual' && (int) $row->owner_id === 0, $row);
    $row = OSH_Plugin::channelPriceRow($migStaleCampaignProduct, 'telegram');
    osh_check('legacy stale campaign row becomes manual, never a fake rule owner', $row && $row->owner_type === 'manual' && (int) $row->owner_id === 0 && (int) $row->rule_id === 0, $row);

    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $legacy500));
    osh_check('legacy pending 5xx job is converted to unknown', $job && $job->status === 'unknown' && $job->next_attempt_at === null && str_contains((string) $job->error, 'نیازمند تطبیق'), $job);
    $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $legacy429));
    osh_check('legacy pending 429 job stays pending and retryable', $job && $job->status === 'pending', $job);

    // Explicit ownership is never overridden by the one-time backfill.
    $wpdb->replace($CP, ['product_id' => $migExplicitProduct, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 88000, 'rule_id' => $migCampaign, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    OSH_Plugin::backfillChannelOwners();
    $row = OSH_Plugin::channelPriceRow($migExplicitProduct, 'telegram');
    osh_check('explicit ownership survives repeated backfill', $row && $row->owner_type === 'manual' && (int) $row->owner_id === 0, $row);
    update_option('osh_db_version', OSH_Upgrades::VERSION, false);

    // 4. Explicit ownership drives rule apply, campaign end recalculation and restoration.
    $lifeProduct = $make('Lifecycle');
    $campaign = $makeCampaign($lifeProduct, 'telegram', 'percent', 10);
    $rule = $makeRule($lifeProduct, 'telegram', 'set', 80000);
    $wpdb->replace($CP, ['product_id' => $lifeProduct, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 120000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    $applied = OSH_Campaigns::apply($campaign);
    $row = OSH_Plugin::channelPriceRow($lifeProduct, 'telegram');
    osh_check('campaign apply sets explicit campaign ownership', !empty($applied['ok']) && $row && abs((float) $row->price - 108000) < 0.01 && $row->owner_type === 'campaign' && (int) $row->owner_id === $campaign, [$applied, $row]);
    $_GET = ['page' => 'osh-pricing', 'product_id' => $lifeProduct];
    ob_start();
    OSH_Plugin::pagePricing();
    $workspaceCampaignHtml = (string) ob_get_clean();
    osh_check('workspace displays explicit campaign ownership', str_contains($workspaceCampaignHtml, 'کمپین #' . $campaign) && !str_contains($workspaceCampaignHtml, 'Warning:'), mb_substr($workspaceCampaignHtml, 0, 160));
    $_GET = [];

    $findTarget = function (int $productId, string $channel): ?array {
        $preview = OSH_Plugin::applyChannelRules(true);
        foreach ($preview['rows'] as $previewRow) {
            if ($previewRow['label'] === wc_get_product($productId)->get_name() && $previewRow['channel'] === $channel) {
                return $previewRow;
            }
        }
        return null;
    };
    $target = $findTarget($lifeProduct, 'telegram');
    osh_check('running campaign ownership blocks rule preview', $target && str_contains((string) $target['skip'], 'کمپین'), $target);

    // Removing explicit ownership must stop the campaign guard even while old history rows remain applied.
    $wpdb->update($CP, ['owner_type' => 'manual', 'owner_id' => 0], ['product_id' => $lifeProduct, 'variation_id' => 0, 'channel_key' => 'telegram']);
    $target = $findTarget($lifeProduct, 'telegram');
    osh_check('rule preview uses explicit ownership, not history heuristics', $target && $target['skip'] === '', $target);
    $wpdb->update($CP, ['owner_type' => 'campaign', 'owner_id' => $campaign], ['product_id' => $lifeProduct, 'variation_id' => 0, 'channel_key' => 'telegram']);
    $endResult = OSH_Campaigns::end($campaign);
    $row = OSH_Plugin::channelPriceRow($lifeProduct, 'telegram');
    $hist = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$H} WHERE rule_id = %d AND product_id = %d AND channel_key = 'telegram' ORDER BY id DESC LIMIT 1", $campaign, $lifeProduct));
    osh_check('campaign end recalculates from active channel rule', !empty($endResult['ok']) && $row && abs((float) $row->price - 80000) < 0.01 && $row->owner_type === 'rule' && (int) $row->owner_id === $rule && (int) $row->rule_id === $rule, [$endResult, $row]);
    osh_check('campaign end marks history undone after recalculation', $hist && $hist->status === 'undone' && (int) $endResult['recalculated'] === 1, [$hist, $endResult]);
    $_GET = ['page' => 'osh-pricing', 'product_id' => $lifeProduct];
    ob_start();
    OSH_Plugin::pagePricing();
    $workspaceRuleHtml = (string) ob_get_clean();
    osh_check('workspace displays recalculated rule ownership', str_contains($workspaceRuleHtml, 'قاعده #' . $rule) && !str_contains($workspaceRuleHtml, 'Warning:'), mb_substr($workspaceRuleHtml, 0, 160));
    $_GET = [];

    $orphanProduct = $make('OrphanHistory');
    $orphanCampaign = $makeCampaign($orphanProduct, 'telegram', 'percent', 10);
    $wpdb->replace($CP, ['product_id' => $orphanProduct, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 71000, 'rule_id' => $orphanCampaign, 'owner_type' => 'campaign', 'owner_id' => $orphanCampaign, 'updated_at' => current_time('mysql')]);
    $orphanEnd = OSH_Campaigns::end($orphanCampaign);
    $row = OSH_Plugin::channelPriceRow($orphanProduct, 'telegram');
    osh_check('campaign end without applied history releases ownership without overwriting', !empty($orphanEnd['ok']) && (int) $orphanEnd['skipped'] >= 1 && $row && abs((float) $row->price - 71000) < 0.01 && $row->owner_type === 'manual' && (int) $row->owner_id === 0, [$orphanEnd, $row]);

    $manualProduct = $make('ManualRestore');
    $campaign2 = $makeCampaign($manualProduct, 'telegram', 'percent', 10);
    $wpdb->replace($CP, ['product_id' => $manualProduct, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 130000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    OSH_Campaigns::apply($campaign2);
    $end2 = OSH_Campaigns::end($campaign2);
    $row = OSH_Plugin::channelPriceRow($manualProduct, 'telegram');
    osh_check('campaign end restores previous manual price when no rule applies', $row && abs((float) $row->price - 130000) < 0.01 && $row->owner_type === 'manual' && (int) $row->owner_id === 0 && (int) $end2['recalculated'] === 0, [$end2, $row]);
    $again = OSH_Campaigns::end($campaign2);
    $rowAgain = OSH_Plugin::channelPriceRow($manualProduct, 'telegram');
    osh_check('repeating campaign end is idempotent', !empty($again['ok']) && $rowAgain && abs((float) $rowAgain->price - 130000) < 0.01, [$again, $rowAgain]);

    $externalProduct = $make('ExternalChange');
    $campaign3 = $makeCampaign($externalProduct, 'telegram', 'percent', 10);
    $wpdb->replace($CP, ['product_id' => $externalProduct, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 140000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    OSH_Campaigns::apply($campaign3);
    $wpdb->update($CP, ['price' => 99999], ['product_id' => $externalProduct, 'variation_id' => 0, 'channel_key' => 'telegram']);
    $end3 = OSH_Campaigns::end($campaign3);
    $row = OSH_Plugin::channelPriceRow($externalProduct, 'telegram');
    $hist3 = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$H} WHERE rule_id = %d AND product_id = %d AND channel_key = 'telegram' ORDER BY id DESC LIMIT 1", $campaign3, $externalProduct));
    osh_check('campaign end preserves external channel price change', $row && abs((float) $row->price - 99999) < 0.01 && $row->owner_type === 'manual' && (int) $row->owner_id === 0 && $hist3 && $hist3->status === 'skipped', [$end3, $row, $hist3]);

    $ruleProduct = $make('RuleOwner');
    $ruleApply = $makeRule($ruleProduct, 'telegram', 'percent', -10);
    $wpdb->replace($CP, ['product_id' => $ruleProduct, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 100000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    OSH_Plugin::applyChannelRules(false);
    $row = OSH_Plugin::channelPriceRow($ruleProduct, 'telegram');
    $historyCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE product_id = %d AND channel_key = 'telegram' AND rule_id = %d", $ruleProduct, $ruleApply));
    osh_check('channel rule apply writes explicit rule ownership', $row && abs((float) $row->price - 90000) < 0.01 && $row->owner_type === 'rule' && (int) $row->owner_id === $ruleApply && (int) $row->rule_id === $ruleApply && $historyCount === 1, [$row, $historyCount]);
    $wpdb->update($CP, ['owner_type' => '', 'owner_id' => 0, 'rule_id' => 0], ['product_id' => $ruleProduct, 'variation_id' => 0, 'channel_key' => 'telegram']);
    OSH_Plugin::applyChannelRules(false);
    $row = OSH_Plugin::channelPriceRow($ruleProduct, 'telegram');
    $historyCount2 = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE product_id = %d AND channel_key = 'telegram' AND rule_id = %d", $ruleProduct, $ruleApply));
    osh_check('same-price rule apply repairs ownership without duplicate history', $row && $row->owner_type === 'rule' && (int) $row->owner_id === $ruleApply && $historyCount2 === 1, [$row, $historyCount2]);

    // Undo batch: campaign-owned row is skipped; manual row restores.
    $guardProduct = $make('UndoGuard');
    $manualUndoProduct = $make('UndoManual');
    $wpdb->replace($CP, ['product_id' => $guardProduct, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 70000, 'rule_id' => $campaign, 'owner_type' => 'campaign', 'owner_id' => $campaign, 'updated_at' => current_time('mysql')]);
    $wpdb->insert($H, ['batch_id' => 'ch_guard_' . $suffix, 'created_at' => current_time('mysql'), 'user_id' => 1, 'channel_key' => 'telegram', 'rule_id' => 0, 'product_id' => $guardProduct, 'variation_id' => 0, 'old_price' => 80000, 'new_price' => 70000, 'status' => 'applied']);
    $historyIds[] = (int) $wpdb->insert_id;
    $undo = OSH_Plugin::undoChannelBatch('ch_guard_' . $suffix);
    $row = OSH_Plugin::channelPriceRow($guardProduct, 'telegram');
    osh_check('undo channel batch refuses to overwrite campaign-owned price', (int) $undo['restored'] === 0 && (int) $undo['skipped'] === 1 && $row && abs((float) $row->price - 70000) < 0.01 && $row->owner_type === 'campaign', [$undo, $row]);

    $wpdb->replace($CP, ['product_id' => $manualUndoProduct, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 60000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    $wpdb->insert($H, ['batch_id' => 'ch_manual_' . $suffix, 'created_at' => current_time('mysql'), 'user_id' => 1, 'channel_key' => 'telegram', 'rule_id' => 0, 'product_id' => $manualUndoProduct, 'variation_id' => 0, 'old_price' => 90000, 'new_price' => 60000, 'status' => 'applied']);
    $historyIds[] = (int) $wpdb->insert_id;
    $undo2 = OSH_Plugin::undoChannelBatch('ch_manual_' . $suffix);
    $row = OSH_Plugin::channelPriceRow($manualUndoProduct, 'telegram');
    osh_check('undo channel batch restores manual price with explicit manual ownership', (int) $undo2['restored'] === 1 && $row && abs((float) $row->price - 90000) < 0.01 && $row->owner_type === 'manual' && (int) $row->owner_id === 0, [$undo2, $row]);

    // 5. Automation notify delivers through wp_mail and records truthful sent/failed state.
    $notifyTerm = wp_insert_term('OSH7 Notify ' . $suffix, 'product_cat');
    $notifyTermId = is_wp_error($notifyTerm) ? 0 : (int) $notifyTerm['term_id'];
    if ($notifyTermId) {
        $termIds[] = $notifyTermId;
    }
    $notifyProduct = $make('Notify', 100000, 2);
    if ($notifyTermId) {
        wp_set_object_terms($notifyProduct, [$notifyTermId], 'product_cat');
    }
    $pausedRules = $wpdb->get_results('SELECT id, active FROM ' . $AR . ' WHERE active = 1');
    $wpdb->query('UPDATE ' . $AR . ' SET active = 0 WHERE active = 1');
    $wpdb->insert($AR, [
        'name' => 'OSH7 Notify Rule ' . $suffix,
        'channel_key' => 'telegram',
        'category_id' => $notifyTermId,
        'operator' => 'lte',
        'threshold' => 5,
        'action' => 'notify',
        'active' => 1,
        'created_at' => current_time('mysql'),
    ]);
    $notifyRule = (int) $wpdb->insert_id;
    $autoRuleIds[] = $notifyRule;

    $mails = [];
    $mailSuccess = function ($pre, $atts) use (&$mails) {
        if ($pre !== null) {
            return $pre;
        }
        $mails[] = $atts;
        return true;
    };
    add_filter('pre_wp_mail', $mailSuccess, 10, 2);
    $run = OSH_Automation::run();
    $notifyDetail = null;
    foreach ($run['details'] as $detail) {
        if ((int) ($detail['rule'] ?? 0) === $notifyRule && (int) ($detail['product'] ?? 0) === $notifyProduct) {
            $notifyDetail = $detail;
        }
    }
    $audit = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'automation_notify' AND object_id = %d ORDER BY id DESC LIMIT 1", $notifyProduct));
    $auditDetails = $audit ? (json_decode((string) $audit->details, true) ?: []) : [];
    osh_check('notify rule sends one real wp_mail attempt', $notifyTermId && (int) ($run['notifications_sent'] ?? -1) === 1 && (int) ($run['notifications_failed'] ?? -1) === 0 && count($mails) === 1, [$run, $mails]);
    osh_check('notify mail contains product, rule and stock context', count($mails) === 1 && str_contains((string) $mails[0]['subject'], wc_get_product($notifyProduct)->get_name()) && str_contains((string) $mails[0]['message'], 'OSH7 Notify Rule ' . $suffix) && str_contains((string) $mails[0]['message'], 'موجودی فعلی: 2'), $mails);
    osh_check('notify success is recorded as transport accepted, not delivery confirmed', $notifyDetail && ($notifyDetail['status'] ?? '') === 'accepted' && ($notifyDetail['transport_accepted'] ?? false) === true && ($notifyDetail['delivery_confirmed'] ?? true) === false && ($auditDetails['transport_accepted'] ?? false) === true && ($auditDetails['delivery_confirmed'] ?? true) === false && !isset($auditDetails['delivered']) && ($auditDetails['status'] ?? '') === 'accepted', [$notifyDetail, $auditDetails]);
    OSH_Automation::clearNotificationCooldown($notifyRule, $notifyProduct);
    remove_filter('pre_wp_mail', $mailSuccess, 10);

    $mailFail = function ($pre, $atts) {
        return $pre !== null ? $pre : false;
    };
    add_filter('pre_wp_mail', $mailFail, 10, 2);
    $runFail = OSH_Automation::run();
    $auditFail = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'automation_notify' AND object_id = %d ORDER BY id DESC LIMIT 1", $notifyProduct));
    $auditFailDetails = $auditFail ? (json_decode((string) $auditFail->details, true) ?: []) : [];
    osh_check('wp_mail false is recorded as failed, never accepted', (int) ($runFail['notifications_sent'] ?? -1) === 0 && (int) ($runFail['notifications_failed'] ?? -1) === 1 && ($auditFailDetails['transport_accepted'] ?? true) === false && ($auditFailDetails['delivery_confirmed'] ?? true) === false && ($auditFailDetails['status'] ?? '') === 'failed' && str_contains((string) ($auditFailDetails['error'] ?? ''), 'wp_mail'), [$runFail, $auditFailDetails]);
    remove_filter('pre_wp_mail', $mailFail, 10);

    $wpdb->query($wpdb->prepare('UPDATE ' . OSH_Plugin::table('notifications') . " SET next_attempt_at = %s WHERE rule_id = %d AND product_id = %d AND status = 'pending'", wp_date('Y-m-d H:i:s', time() - 5), $notifyRule, $notifyProduct));
    $mailError = function ($pre, $atts) {
        return $pre !== null ? $pre : new WP_Error('mail_failed', 'SMTP connection refused');
    };
    add_filter('pre_wp_mail', $mailError, 10, 2);
    $runError = OSH_Automation::drainNotificationQueue(20, 15);
    $auditError = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'automation_notify' AND object_id = %d ORDER BY id DESC LIMIT 1", $notifyProduct));
    $auditErrorDetails = $auditError ? (json_decode((string) $auditError->details, true) ?: []) : [];
    osh_check('wp_mail WP_Error is recorded as failed with its error', (int) ($runError['failed'] ?? -1) === 1 && ($auditErrorDetails['transport_accepted'] ?? true) === false && ($auditErrorDetails['delivery_confirmed'] ?? true) === false && str_contains((string) ($auditErrorDetails['error'] ?? ''), 'SMTP connection refused'), [$runError, $auditErrorDetails]);
    remove_filter('pre_wp_mail', $mailError, 10);

    $mails = [];
    add_filter('pre_wp_mail', $mailSuccess, 10, 2);
    $invalidEmailFilter = static function ($email) {
        return 'not-an-email';
    };
    add_filter('osh_notification_email', $invalidEmailFilter, 10, 1);
    $runInvalid = OSH_Automation::run();
    $auditInvalid = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'automation_notify' AND object_id = %d ORDER BY id DESC LIMIT 1", $notifyProduct));
    $auditInvalidDetails = $auditInvalid ? (json_decode((string) $auditInvalid->details, true) ?: []) : [];
    osh_check('invalid notification recipient fails without calling wp_mail', (int) ($runInvalid['notifications_sent'] ?? -1) === 0 && (int) ($runInvalid['notifications_failed'] ?? -1) === 1 && count($mails) === 0 && ($auditInvalidDetails['transport_accepted'] ?? true) === false && ($auditInvalidDetails['delivery_confirmed'] ?? true) === false && str_contains((string) ($auditInvalidDetails['error'] ?? ''), 'گیرنده'), [$runInvalid, $auditInvalidDetails, $mails]);
    remove_filter('osh_notification_email', $invalidEmailFilter, 10);
    remove_filter('pre_wp_mail', $mailSuccess, 10);

    // Legacy audit rows from before 1.9 never delivered email and must not look sent or failed.
    $wpdb->insert($A, [
        'created_at' => current_time('mysql'),
        'user_id' => 1,
        'action' => 'automation_notify',
        'object_type' => 'product',
        'object_id' => $notifyProduct,
        'details' => wp_json_encode(['rule' => $notifyRule, 'stock' => 2]),
    ]);

    $_GET = ['page' => 'osh-automation'];
    ob_start();
    OSH_Plugin::pageAutomation();
    $automationHtml = (string) ob_get_clean();
    osh_check('automation UI shows real email action and delivery history', str_contains($automationHtml, 'ایمیل هشدار') && str_contains($automationHtml, 'آخرین اعلان‌های ایمیل') && str_contains($automationHtml, 'پذیرفته‌شده توسط انتقال‌دهنده') && str_contains($automationHtml, 'ناموفق') && !str_contains($automationHtml, 'Warning:') && !str_contains($automationHtml, 'Fatal error'), mb_substr($automationHtml, 0, 160));
    osh_check('automation UI labels legacy audit rows as unknown, not sent', str_contains($automationHtml, 'نامشخص (ثبت قدیمی)'), mb_substr($automationHtml, 0, 160));
    osh_check('automation UI explicitly disclaims guaranteed inbox delivery', str_contains($automationHtml, 'تضمین رسیدن به صندوق ورودی نیست'), 'help text missing');
    $_GET = [];

    foreach ($pausedRules as $pausedRule) {
        $wpdb->update($AR, ['active' => (int) $pausedRule->active], ['id' => (int) $pausedRule->id]);
    }
    $pausedRules = [];
    osh_check('intentional failure case is not represented as sent', !empty($auditErrorDetails['error']));
} finally {
    remove_all_filters('pre_http_request');
    remove_all_filters('pre_wp_mail');
    remove_all_filters('osh_notification_email');
    foreach ($pausedRules as $pausedRule) {
        if (!empty($pausedRule->id)) {
            $wpdb->update($AR, ['active' => (int) $pausedRule->active], ['id' => (int) $pausedRule->id]);
        }
    }
    OSH_Plugin::updateChannel('telegram', $oldSettings, $oldStatus);
    foreach ($jobIds as $jobId) {
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_job', [$jobId], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_job', [$jobId]);
        $wpdb->delete($J, ['id' => $jobId]);
    }
    foreach ($campaignIds as $campaignId) {
        as_unschedule_all_actions('osh_campaign_start', [$campaignId], 'omniseller-hub');
        as_unschedule_all_actions('osh_campaign_end', [$campaignId], 'omniseller-hub');
        $wpdb->delete($CPD, ['campaign_id' => $campaignId]);
        $wpdb->delete($C, ['id' => $campaignId]);
    }
    foreach ($ruleIds as $ruleId) {
        $wpdb->delete($R, ['id' => $ruleId]);
    }
    foreach ($autoRuleIds as $autoRuleId) {
        $wpdb->delete($AR, ['id' => $autoRuleId]);
    }
    foreach ($historyIds as $historyId) {
        $wpdb->delete($H, ['id' => $historyId]);
    }
    foreach ($productIds as $productId) {
        $wpdb->delete($CP, ['product_id' => $productId]);
        $wpdb->delete($H, ['product_id' => $productId]);
        $wpdb->delete(OSH_Plugin::table('channel_product_state'), ['product_id' => $productId]);
        $product = wc_get_product($productId);
        if ($product) {
            $product->delete(true);
        }
    }
    foreach ($termIds as $termId) {
        wp_delete_term($termId, 'product_cat');
    }
    $wpdb->query($wpdb->prepare("DELETE FROM {$A} WHERE id > %d", $maxAuditId));
    $_GET = [];
}
osh_summary();
