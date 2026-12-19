<?php
/** Security invariants: handler guards, AJAX checks, capabilities, validation, secrets, idempotency. */
require_once __DIR__ . '/bootstrap.php';

global $wpdb;
$source = (string) file_get_contents(OSH_DIR . 'omniseller-hub.php');

// Every registered admin-post handler must call guard().
preg_match_all("/add_action\('admin_post_(osh_[a-z0-9_]+)', \[self::class, '([a-zA-Z0-9_]+)'\]\)/", $source, $matches, PREG_SET_ORDER);
osh_check('admin-post handlers were found', count($matches) >= 30, count($matches));
$unguarded = [];
foreach ($matches as $match) {
    $body = osh_method_body($source, $match[2]);
    if ($body !== null && !str_contains($body, 'guard(')) {
        // Channel handlers delegate to one shared private helper that owns the guard.
        if (preg_match('/self::([a-zA-Z0-9_]+)\(/', $body, $delegate)) {
            $body = osh_method_body($source, $delegate[1]);
        }
    }
    if ($body === null || !str_contains($body, 'guard(')) {
        $unguarded[] = $match[1] . ' -> ' . $match[2];
    }
}
osh_check('every admin-post handler calls guard()', $unguarded === [], $unguarded);

$productsSource = (string) file_get_contents(OSH_DIR . 'includes/class-osh-admin-products.php');
$ajax = osh_method_body($productsSource, 'ajaxBatchStatus') ?? '';
osh_check('AJAX handler verifies its nonce', str_contains($ajax, 'check_ajax_referer'));
osh_check('AJAX handler checks the capability', str_contains($ajax, 'current_user_can'));

// Real role checks, not assumptions.
require_once ABSPATH . 'wp-admin/includes/user.php';
$subscriberId = wp_insert_user(['user_login' => 'osh_sub_' . wp_generate_password(6, false), 'user_pass' => wp_generate_password(16), 'user_email' => 'sub' . wp_generate_password(6, false) . '@example.test', 'role' => 'subscriber']);
wp_set_current_user($subscriberId);
osh_check('a subscriber cannot manage WooCommerce', !current_user_can(OSH_Plugin::CAP));
wp_set_current_user(1);
osh_check('an administrator can manage WooCommerce', current_user_can(OSH_Plugin::CAP));
wp_delete_user($subscriberId);
wp_set_current_user(1);

// Nonce mechanism used by the handlers.
$nonce = wp_create_nonce('osh_test_action');
osh_check('a valid nonce verifies', wp_verify_nonce($nonce, 'osh_test_action') !== false);
osh_check('a forged nonce fails', wp_verify_nonce('forged', 'osh_test_action') === false);

// Input validation and sanitization.
osh_check('sale above regular is rejected', empty(OSH_Pricing::validatePrices(100000, 120000)['ok']));
$filters = OSH_Plugin::reportFilters(['from' => 'not-a-date', 'to' => '<script>', 'channel' => '<script>alert(1)</script>']);
osh_check('report filters sanitize channel', (bool) preg_match('/^[a-z0-9_-]*$/', $filters[2]), $filters[2]);
osh_check('report filters fall back on bad dates', $filters[0] <= $filters[1] && (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters[0]));
osh_check('legacy plaintext secrets are rejected', OSH_Plugin::decrypt('plain:' . base64_encode('old-token')) === '');

// Array-shaped request fields are rejected rather than cast to strings/integers.
$arrayFilters = OSH_Plugin::reportFilters(['from' => ['2026-01-01'], 'to' => new stdClass(), 'channel' => ['telegram']]);
osh_check('report filters reject array-shaped dates and channel', (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $arrayFilters[0]) && (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $arrayFilters[1]) && $arrayFilters[2] === '', $arrayFilters);
$uploadCheck = OSH_Media::validateUpload(['error' => ['x'], 'tmp_name' => '/tmp/x', 'name' => 'x.png'], 'photo');
osh_check('upload validation rejects array-shaped file metadata', empty($uploadCheck['ok']), $uploadCheck);
$oldGet = $_GET;
$_GET = ['osh_notice' => rawurlencode('<b>تست</b>'), 'osh_type' => 'error'];
ob_start();
OSH_Plugin::notice();
$noticeHtml = (string) ob_get_clean();
$_GET = ['osh_notice' => ['nested'], 'osh_type' => ['error']];
ob_start();
OSH_Plugin::notice();
$emptyNotice = (string) ob_get_clean();
$_GET = $oldGet;
osh_check('notice escapes sanitized text and ignores arrays', str_contains($noticeHtml, 'osh-notice error') && !str_contains($noticeHtml, '<b>') && str_contains($noticeHtml, 'تست') && $emptyNotice === '', [$noticeHtml, $emptyNotice]);
$allRuntime = $source . $productsSource;
foreach (glob(OSH_DIR . 'includes/*.php') ?: [] as $runtimeFile) { $allRuntime .= (string) file_get_contents($runtimeFile); }
osh_check('no unauthenticated AJAX, REST or webhook surface is registered', !str_contains($allRuntime, 'wp_ajax_nopriv_') && !str_contains($allRuntime, 'register_rest_route') && !str_contains($allRuntime, 'rest_api_init'));

// A job can only be claimed once.
$jobs = OSH_Plugin::table('jobs');
$wpdb->insert($jobs, ['created_at' => current_time('mysql'), 'channel_key' => 'telegram', 'action' => 'test_claim', 'payload' => '{}', 'status' => 'pending', 'attempts' => 0, 'updated_at' => current_time('mysql')]);
$jobId = (int) $wpdb->insert_id;
OSH_Plugin::processJob($jobId);
OSH_Plugin::processJob($jobId);
$job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
osh_check('a job is claimed exactly once', (int) $job->attempts === 1, $job->attempts);
$wpdb->delete($jobs, ['id' => $jobId]);

// No unbounded catalog load in the paths that process products.
foreach (['applyChannelRules', 'applyPriceBatch'] as $method) {
    $body = osh_method_body($productsSource, $method);
    osh_check("{$method} is paginated", $body !== null && str_contains($body, "'paginate' => true") && !preg_match("/'limit'\s*=>\s*-1/", $body));
}

osh_summary();
