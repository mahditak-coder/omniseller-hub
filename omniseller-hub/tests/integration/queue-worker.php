<?php
/**
 * Child worker used by test-queue-concurrency.php. Runs inside WordPress via
 * WP-CLI eval-file and blocks on a file barrier so multiple workers start together.
 */
require_once __DIR__ . '/bootstrap.php';

$mode = (string) getenv('OSH_QW_MODE');
$barrier = (string) getenv('OSH_QW_BARRIER');
$slot = (string) getenv('OSH_QW_SLOT');
$waitForGo = static function () use ($barrier, $slot): void {
    if ($barrier === '') {
        return;
    }
    file_put_contents($barrier . '/ready-' . $slot, '1');
    $deadline = microtime(true) + 20;
    while (!file_exists($barrier . '/go') && microtime(true) < $deadline) {
        clearstatcache(true, $barrier . '/go');
        usleep(2000);
    }
};

if ($mode === 'enqueue') {
    $waitForGo();
    $payload = json_decode((string) getenv('OSH_QW_PAYLOAD'), true) ?: [];
    $id = OSH_Plugin::enqueue(
        (string) getenv('OSH_QW_CHANNEL'),
        (string) getenv('OSH_QW_ACTION'),
        $payload,
        (string) getenv('OSH_QW_DEDUPE')
    );
    file_put_contents($barrier . '/result-' . $slot, (string) $id);
    exit(0);
}

if ($mode === 'process') {
    $jobId = (int) getenv('OSH_QW_JOB_ID');
    $log = (string) getenv('OSH_QW_HTTP_LOG');
    $delay = (int) getenv('OSH_QW_HTTP_DELAY_US');
    $releaseJobLock = getenv('OSH_QW_RELEASE_JOB_LOCK') === '1';
    add_filter('pre_http_request', static function ($preempt, $args, $url) use ($log, $delay, $releaseJobLock, $jobId, $barrier) {
        if ($preempt !== false) {
            return $preempt;
        }
        // Only stub and count the connector request under test. WordPress
        // cron/async loopback requests must never be counted as Telegram sends.
        if (!is_string($url) || !str_contains($url, '/bot')) {
            return new WP_Error('osh_qw_ignored_http', 'Unrelated HTTP request ignored by the queue concurrency worker.');
        }
        if ($log !== '') {
            file_put_contents($log, "request\n", FILE_APPEND | LOCK_EX);
        }
        if ($releaseJobLock) {
            $releaseSignal = $barrier . '/release-job-lock';
            $deadline = microtime(true) + 10;
            while (!file_exists($releaseSignal) && microtime(true) < $deadline) {
                clearstatcache(true, $releaseSignal);
                usleep(2000);
            }
            $lockName = 'osh_l_' . substr(md5((defined('DB_NAME') ? DB_NAME : '') . ':' . $GLOBALS['wpdb']->prefix . ':job_' . $jobId), 0, 40);
            OSH_DB::releaseLock($lockName);
        }
        if ($delay > 0) {
            usleep($delay);
        }
        return [
            'response' => ['code' => 200, 'message' => 'OK'],
            'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 9090]]),
            'headers' => [],
            'cookies' => [],
        ];
    }, 10, 3);
    $waitForGo();
    OSH_Plugin::processJob($jobId);
    file_put_contents($barrier . '/result-' . $slot, 'done');
    exit(0);
}

fwrite(STDERR, "Unknown worker mode\n");
exit(3);
