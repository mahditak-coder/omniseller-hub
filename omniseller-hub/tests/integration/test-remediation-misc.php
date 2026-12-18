<?php
/** RC remediation P1 hardening: timezone display, Telegram verification/redaction, uninstall cleanup, CSV neutralization. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;

// CD-06: site-local MySQL datetime must display in site timezone regardless of PHP timezone.
$oldTimezoneOption = get_option('timezone_string', '');
$oldPhpTz = date_default_timezone_get();
try {
    update_option('timezone_string', 'Asia/Tehran');
    date_default_timezone_set('UTC');
    osh_check('jdate uses wp_timezone when PHP runs in UTC', OSH_Utils::jdate('2026-03-21 10:00:00') === '۱ فروردین ۱۴۰۵ · ۱۰:۰۰', OSH_Utils::jdate('2026-03-21 10:00:00'));
    osh_check('jdate converts a different site timezone consistently', OSH_Utils::jdate('2026-03-21 10:00:00', true, new DateTimeZone('Europe/Berlin')) === '۱ فروردین ۱۴۰۵ · ۱۰:۰۰', OSH_Utils::jdate('2026-03-21 10:00:00', true, new DateTimeZone('Europe/Berlin')));
} finally {
    date_default_timezone_set($oldPhpTz);
    if ($oldTimezoneOption === '') {
        delete_option('timezone_string');
    } else {
        update_option('timezone_string', $oldTimezoneOption);
    }
}


// CD-09: explicit Telegram verification metadata and universal token redaction.
$telegram = OSH_Plugin::channel('telegram');
$oldSettings = $telegram ? (json_decode((string) $telegram->settings, true) ?: []) : [];
$oldStatus = $telegram->status ?? 'inactive';
$oldVerified = get_option(OSH_Telegram_Connector::VERIFIED_OPTION, null);
$jobsTable = OSH_Plugin::table('jobs');
$jobIds = [];
$productIds = [];
try {
    update_option(OSH_Telegram_Connector::VERIFIED_OPTION, ['fingerprint' => 'stale', 'verified_at' => time() - 3600], false);
    OSH_Plugin::updateChannel('telegram', ['token' => OSH_Plugin::encrypt('123456:TESTTOKEN'), 'chat_id' => '@osh_chan'], 'active');
    $wpdb->insert($jobsTable, ['created_at' => current_time('mysql'), 'channel_key' => 'telegram', 'action' => 'publish_product', 'payload' => '{}', 'status' => 'done', 'attempts' => 1, 'updated_at' => current_time('mysql')]);
    $jobIds[] = (int) $wpdb->insert_id;
    $connector = OSH_Connector_Registry::get('telegram');
    $staleStatus = $connector->status();
    osh_check('old successful job never infers Telegram verification without matching credentials', empty($staleStatus['verified']), $staleStatus);

    $tgCalls = [];
    $tgHttp = function ($pre, $args, $url) use (&$tgCalls) {
        if (is_array($pre) || is_wp_error($pre)) {
            return $pre;
        }
        $method = basename((string) parse_url((string) $url, PHP_URL_PATH));
        $tgCalls[] = $method;
        $body = match ($method) {
            'getMe' => ['ok' => true, 'result' => ['id' => 12345, 'username' => 'osh_test_bot']],
            'getChat' => ['ok' => true, 'result' => ['type' => 'channel', 'title' => 'کانال آزمایشی']],
            'getChatMember' => ['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => true]],
            default => ['ok' => false, 'description' => 'unexpected'],
        };
        return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => wp_json_encode($body), 'headers' => [], 'cookies' => []];
    };
    add_filter('pre_http_request', $tgHttp, 10, 3);
    $tgOk = $connector->test();
    remove_filter('pre_http_request', $tgHttp, 10);
    $verifiedOption = get_option(OSH_Telegram_Connector::VERIFIED_OPTION, []);
    $verifiedJson = wp_json_encode($verifiedOption);
    $verifiedStatus = $connector->status();
    osh_check('successful Telegram connection test stores explicit credential-fingerprint verification', !empty($tgOk['ok']) && $tgCalls === ['getMe', 'getChat', 'getChatMember'] && !empty($verifiedStatus['verified']) && str_contains((string) ($verifiedStatus['detail'] ?? ''), 'اتصال تأییدشده') && !empty($verifiedOption['verified_at']), [$tgOk, $verifiedStatus, $verifiedOption]);
    osh_check('stored Telegram verification metadata never contains raw token or chat id', !str_contains((string) $verifiedJson, 'TESTTOKEN') && !str_contains((string) $verifiedJson, '@osh_chan') && isset($verifiedOption['fingerprint']), $verifiedJson);

    OSH_Plugin::updateChannel('telegram', ['token' => OSH_Plugin::encrypt('123456:TESTTOKEN'), 'chat_id' => '@osh_other'], 'active');
    $changedStatus = $connector->status();
    osh_check('changing Telegram chat invalidates prior verification', empty($changedStatus['verified']), $changedStatus);
    OSH_Plugin::updateChannel('telegram', ['token' => OSH_Plugin::encrypt('123456:TESTTOKEN'), 'chat_id' => '@osh_chan'], 'active');

    $tgTimeout = static fn ($pre, $args, $url) => new WP_Error('http_request_failed', 'cURL error 28: https://api.telegram.org/bot123456:TESTTOKEN/getMe timed out');
    add_filter('pre_http_request', $tgTimeout, 10, 3);
    $tgFailed = $connector->test();
    remove_filter('pre_http_request', $tgTimeout, 10);
    $afterFail = $connector->status();
    osh_check('failed Telegram test clears verification and redacts token', empty($tgFailed['ok']) && str_contains((string) ($tgFailed['error'] ?? ''), '[REDACTED]') && !str_contains(wp_json_encode($tgFailed), 'TESTTOKEN') && empty($afterFail['verified']), [$tgFailed, $afterFail]);

    $product = osh_make_product(['name' => 'OSHR TG ' . wp_generate_password(5, false), 'stock' => 3]);
    $pid = $product->get_id();
    $productIds[] = $pid;
    $wpdb->replace(OSH_Plugin::table('channel_prices'), ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 90000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    $tgError = static fn ($pre, $args, $url) => new WP_Error('http_request_failed', 'cURL error 28: https://api.telegram.org/bot123456:TESTTOKEN/sendMessage timed out');
    add_filter('pre_http_request', $tgError, 10, 3);
    $deliverError = $connector->deliver('publish_product', ['product_id' => $pid]);
    remove_filter('pre_http_request', $tgError, 10);
    osh_check('publish transport errors redact Telegram token', empty($deliverError['ok']) && str_contains((string) ($deliverError['error'] ?? ''), '[REDACTED]') && !str_contains(wp_json_encode($deliverError), 'TESTTOKEN'), $deliverError);

    $tgHttpBodyLeak = static fn ($pre, $args, $url) => ['response' => ['code' => 400, 'message' => 'Bad Request'], 'body' => wp_json_encode(['ok' => false, 'description' => 'bad url https://api.telegram.org/bot123456:TESTTOKEN/sendMessage']), 'headers' => [], 'cookies' => []];
    add_filter('pre_http_request', $tgHttpBodyLeak, 10, 3);
    $deliverBody = $connector->deliver('publish_product', ['product_id' => $pid]);
    remove_filter('pre_http_request', $tgHttpBodyLeak, 10);
    osh_check('publish HTTP error bodies redact Telegram token', empty($deliverBody['ok']) && str_contains((string) ($deliverBody['error'] ?? ''), '[REDACTED]') && !str_contains(wp_json_encode($deliverBody), 'TESTTOKEN'), $deliverBody);
} finally {
    remove_all_filters('pre_http_request');
    OSH_Plugin::updateChannel('telegram', $oldSettings, $oldStatus);
    if ($oldVerified === null) {
        delete_option(OSH_Telegram_Connector::VERIFIED_OPTION);
    } else {
        update_option(OSH_Telegram_Connector::VERIFIED_OPTION, $oldVerified, false);
    }
    foreach ($jobIds as $jobId) {
        $wpdb->delete($jobsTable, ['id' => $jobId]);
    }
    foreach ($productIds as $productId) {
        $wpdb->delete(OSH_Plugin::table('channel_prices'), ['product_id' => $productId]);
        $p = wc_get_product($productId);
        if ($p) {
            $p->delete(true);
        }
    }
}


// CD-11: CSV export neutralizes spreadsheet formula prefixes.
$csvCases = [
    '=SUM(A1)' => "'=SUM(A1)",
    '+1+2' => "'+1+2",
    '-2+3' => "'-2+3",
    '@cmd' => "'@cmd",
    "\t=1" => "'\t=1",
    '120000' => '120000',
    'applied' => 'applied',
];
$csvOk = true;
foreach ($csvCases as $raw => $expected) {
    if (OSH_Plugin::csvSafeCell($raw) !== $expected) {
        $csvOk = false;
    }
}
osh_check('CSV cells neutralize spreadsheet formula prefixes without altering normal values', $csvOk, array_map([OSH_Plugin::class, 'csvSafeCell'], array_keys($csvCases)));
$reportsSource = (string) file_get_contents(OSH_DIR . 'includes/class-osh-admin-reports.php');
osh_check('price history CSV export maps every cell through formula neutralization', str_contains($reportsSource, "array_map([self::class, 'csvSafeCell'], array_values(\$row))"));


// CD-10: deactivation clears plugin schedules/transients without touching store data.
$channelsBefore = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . OSH_Plugin::table('channels'));
$intervalBefore = get_option('osh_automation_interval', null);
try {
    update_option('osh_automation_interval', 'hourly', false);
    set_transient('osh_tg_preview_123', ['x' => 1], 300);
    set_transient('osh_price_preview_123', ['x' => 1], 300);
    set_transient('osh_n_55_test', 1, 300);
    set_transient('osh_tfc_test', 'xml', 300);
    set_transient('osh_blocked_campaign_retry', 1, 300);
    if (function_exists('as_schedule_single_action')) {
        as_schedule_single_action(time() + 3600, 'osh_campaign_start', [987654], 'omniseller-hub');
        as_schedule_single_action(time() + 3600, 'osh_process_job', [987654], 'omniseller-hub');
        as_schedule_recurring_action(time() + 3600, 3600, 'osh_run_automation', [], 'omniseller-hub');
    }
    OSH_Plugin::deactivate();
    $schedulesLeft = 0;
    if (function_exists('as_next_scheduled_action')) {
        foreach (['osh_campaign_start', 'osh_process_job', 'osh_run_automation'] as $hook) {
            if (as_next_scheduled_action($hook, [], 'omniseller-hub') !== false) {
                $schedulesLeft++;
            }
        }
        // Check specific campaign/job args too (as_next_scheduled_action without args supports any args only if null).
        if (as_next_scheduled_action('osh_campaign_start', [987654], 'omniseller-hub') !== false) {
            $schedulesLeft++;
        }
    }
    osh_check('deactivation unschedules plugin Action Scheduler hooks', $schedulesLeft === 0, $schedulesLeft);
    osh_check('deactivation clears plugin transients', get_transient('osh_tg_preview_123') === false && get_transient('osh_n_55_test') === false && get_transient('osh_tfc_test') === false && get_transient('osh_blocked_campaign_retry') === false && get_transient('osh_price_preview_123') === false);
    osh_check('deactivation preserves durable store data and options', (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . OSH_Plugin::table('channels')) === $channelsBefore && get_option('osh_automation_interval') === 'hourly', get_option('osh_automation_interval'));
} finally {
    if ($intervalBefore === null) {
        delete_option('osh_automation_interval');
    } else {
        update_option('osh_automation_interval', $intervalBefore, false);
    }
}

osh_summary();
