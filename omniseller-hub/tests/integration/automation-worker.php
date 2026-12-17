<?php
/**
 * Child worker used by test-automation-concurrency.php. Runs inside WordPress
 * via WP-CLI eval-file and blocks on a file barrier so two runs start together.
 */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();

$barrier = (string) getenv('OSH_AW_BARRIER');
$slot = (string) getenv('OSH_AW_SLOT');
$log = (string) getenv('OSH_AW_MAIL_LOG');
$delay = (int) getenv('OSH_AW_MAIL_DELAY_US');
add_filter('osh_notification_email', static fn () => 'phase3@example.test');
add_filter('pre_wp_mail', static function ($preempt, $atts) use ($log, $delay) {
    if ($preempt !== null) {
        return $preempt;
    }
    if ($log !== '') {
        file_put_contents($log, "mail\n", FILE_APPEND | LOCK_EX);
    }
    if ($delay > 0) {
        usleep($delay);
    }
    return true;
}, 10, 2);

if ($barrier !== '') {
    file_put_contents($barrier . '/ready-' . $slot, '1');
    $deadline = microtime(true) + 20;
    while (!file_exists($barrier . '/go') && microtime(true) < $deadline) {
        clearstatcache(true, $barrier . '/go');
        usleep(2000);
    }
}

$result = OSH_Automation::run();
file_put_contents($barrier . '/result-' . $slot, wp_json_encode([
    'skipped' => !empty($result['skipped']),
    'rules' => (int) ($result['rules'] ?? 0),
    'actions' => (int) ($result['actions'] ?? 0),
    'notifications_sent' => (int) ($result['notifications_sent'] ?? 0),
    'details' => $result['details'] ?? [],
]));
exit(0);
