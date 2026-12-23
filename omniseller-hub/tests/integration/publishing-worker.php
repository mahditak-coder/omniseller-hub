<?php
/**
 * Child worker used by test-publishing-concurrency.php.
 * Runs inside WordPress via WP-CLI eval-file, blocks on a file barrier and
 * stubs every outbound messenger request (no real Telegram/Bale call).
 */
require_once __DIR__ . '/bootstrap.php';

$mode = (string) getenv('OSH_PW_MODE');
$barrier = (string) getenv('OSH_PW_BARRIER');
$slot = (string) getenv('OSH_PW_SLOT');
$httpLog = (string) getenv('OSH_PW_HTTP_LOG');
$waitForGo = static function () use ($barrier, $slot): void {
    if ($barrier === '') {
        return;
    }
    file_put_contents($barrier . '/ready-' . $slot, '1');
    $deadline = microtime(true) + 25;
    while (!file_exists($barrier . '/go') && microtime(true) < $deadline) {
        clearstatcache(true, $barrier . '/go');
        usleep(2000);
    }
};

$mock = static function ($preempt, $args, $url) use ($httpLog) {
    if ($preempt !== false) {
        return $preempt;
    }
    if (!is_string($url) || !str_contains($url, '/bot')) {
        return new WP_Error('osh_pw_ignored_http', 'Unrelated HTTP request ignored by the publishing concurrency worker.');
    }
    $body = (array) ($args['body'] ?? []);
    if ($httpLog !== '') {
        file_put_contents($httpLog, wp_json_encode(['url' => (string) $url, 'body' => $body], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    }
    $isEdit = str_contains((string) $url, '/editMessage');
    $messageId = $isEdit ? (int) ($body['message_id'] ?? 0) : wp_rand(10000, 999999);
    return [
        'response' => ['code' => 200, 'message' => 'OK'],
        'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => $messageId]]),
        'headers' => [],
        'cookies' => [],
    ];
};
add_filter('pre_http_request', $mock, 10, 3);

$slowMs = (int) getenv('OSH_PW_SLOW_MS');
if ($slowMs > 0) {
    $slept = false;
    add_filter('query', static function (string $query) use ($slowMs, &$slept): string {
        if (!$slept && str_starts_with(ltrim($query), 'INSERT INTO') && str_contains($query, 'osh_jobs')) {
            $slept = true;
            usleep($slowMs * 1000);
        }
        return $query;
    }, 10);
}

$out = [];
if ($mode === 'bulk_task') {
    $taskId = (string) getenv('OSH_PW_TASK_ID');
    $limit = max(1, (int) (getenv('OSH_PW_LIMIT') ?: 10));
    $waitForGo();
    $out = OSH_Tasks::process($taskId, $limit);
} elseif ($mode === 'bulk_task_pause') {
    $taskId = (string) getenv('OSH_PW_TASK_ID');
    $limit = max(1, (int) (getenv('OSH_PW_LIMIT') ?: 1));
    add_action('osh_task_chunk_completed', static function (string $id) use ($taskId): void {
        if ($id === $taskId) {
            OSH_Tasks::pause($taskId);
        }
    }, 10, 1);
    $waitForGo();
    $out = OSH_Tasks::process($taskId, $limit);
} elseif ($mode === 'job') {
    $jobId = (int) getenv('OSH_PW_JOB_ID');
    $waitForGo();
    OSH_Plugin::processJob($jobId);
    global $wpdb;
    $job = $wpdb->get_row($wpdb->prepare('SELECT id, status, external_id, error FROM ' . OSH_Plugin::table('jobs') . ' WHERE id = %d', $jobId));
    $out = ['job' => $job ? (array) $job : null];
} elseif ($mode === 'recover_tasks') {
    $waitForGo();
    $out = OSH_Tasks::recover();
} elseif ($mode === 'recover_jobs') {
    delete_transient('osh_job_recover');
    $waitForGo();
    $out = ['recovered' => OSH_Queue::recoverJobs()];
}
file_put_contents($barrier . '/result-' . $slot, wp_json_encode($out, JSON_UNESCAPED_UNICODE));
exit(0);
