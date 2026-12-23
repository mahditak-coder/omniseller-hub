<?php
/**
 * Real multi-worker concurrency for coordinated bulk publishing.
 * Spawns separate WP-CLI worker processes with a file barrier and a strict
 * HTTP mock; no real Telegram/Bale request is ever sent.
 */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$J = OSH_Plugin::table('jobs');
$T = OSH_Plugin::table('tasks');
$CS = OSH_Plugin::table('channel_product_state');
$CP = OSH_Plugin::table('channel_prices');
$A = OSH_Plugin::table('audit');
$suffix = wp_generate_password(6, false);
$wpBin = (string) (getenv('OSH_TEST_WP_BIN') ?: trim((string) shell_exec('command -v wp')));
$wpPath = (string) (getenv('OSH_TEST_WP_PATH') ?: rtrim(ABSPATH, '/\\'));
$worker = __DIR__ . '/publishing-worker.php';
$httpLog = sys_get_temp_dir() . '/osh-pub-http-' . $suffix . '.log';
$productIds = [];
$taskIds = [];
$baseMaxJob = (int) $wpdb->get_var("SELECT COALESCE(MAX(id),0) FROM {$J}");
$baseMaxAudit = (int) $wpdb->get_var("SELECT COALESCE(MAX(id),0) FROM {$A}");
$telegram = OSH_Plugin::channel('telegram');
$oldSettings = $telegram ? (json_decode((string) $telegram->settings, true) ?: []) : [];
$oldStatus = $telegram->status ?? 'inactive';
$oldVerification = get_option('osh_telegram_verification', '__missing__');
$oldAllowPrivate = get_option('osh_allow_private_links', '__missing__');
$oldAutoTelegram = get_option('osh_auto_publish_new_telegram', '__missing__');

$removeDir = static function (string $dir): void {
    if ($dir === '' || !is_dir($dir)) {
        return;
    }
    foreach ((array) scandir($dir) as $file) {
        if ($file === '.' || $file === '..') {
            continue;
        }
        $path = $dir . '/' . $file;
        is_dir($path) ? @rmdir($path) : @unlink($path);
    }
    @rmdir($dir);
};

$runWorkers = static function (array $specs) use ($wpBin, $wpPath, $worker, $httpLog): array {
    $barrier = sys_get_temp_dir() . '/osh-pub-barrier-' . wp_generate_password(8, false);
    mkdir($barrier, 0700, true);
    $baseEnv = getenv();
    if (!is_array($baseEnv)) {
        $baseEnv = [];
    }
    $procs = [];
    foreach ($specs as $slot => $spec) {
        $env = array_merge($baseEnv, [
            'OSH_TEST_ALLOW_WRITE' => '1',
            'OSH_PW_BARRIER' => $barrier,
            'OSH_PW_SLOT' => (string) $slot,
            'OSH_PW_HTTP_LOG' => $httpLog,
        ], $spec);
        $cmd = [PHP_BINARY, '-d', 'memory_limit=512M', $wpBin, 'eval-file', $worker, '--path=' . $wpPath, '--allow-root'];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $barrier . '/out-' . $slot, 'w'],
            2 => ['file', $barrier . '/err-' . $slot, 'w'],
        ];
        $pipes = [];
        $proc = proc_open($cmd, $descriptors, $pipes, null, $env);
        if (is_resource($proc)) {
            fclose($pipes[0]);
            $procs[$slot] = $proc;
        }
    }
    $deadline = microtime(true) + 25;
    do {
        $ready = count($procs) === count($specs);
        foreach (array_keys($specs) as $slot) {
            if (!file_exists($barrier . '/ready-' . $slot)) {
                $ready = false;
                break;
            }
        }
        if ($ready) {
            break;
        }
        usleep(5000);
    } while (microtime(true) < $deadline);
    file_put_contents($barrier . '/go', '1');
    $results = [];
    foreach ($procs as $slot => $proc) {
        $exit = proc_close($proc);
        $raw = (string) @file_get_contents($barrier . '/result-' . $slot);
        $decoded = json_decode($raw, true);
        $results[$slot] = [
            'exit' => $exit,
            'result' => is_array($decoded) ? $decoded : null,
            'raw' => $raw,
            'err' => trim((string) @file_get_contents($barrier . '/err-' . $slot)),
        ];
    }
    foreach ((array) scandir($barrier) as $file) {
        if ($file !== '.' && $file !== '..') {
            @unlink($barrier . '/' . $file);
        }
    }
    @rmdir($barrier);
    return $results;
};

