<?php
/**
 * Phase 3 P0-5: concurrent automation runs are serialized by a real advisory lock.
 */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$AR = OSH_Plugin::table('rules');
$A = OSH_Plugin::table('audit');
$suffix = wp_generate_password(6, false);
$maxAuditId = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$A}");
$pausedRuleIds = array_map('intval', $wpdb->get_col("SELECT id FROM {$AR} WHERE active = 1"));
$ruleId = 0;
$pid = 0;
$termId = 0;
$barrierDir = trailingslashit(WP_CONTENT_DIR) . 'osh-auto-test-' . wp_generate_password(10, false);
$wpBin = (string) (getenv('OSH_TEST_WP_BIN') ?: trim((string) shell_exec('command -v wp')));
$wpPath = (string) (getenv('OSH_TEST_WP_PATH') ?: rtrim(ABSPATH, '/\\'));
$worker = __DIR__ . '/automation-worker.php';

$cleanupBarrier = static function (string $dir): void {
    if ($dir === '' || !is_dir($dir)) {
        return;
    }
    foreach ((array) scandir($dir) as $file) {
        if ($file === '.' || $file === '..') {
            continue;
        }
        @unlink($dir . '/' . $file);
    }
    @rmdir($dir);
};

try {
    $term = wp_insert_term('OSH Auto Lock ' . $suffix, 'product_cat');
    $termId = is_wp_error($term) ? 0 : (int) $term['term_id'];
    $product = osh_make_product(['name' => 'OSH Auto Lock Product ' . $suffix, 'stock' => 1]);
    $pid = $product->get_id();
    if ($termId) {
        wp_set_object_terms($pid, [$termId], 'product_cat');
    }
    $wpdb->query('UPDATE ' . $AR . ' SET active = 0 WHERE active = 1');
    $wpdb->insert($AR, [
        'name' => 'OSH Auto Lock Rule ' . $suffix,
        'channel_key' => 'telegram',
        'category_id' => $termId,
        'operator' => 'lte',
        'threshold' => 5,
        'action' => 'notify',
        'active' => 1,
        'created_at' => current_time('mysql'),
    ]);
    $ruleId = (int) $wpdb->insert_id;
    osh_check('automation concurrency fixture is ready', $ruleId > 0 && $pid > 0 && $termId > 0, [$ruleId, $pid, $termId]);

    wp_mkdir_p($barrierDir);
    $mailLog = $barrierDir . '/mail.log';
    $baseEnv = getenv();
    if (!is_array($baseEnv)) {
        $baseEnv = [];
    }
    $procs = [];
    $specs = ['a', 'b'];
    foreach ($specs as $slot) {
        $env = array_merge($baseEnv, [
            'OSH_TEST_ALLOW_WRITE' => '1',
            'OSH_AW_BARRIER' => $barrierDir,
            'OSH_AW_SLOT' => $slot,
            'OSH_AW_MAIL_LOG' => $mailLog,
            'OSH_AW_MAIL_DELAY_US' => '800000',
        ]);
        $cmd = [PHP_BINARY, '-d', 'memory_limit=512M', $wpBin, 'eval-file', $worker, '--path=' . $wpPath, '--allow-root'];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $barrierDir . '/out-' . $slot, 'w'],
            2 => ['file', $barrierDir . '/err-' . $slot, 'w'],
        ];
        $pipes = [];
        $proc = proc_open($cmd, $descriptors, $pipes, null, $env);
        if (is_resource($proc)) {
            fclose($pipes[0]);
            $procs[$slot] = $proc;
        }
    }
    $deadline = microtime(true) + 20;
    do {
        $ready = count($procs) === count($specs);
        foreach ($specs as $slot) {
            if (!file_exists($barrierDir . '/ready-' . $slot)) {
                $ready = false;
                break;
            }
        }
        if ($ready) {
            break;
        }
        usleep(5000);
    } while (microtime(true) < $deadline);
    file_put_contents($barrierDir . '/go', '1');
    $results = [];
    foreach ($procs as $slot => $proc) {
        $exit = proc_close($proc);
        $raw = trim((string) @file_get_contents($barrierDir . '/result-' . $slot));
        $results[$slot] = [
            'exit' => $exit,
            'result' => json_decode($raw, true) ?: [],
            'raw' => $raw,
            'err' => trim((string) @file_get_contents($barrierDir . '/err-' . $slot)),
        ];
    }
    $parsed = array_column($results, 'result');
    $exits = array_column($results, 'exit');
    $skipped = array_filter($parsed, static fn ($row) => !empty($row['skipped']));
    $ran = array_filter($parsed, static fn ($row) => empty($row['skipped']));
    $mailCalls = file_exists($mailLog) ? count(array_filter(explode("\n", (string) file_get_contents($mailLog)))) : 0;
    $auditCalls = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$A} WHERE action = 'automation_run' AND id > %d", $maxAuditId));
    osh_check('two parallel automation runs execute exactly once and skip the other', count($results) === 2 && count(array_filter($exits, static fn ($exit) => $exit === 0)) === 2 && count($ran) === 1 && count($skipped) === 1 && $mailCalls === 1 && $auditCalls === 1, [$results, $mailCalls, $auditCalls]);
    $winner = array_values($ran)[0] ?? [];
    osh_check('the winning automation run sends one notification and records it', (int) ($winner['notifications_sent'] ?? 0) === 1 && (int) ($winner['rules'] ?? 0) === 1 && (int) ($winner['actions'] ?? 0) === 1, $winner);
    $lockName = 'osh_l_' . substr(md5((defined('DB_NAME') ? DB_NAME : '') . ':' . $wpdb->prefix . ':automation'), 0, 40);
    $lockFree = (int) $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $lockName));
    osh_check('automation advisory lock is released after the run', $lockFree === 1, $lockFree);
} finally {
    if ($ruleId > 0) {
        OSH_Automation::clearNotificationCooldown($ruleId, $pid, 'phase3@example.test', 'telegram');
        $wpdb->delete($AR, ['id' => $ruleId]);
    }
    if ($pausedRuleIds) {
        $placeholders = implode(',', array_fill(0, count($pausedRuleIds), '%d'));
        $wpdb->query($wpdb->prepare("UPDATE {$AR} SET active = 1 WHERE id IN ({$placeholders})", ...$pausedRuleIds));
    }
    if ($pid > 0) {
        wp_delete_post($pid, true);
    }
    if ($termId > 0) {
        wp_delete_term($termId, 'product_cat');
    }
    $wpdb->query($wpdb->prepare("DELETE FROM {$A} WHERE id > %d", $maxAuditId));
    $cleanupBarrier($barrierDir);
}
osh_summary();