$httpCount = static function () use ($httpLog): int {
    if (!file_exists($httpLog)) {
        return 0;
    }
    return count(array_filter(file($httpLog, FILE_IGNORE_NEW_LINES) ?: [], static fn ($line) => trim($line) !== ''));
};
$taskPayload = static function (array $ids): array {
    $items = [];
    foreach ($ids as $id) {
        $items[] = ['pair' => $id . ':telegram', 'product_id' => $id, 'channel' => 'telegram', 'action' => 'new'];
    }
    return ['items' => $items, 'total_items' => count($items), 'queued' => 0, 'failed' => 0, 'skipped' => [], 'failed_items' => []];
};
$publishJobFor = static function (int $productId) use ($wpdb, $J): ?object {
    return $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$J} WHERE action = 'publish_product' AND payload LIKE %s ORDER BY id DESC LIMIT 1",
        '%"product_id":' . $productId . '%'
    )) ?: null;
};
$publishJobsFor = static function (array $ids) use ($wpdb, $J): int {
    $count = 0;
    foreach ($ids as $id) {
        $count += (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$J} WHERE action = 'publish_product' AND payload LIKE %s",
            '%"product_id":' . $id . '%'
        ));
    }
    return $count;
};

try {
    update_option('osh_allow_private_links', 'yes', false);
    update_option('osh_auto_publish_new_telegram', 'no', false);
    $token = '123456:PHPUNIT-PUBCONC';
    $chat = '@osh_phpunit_conc_channel';
    OSH_Plugin::updateChannel('telegram', [
        'token' => OSH_Plugin::encrypt($token),
        'chat_id' => $chat,
        'stock_action' => 'update',
    ], 'active');
    update_option('osh_telegram_verification', [
        'fingerprint' => hash('sha256', 'telegram|' . $token . '|' . $chat),
        'verified_at' => time(),
        'access_verified' => true,
    ], false);

    for ($i = 1; $i <= 14; $i++) {
        $product = osh_make_product(['name' => 'OSH Pub Conc ' . $i . ' ' . $suffix, 'regular_price' => 100000, 'stock' => 5]);
        $productIds[] = $product->get_id();
    }

    // 1. Two real workers race for the same bulk task: exactly one claims the chunk,
    //    no duplicate jobs are created, and the other worker does not overlap.
    $bulkEight = array_slice($productIds, 0, 8);
    $taskId = OSH_Tasks::enqueue('bulk_publish', $taskPayload($bulkEight), 0);
    $taskIds[] = $taskId;
    osh_check('bulk task is queued for 8 products', $taskId !== '' && (int) OSH_Tasks::get($taskId)->total === 0, $taskId);
    $race = $runWorkers([
        'a' => ['OSH_PW_MODE' => 'bulk_task', 'OSH_PW_TASK_ID' => $taskId, 'OSH_PW_LIMIT' => '4', 'OSH_PW_SLOW_MS' => '1500'],
        'b' => ['OSH_PW_MODE' => 'bulk_task', 'OSH_PW_TASK_ID' => $taskId, 'OSH_PW_LIMIT' => '4'],
    ]);
    $okWorkers = array_values(array_filter($race, static fn ($w) => !empty($w['result']['ok'])));
    $busyWorkers = array_values(array_filter($race, static fn ($w) => empty($w['result']['ok'])));
    osh_check('exactly one of the two simultaneous workers claims the bulk task chunk', count($okWorkers) === 1 && count($busyWorkers) === 1 && $okWorkers[0]['result']['processed'] === 4, $race);
    osh_check('the busy worker does not overlap or create duplicate jobs', (int) $wpdb->get_var($wpdb->prepare('SELECT cursor_pos FROM ' . $T . ' WHERE id = %s', $taskId)) === 4 && $publishJobsFor($bulkEight) === 4, [$publishJobsFor($bulkEight), OSH_Tasks::get($taskId)]);

    $firstJobs = [];
    foreach ($bulkEight as $pid) {
        $job = $publishJobFor($pid);
        if ($job) {
            $firstJobs[] = $job;
        }
    }
    osh_check('four distinct publish jobs exist for the first chunk', count($firstJobs) === 4 && count(array_unique(array_map(static fn ($j) => $j->dedupe_key, $firstJobs))) === 4, array_map(static fn ($j) => $j->dedupe_key, $firstJobs));
    $httpBefore = $httpCount();
    $jobSpecs = [];
    foreach ($firstJobs as $index => $job) {
        $jobSpecs['j' . $index] = ['OSH_PW_MODE' => 'job', 'OSH_PW_JOB_ID' => (string) $job->id];
    }
    $jobRace = $runWorkers($jobSpecs);
    osh_check('four parallel job workers each process a distinct publish job', count(array_filter($jobRace, static fn ($w) => ($w['result']['job']['status'] ?? '') === 'done')) === 4, $jobRace);
    osh_check('four parallel publishers make exactly four mock HTTP calls', $httpCount() - $httpBefore === 4, $httpCount() - $httpBefore);
    $publishedFirst = 0;
    foreach (array_slice($bulkEight, 0, 4) as $pid) {
        $state = OSH_Channel_State::get($pid, 0, 'telegram');
        if ($state && $state->state === 'published' && $state->remote_id !== '') {
            $publishedFirst++;
        }
    }
    osh_check('the first four products have published state and stored remote ids', $publishedFirst === 4, $publishedFirst);

    // Resume the remaining four items after a new worker starts.
    $resume = $runWorkers([
        'c' => ['OSH_PW_MODE' => 'bulk_task', 'OSH_PW_TASK_ID' => $taskId, 'OSH_PW_LIMIT' => '4'],
    ]);
    osh_check('a new worker resumes the bulk task from cursor 4 and completes it', !empty($resume['c']['result']['ok']) && !empty($resume['c']['result']['done']) && (int) OSH_Tasks::get($taskId)->cursor_pos === 8, $resume['c']);
    osh_check('the second chunk creates four more jobs with no duplicate per product', $publishJobsFor($bulkEight) === 8, $publishJobsFor($bulkEight));
    $secondJobs = [];
    foreach (array_slice($bulkEight, 4) as $pid) {
        $job = $publishJobFor($pid);
        if ($job) {
            $secondJobs[] = $job;
        }
    }
    $httpBefore = $httpCount();
    $secondSpecs = [];
    foreach ($secondJobs as $index => $job) {
        $secondSpecs['k' . $index] = ['OSH_PW_MODE' => 'job', 'OSH_PW_JOB_ID' => (string) $job->id];
    }
    $secondRace = $runWorkers($secondSpecs);
    osh_check('the second four parallel workers complete without duplicates', count(array_filter($secondRace, static fn ($w) => ($w['result']['job']['status'] ?? '') === 'done')) === 4 && $httpCount() - $httpBefore === 4, [$secondRace, $httpCount() - $httpBefore]);
    $publishedTotal = 0;
    $remoteIds = [];
    foreach ($bulkEight as $pid) {
        $state = OSH_Channel_State::get($pid, 0, 'telegram');
        if ($state && $state->state === 'published' && $state->remote_id !== '') {
            $publishedTotal++;
            $remoteIds[] = (string) $state->remote_id;
        }
    }
    osh_check('all 8 bulk products are published exactly once with distinct remote ids', $publishedTotal === 8 && count(array_unique($remoteIds)) === 8, [$publishedTotal, $remoteIds]);

    // 2. Worker pauses itself mid-task (pause preserved), then resume finishes the rest.
    $pauseProducts = array_slice($productIds, 8, 2);
    $pauseTask = OSH_Tasks::enqueue('bulk_publish', $taskPayload($pauseProducts), 0);
    $taskIds[] = $pauseTask;
    $pauseRun = $runWorkers([
        'p' => ['OSH_PW_MODE' => 'bulk_task_pause', 'OSH_PW_TASK_ID' => $pauseTask, 'OSH_PW_LIMIT' => '1'],
    ]);
    $pausedRow = OSH_Tasks::get($pauseTask);
    osh_check('a worker pause requested during a chunk is preserved', $pausedRow && $pausedRow->status === 'paused' && (int) $pausedRow->cursor_pos === 1, [$pauseRun, $pausedRow]);
    osh_check('paused task creates only the first item job', $publishJobsFor($pauseProducts) === 1, $publishJobsFor($pauseProducts));
    $blockedPause = $runWorkers([
        'q' => ['OSH_PW_MODE' => 'bulk_task', 'OSH_PW_TASK_ID' => $pauseTask, 'OSH_PW_LIMIT' => '1'],
    ]);
    osh_check('a paused task is not processed by another worker', empty($blockedPause['q']['result']['ok']) && (int) OSH_Tasks::get($pauseTask)->cursor_pos === 1 && $publishJobsFor($pauseProducts) === 1, $blockedPause);
    osh_check('resuming a paused task succeeds', OSH_Tasks::resume($pauseTask)['ok'] === true);
    $resumePause = $runWorkers([
        'r' => ['OSH_PW_MODE' => 'bulk_task', 'OSH_PW_TASK_ID' => $pauseTask, 'OSH_PW_LIMIT' => '1'],
    ]);
    osh_check('resumed task processes the remaining item once', !empty($resumePause['r']['result']['done']) && $publishJobsFor($pauseProducts) === 2, [$resumePause, $publishJobsFor($pauseProducts)]);
    $pauseJobs = array_values(array_filter(array_map(static fn ($pid) => $publishJobFor($pid), $pauseProducts)));
    $httpBefore = $httpCount();
    $pauseJobSpecs = [];
    foreach ($pauseJobs as $index => $job) {
        $pauseJobSpecs['p' . $index] = ['OSH_PW_MODE' => 'job', 'OSH_PW_JOB_ID' => (string) $job->id];
    }
    $runWorkers($pauseJobSpecs);
    osh_check('pause/resume jobs publish both products exactly once', $httpCount() - $httpBefore === 2 && OSH_Channel_State::get($pauseProducts[0], 0, 'telegram')->state === 'published' && OSH_Channel_State::get($pauseProducts[1], 0, 'telegram')->state === 'published', $httpCount() - $httpBefore);

    // 3. Stale task lease is recovered by a real worker and resumes from the persisted cursor.
    $leaseProducts = array_slice($productIds, 10, 2);
    $leaseTask = OSH_Tasks::enqueue('bulk_publish', $taskPayload($leaseProducts), 0);
    $taskIds[] = $leaseTask;
    $firstChunk = OSH_Tasks::process($leaseTask, 1);
    osh_check('task processes one item before simulated worker crash', !empty($firstChunk['ok']) && (int) OSH_Tasks::get($leaseTask)->cursor_pos === 1, $firstChunk);
    $wpdb->update($T, ['status' => 'running', 'updated_at' => '2020-01-01 00:00:00'], ['id' => $leaseTask], ['%s', '%s'], ['%s']);
    $recoverRun = $runWorkers([
        'x' => ['OSH_PW_MODE' => 'recover_tasks'],
    ]);
    osh_check('a real worker recovers the stale task lease to pending', !empty($recoverRun['x']['result']['recovered']) && in_array($leaseTask, (array) $recoverRun['x']['result']['recovered'], true) && OSH_Tasks::get($leaseTask)->status === 'pending' && (int) OSH_Tasks::get($leaseTask)->cursor_pos === 1, $recoverRun);
    $leaseResume = $runWorkers([
        'y' => ['OSH_PW_MODE' => 'bulk_task', 'OSH_PW_TASK_ID' => $leaseTask, 'OSH_PW_LIMIT' => '5'],
    ]);
    osh_check('the recovered task resumes from cursor 1 without replaying the first item', !empty($leaseResume['y']['result']['done']) && (int) OSH_Tasks::get($leaseTask)->cursor_pos === 2 && $publishJobsFor($leaseProducts) === 2, [$leaseResume, $publishJobsFor($leaseProducts)]);
    $leaseJobs = array_values(array_filter(array_map(static fn ($pid) => $publishJobFor($pid), $leaseProducts)));
    $httpBefore = $httpCount();
    $leaseSpecs = [];
    foreach ($leaseJobs as $index => $job) {
        $leaseSpecs['l' . $index] = ['OSH_PW_MODE' => 'job', 'OSH_PW_JOB_ID' => (string) $job->id];
    }
    $runWorkers($leaseSpecs);
    osh_check('recovered task jobs publish both products once', $httpCount() - $httpBefore === 2 && OSH_Channel_State::get($leaseProducts[0], 0, 'telegram')->state === 'published' && OSH_Channel_State::get($leaseProducts[1], 0, 'telegram')->state === 'published', $httpCount() - $httpBefore);

    // 4. Stale running job lease -> unknown (never false success, never auto-resend),
    //    then explicit reconcile/retry publishes once.
    $unknownProduct = $productIds[12];
    $unknownJobId = (int) OSH_Queue::enqueue('telegram', 'publish_product', ['product_id' => $unknownProduct], 'publish:telegram:' . $unknownProduct);
    $wpdb->update($J, ['status' => 'running', 'attempts' => 1, 'updated_at' => '2020-01-01 00:00:00'], ['id' => $unknownJobId], ['%s', '%d', '%s'], ['%d']);
    $httpBefore = $httpCount();
    $recoverJobsRun = $runWorkers([
        'r' => ['OSH_PW_MODE' => 'recover_jobs'],
    ]);
    $unknownRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $unknownJobId));
    $unknownState = OSH_Channel_State::get($unknownProduct, 0, 'telegram');
    osh_check('stale running job is recovered as unknown without false success', ($recoverJobsRun['r']['result']['recovered'] ?? 0) >= 1 && $unknownRow && $unknownRow->status === 'unknown' && $unknownRow->active_dedupe_key === 'publish:telegram:' . $unknownProduct && $unknownState && $unknownState->state === 'unknown', [$recoverJobsRun, $unknownRow, $unknownState]);
    $retryWhileUnknown = $runWorkers([
        'u' => ['OSH_PW_MODE' => 'job', 'OSH_PW_JOB_ID' => (string) $unknownJobId],
    ]);
    $unknownRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $unknownJobId));
    osh_check('an unknown job is not re-sent or marked done by a worker', $unknownRow->status === 'unknown' && (int) $unknownRow->attempts === 1 && $httpCount() === $httpBefore, [$retryWhileUnknown, $unknownRow]);
    $duplicateEnqueue = (int) OSH_Queue::enqueue('telegram', 'publish_product', ['product_id' => $unknownProduct], 'publish:telegram:' . $unknownProduct);
    osh_check('duplicate enqueue while unknown returns the same unresolved job', $duplicateEnqueue === $unknownJobId, [$duplicateEnqueue, $unknownJobId]);
    $reconciled = OSH_Queue::reconcileJob($unknownJobId, 'not_sent', '', 'checked in channel');
    $retried = OSH_Queue::retryJob($unknownJobId);
    osh_check('manual reconcile + retry reopens the unknown job after operator check', !empty($reconciled['ok']) && !empty($retried['ok']) && $wpdb->get_var($wpdb->prepare("SELECT status FROM {$J} WHERE id = %d", $unknownJobId)) === 'pending', [$reconciled, $retried]);
    $httpBefore = $httpCount();
    $runWorkers([
        'v' => ['OSH_PW_MODE' => 'job', 'OSH_PW_JOB_ID' => (string) $unknownJobId],
    ]);
    $unknownRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $unknownJobId));
    osh_check('the reconciled job publishes once and stores state', $unknownRow->status === 'done' && $httpCount() - $httpBefore === 1 && OSH_Channel_State::get($unknownProduct, 0, 'telegram')->state === 'published', [$unknownRow, $httpCount() - $httpBefore]);

    // 5. Two workers race for the exact same pending job: one send only.
    $sameProduct = $productIds[13];
    $sameJobId = (int) OSH_Queue::enqueue('telegram', 'publish_product', ['product_id' => $sameProduct], 'publish:telegram:' . $sameProduct);
    $httpBefore = $httpCount();
    $sameRace = $runWorkers([
        's1' => ['OSH_PW_MODE' => 'job', 'OSH_PW_JOB_ID' => (string) $sameJobId],
        's2' => ['OSH_PW_MODE' => 'job', 'OSH_PW_JOB_ID' => (string) $sameJobId],
    ]);
    $sameRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $sameJobId));
    osh_check('two workers racing for the same job produce exactly one mock HTTP send', $httpCount() - $httpBefore === 1, [$sameRace, $httpCount() - $httpBefore]);
    osh_check('the raced job is done once with attempts=1 and published state', $sameRow->status === 'done' && (int) $sameRow->attempts === 1 && OSH_Channel_State::get($sameProduct, 0, 'telegram')->state === 'published', $sameRow);
    foreach ($productIds as $pid) {
        $state = OSH_Channel_State::get($pid, 0, 'telegram');
        if ($state && $state->state === 'published' && $state->remote_id !== '') {
            $finalPublished++;
        }
    }
    $finalHttp = $httpCount();
    osh_check('all 14 test products end published with no lost operation', $finalPublished === 14, $finalPublished);
} finally {
    OSH_Plugin::updateChannel('telegram', $oldSettings, (string) $oldStatus);
    if ($oldVerification === '__missing__') {
        delete_option('osh_telegram_verification');
    } else {
        update_option('osh_telegram_verification', $oldVerification, false);
    }
    foreach (['osh_allow_private_links' => $oldAllowPrivate, 'osh_auto_publish_new_telegram' => $oldAutoTelegram] as $opt => $old) {
        if ($old === '__missing__') {
            delete_option($opt);
        } else {
            update_option($opt, $old, false);
        }
    }
    foreach ((array) ($taskIds ?? []) as $tid) {
        if ($tid === '') {
            continue;
        }
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_task', [$tid], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_task', [$tid]);
        $wpdb->delete($T, ['id' => $tid]);
    }
    $newJobRows = $wpdb->get_results($wpdb->prepare("SELECT id FROM {$J} WHERE id > %d", $baseMaxJob)) ?: [];
    foreach ($newJobRows as $jr) {
        $jid = (int) $jr->id;
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_job', [$jid], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_job', [$jid]);
        $wpdb->delete($J, ['id' => $jid]);
    }
    if ($productIds) {
        $ph = implode(',', array_fill(0, count($productIds), '%d'));
        $wpdb->query($wpdb->prepare("DELETE FROM {$CS} WHERE product_id IN ({$ph})", ...$productIds));
        $wpdb->query($wpdb->prepare("DELETE FROM {$CP} WHERE product_id IN ({$ph})", ...$productIds));
        foreach ($productIds as $pid) {
            $product = wc_get_product($pid);
            if ($product) {
                $product->delete(true);
            }
        }
    }
    $wpdb->query($wpdb->prepare("DELETE FROM {$A} WHERE id > %d", $baseMaxAudit));
    @unlink($httpLog);
}

echo "\nworkers: 2 bulk-task racers, 4 parallel job workers per chunk, 1 pause/resume worker, 1 lease-recovery worker, 2 same-job racers\n";
echo "operations: 14 products exercised across bulk publish/pause/lease/unknown/race workers; final published: {$finalPublished}; mock HTTP requests: {$finalHttp}\n";
osh_summary();
