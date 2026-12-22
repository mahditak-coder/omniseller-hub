<?php
/**
 * Phase 3 P0-2: queue dedupe uniqueness, worker lock and parallel-worker race tests.
 */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$J = OSH_Plugin::table('jobs');
$A = OSH_Plugin::table('audit');
$CS = OSH_Plugin::table('channel_product_state');
$suffix = wp_generate_password(6, false);
$maxAuditId = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$A}");
$jobIds = [];
$barrierDir = '';
$reconcileRaceBarrier = '';
$reconcileRaceProc = null;
$reconcileRaceProductId = 0;
$telegram = OSH_Plugin::channel('telegram');
$oldSettings = $telegram ? (json_decode((string) $telegram->settings, true) ?: []) : [];
$oldStatus = $telegram->status ?? 'inactive';
$oldVerification = get_option('osh_telegram_verification', null);
$wpBin = (string) (getenv('OSH_TEST_WP_BIN') ?: trim((string) shell_exec('command -v wp')));
$wpPath = (string) (getenv('OSH_TEST_WP_PATH') ?: rtrim(ABSPATH, '/\\'));
$worker = __DIR__ . '/queue-worker.php';

$cleanupBarrier = static function (string $dir): void {
    if ($dir === '' || !is_dir($dir)) {
        return;
    }
    foreach ((array) scandir($dir) as $file) {
        if ($file === '.' || $file === '..') {
            continue;
        }
        $path = $dir . '/' . $file;
        if (is_dir($path)) {
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
};

$runWorkers = static function (array $specs, string $barrier) use ($wpBin, $wpPath, $worker): array {
    $baseEnv = getenv();
    if (!is_array($baseEnv)) {
        $baseEnv = [];
    }
    $procs = [];
    foreach ($specs as $slot => $spec) {
        $env = array_merge($baseEnv, [
            'OSH_TEST_ALLOW_WRITE' => '1',
            'OSH_QW_BARRIER' => $barrier,
            'OSH_QW_SLOT' => (string) $slot,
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
    $deadline = microtime(true) + 20;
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
        $results[$slot] = [
            'exit' => $exit,
            'result' => trim((string) @file_get_contents($barrier . '/result-' . $slot)),
            'err' => trim((string) @file_get_contents($barrier . '/err-' . $slot)),
        ];
    }
    return $results;
};

$startWorker = static function (array $spec, string $barrier) use ($wpBin, $wpPath, $worker) {
    $baseEnv = getenv();
    if (!is_array($baseEnv)) {
        $baseEnv = [];
    }
    $env = array_merge($baseEnv, [
        'OSH_TEST_ALLOW_WRITE' => '1',
        'OSH_QW_BARRIER' => $barrier,
        'OSH_QW_SLOT' => 'race',
    ], $spec);
    $cmd = [PHP_BINARY, '-d', 'memory_limit=512M', $wpBin, 'eval-file', $worker, '--path=' . $wpPath, '--allow-root'];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $barrier . '/out-race', 'w'],
        2 => ['file', $barrier . '/err-race', 'w'],
    ];
    $pipes = [];
    $proc = proc_open($cmd, $descriptors, $pipes, null, $env);
    if (!is_resource($proc)) {
        return false;
    }
    fclose($pipes[0]);
    $deadline = microtime(true) + 20;
    while (!file_exists($barrier . '/ready-race') && microtime(true) < $deadline) {
        clearstatcache(true, $barrier . '/ready-race');
        usleep(5000);
    }
    file_put_contents($barrier . '/go', '1');
    return $proc;
};

try {
    // 0. Schema has a real unique active-key constraint.
    $indexes = $wpdb->get_results("SHOW INDEX FROM {$J}");
    $activeUnique = null;
    foreach ($indexes as $index) {
        if ($index->Key_name === 'active_dedupe') {
            $activeUnique = $index;
        }
    }
    osh_check('jobs table has unique active-dedupe index', $activeUnique && (int) $activeUnique->Non_unique === 0 && $activeUnique->Column_name === 'active_dedupe_key', $activeUnique);

    // 1. Sequential dedupe returns the same active job, releases it on cancel, then allows a new one.
    $seqKey = 'phase3:seq:' . $suffix;
    $seq1 = OSH_Plugin::enqueue('telegram', 'sync_product', ['product_id' => 1], $seqKey);
    $seq2 = OSH_Plugin::enqueue('telegram', 'sync_product', ['product_id' => 1], $seqKey);
    if ($seq1 > 0) {
        $jobIds[] = $seq1;
    }
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $seq1));
    osh_check('sequential enqueue returns the same job and stores active key', $seq1 > 0 && $seq1 === $seq2 && $row && $row->active_dedupe_key === $seqKey, [$seq1, $seq2, $row]);
    $cancelled = $seq1 > 0 ? OSH_Plugin::cancelJob($seq1) : false;
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $seq1));
    osh_check('cancelling a pending job clears its active key', $cancelled && $row && $row->status === 'cancelled' && $row->active_dedupe_key === null, [$cancelled, $row]);
    $seq3 = OSH_Plugin::enqueue('telegram', 'sync_product', ['product_id' => 1], $seqKey);
    if ($seq3 > 0) {
        $jobIds[] = $seq3;
    }
    osh_check('a new job can be queued after the previous active job leaves the queue', $seq3 > 0 && $seq3 !== $seq1, [$seq1, $seq3]);

    // Direct DB duplicate active key must be rejected by the unique index.
    $uniqueKey = 'phase3:unique:' . $suffix;
    $direct = [
        'created_at' => current_time('mysql'),
        'channel_key' => 'telegram',
        'action' => 'sync_product',
        'payload' => '{}',
        'status' => 'pending',
        'attempts' => 0,
        'updated_at' => current_time('mysql'),
        'correlation_id' => 'op_' . str_replace('-', '', wp_generate_uuid4()),
        'actor_id' => 1,
        'dedupe_key' => $uniqueKey,
        'active_dedupe_key' => $uniqueKey,
    ];
    $suppress = $wpdb->suppress_errors(true);
    $firstInsert = $wpdb->insert($J, $direct);
    $directId = (int) $wpdb->insert_id;
    if ($directId > 0) {
        $jobIds[] = $directId;
    }
    $secondInsert = $wpdb->insert($J, array_merge($direct, ['correlation_id' => 'op_' . str_replace('-', '', wp_generate_uuid4())]));
    $wpdb->suppress_errors($suppress);
    osh_check('database rejects a second active job with the same dedupe key', $firstInsert !== false && $secondInsert === false, [$firstInsert, $secondInsert, $wpdb->last_error]);

    // 2. Parallel enqueue race: many workers hit the same dedupe key together.
    $barrierDir = trailingslashit(WP_CONTENT_DIR) . 'osh-queue-test-' . wp_generate_password(10, false);
    wp_mkdir_p($barrierDir);
    $raceKey = 'phase3:race:' . $suffix;
    $workerCount = 6;
    $specs = [];
    for ($i = 0; $i < $workerCount; $i++) {
        $specs[] = [
            'OSH_QW_MODE' => 'enqueue',
            'OSH_QW_CHANNEL' => 'telegram',
            'OSH_QW_ACTION' => 'sync_product',
            'OSH_QW_PAYLOAD' => wp_json_encode(['product_id' => 123]),
            'OSH_QW_DEDUPE' => $raceKey,
        ];
    }
    $results = $runWorkers($specs, $barrierDir);
    $ids = array_map(static fn ($result) => (int) $result['result'], $results);
    $exits = array_map(static fn ($result) => (int) $result['exit'], $results);
    $uniqueIds = array_values(array_unique(array_filter($ids, static fn ($id) => $id > 0)));
    $raceRows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$J} WHERE dedupe_key = %s", $raceKey));
    foreach ($raceRows as $raceRow) {
        $jobIds[] = (int) $raceRow->id;
    }
    osh_check('parallel enqueue workers succeed and agree on one job id', count($results) === $workerCount && count(array_filter($exits, static fn ($exit) => $exit === 0)) === $workerCount && count($uniqueIds) === 1, [$results, $ids, $exits]);
    osh_check('parallel enqueue produces exactly one active database row', count($raceRows) === 1 && $raceRows[0]->status === 'pending' && $raceRows[0]->active_dedupe_key === $raceKey, $raceRows);

    // 3. Parallel process of one job: two workers race; only one HTTP request and one audit row.
    $settings = $oldSettings;
    $testTelegramToken = '123456:PHASE3TOKEN';
    $settings['token'] = OSH_Plugin::encrypt($testTelegramToken);
    $settings['chat_id'] = '999';
    OSH_Plugin::updateChannel('telegram', $settings, 'active');
    update_option('osh_telegram_verification', [
        'fingerprint' => hash('sha256', 'telegram|' . $testTelegramToken . '|999'),
        'verified_at' => time(),
        'access_verified' => true,
    ], false);
    $procKey = 'phase3:process:' . $suffix;
    $procId = OSH_Plugin::enqueue('telegram', 'unpublish_product', ['remote_id' => '321'], $procKey);
    if ($procId > 0) {
        $jobIds[] = $procId;
    }
    $beforeProc = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $procId));
    osh_check('job is pending with an active key before workers start', $beforeProc && $beforeProc->status === 'pending' && $beforeProc->active_dedupe_key === $procKey, $beforeProc);
    $httpLog = $barrierDir . '/process-http.log';
    @unlink($httpLog);
    @unlink($barrierDir . '/go');
    foreach (glob($barrierDir . '/ready-*') ?: [] as $readyFile) {
        @unlink($readyFile);
    }
    $procSpecs = [
        ['OSH_QW_MODE' => 'process', 'OSH_QW_JOB_ID' => (string) $procId, 'OSH_QW_HTTP_LOG' => $httpLog, 'OSH_QW_HTTP_DELAY_US' => '600000'],
        ['OSH_QW_MODE' => 'process', 'OSH_QW_JOB_ID' => (string) $procId, 'OSH_QW_HTTP_LOG' => $httpLog, 'OSH_QW_HTTP_DELAY_US' => '600000'],
    ];
    $procResults = $runWorkers($procSpecs, $barrierDir);
    $afterProc = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $procId));
    $httpCalls = file_exists($httpLog) ? count(array_filter(explode("\n", (string) file_get_contents($httpLog)))) : 0;
    $auditCalls = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$A} WHERE action = 'job_processed' AND object_type = 'job' AND object_id = %d AND id > %d", $procId, $maxAuditId));
    $procExits = array_map(static fn ($result) => (int) $result['exit'], $procResults);
    osh_check('two parallel workers process one job with one network call and one audit row', count($procResults) === 2 && count(array_filter($procExits, static fn ($exit) => $exit === 0)) === 2 && $afterProc && $afterProc->status === 'done' && (int) $afterProc->attempts === 1 && $afterProc->external_id === '321' && $afterProc->active_dedupe_key === null && $httpCalls === 1 && $auditCalls === 1, [$procResults, $afterProc, $httpCalls, $auditCalls]);

    $lockName = 'osh_l_' . substr(md5((defined('DB_NAME') ? DB_NAME : '') . ':' . $wpdb->prefix . ':job_' . $procId), 0, 40);
    $lockFree = (int) $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $lockName));
    osh_check('per-job advisory lock is released after processing', $lockFree === 1, $lockFree);

    $repeatCalls = 0;
    $repeatFilter = static function () use (&$repeatCalls) {
        $repeatCalls++;
        return [
            'response' => ['code' => 200, 'message' => 'OK'],
            'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 9090]]),
            'headers' => [],
            'cookies' => [],
        ];
    };
    add_filter('pre_http_request', $repeatFilter, 10, 3);
    OSH_Plugin::processJob($procId);
    remove_filter('pre_http_request', $repeatFilter, 10);
    $repeatRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $procId));
    osh_check('re-running a completed job is a no-op without another network call', $repeatRow && $repeatRow->status === 'done' && (int) $repeatRow->attempts === 1 && $repeatCalls === 0, [$repeatRow, $repeatCalls]);

    // 4. Reconciliation cannot race a live worker or let its late result overwrite a newer publish.
    $raceProduct = osh_make_product(['name' => 'OSH Reconcile Race ' . $suffix]);
    $reconcileRaceProductId = $raceProduct->get_id();
    $reconcileRaceKey = 'phase3:reconcile-race:' . $suffix;
    OSH_Channel_State::record($reconcileRaceProductId, 0, 'telegram', 'published', ['remote_id' => '321', 'remote_kind' => 'text']);
    $wpdb->insert($J, [
        'created_at' => current_time('mysql'),
        'channel_key' => 'telegram',
        'action' => 'unpublish_product',
        'payload' => wp_json_encode(['product_id' => $reconcileRaceProductId, 'remote_id' => '321']),
        'status' => 'pending',
        'attempts' => 0,
        'updated_at' => current_time('mysql'),
        'correlation_id' => 'op_' . str_replace('-', '', wp_generate_uuid4()),
        'actor_id' => 1,
        'dedupe_key' => $reconcileRaceKey,
        'active_dedupe_key' => $reconcileRaceKey,
    ]);
    $reconcileRaceJobId = (int) $wpdb->insert_id;
    if ($reconcileRaceJobId > 0) {
        $jobIds[] = $reconcileRaceJobId;
    }
    $reconcileRaceBarrier = trailingslashit(WP_CONTENT_DIR) . 'osh-reconcile-race-' . wp_generate_password(10, false);
    wp_mkdir_p($reconcileRaceBarrier);
    $reconcileRaceLog = $reconcileRaceBarrier . '/http.log';
    $reconcileRaceProc = $startWorker([
        'OSH_QW_MODE' => 'process',
        'OSH_QW_JOB_ID' => (string) $reconcileRaceJobId,
        'OSH_QW_HTTP_LOG' => $reconcileRaceLog,
        'OSH_QW_HTTP_DELAY_US' => '2000000',
        'OSH_QW_RELEASE_JOB_LOCK' => '1',
    ], $reconcileRaceBarrier);
    $requestDeadline = microtime(true) + 10;
    while (!file_exists($reconcileRaceLog) && microtime(true) < $requestDeadline) {
        clearstatcache(true, $reconcileRaceLog);
        usleep(5000);
    }
    $workerInRequest = is_resource($reconcileRaceProc) && file_exists($reconcileRaceLog);
    $markedUnknown = $workerInRequest && $wpdb->update($J, [
        'status' => 'unknown',
        'error' => 'simulated stale worker recovery',
        'updated_at' => current_time('mysql'),
    ], ['id' => $reconcileRaceJobId, 'status' => 'running']) === 1;
    if ($markedUnknown) {
        OSH_Channel_State::record($reconcileRaceProductId, 0, 'telegram', 'unknown', ['error' => 'simulated stale worker recovery']);
    }
    $busyReconcile = $markedUnknown ? OSH_Queue::reconcileJob($reconcileRaceJobId, 'sent', '321', 'worker still in flight') : ['ok' => true];
    $stateAfterBusyReconcile = OSH_Channel_State::get($reconcileRaceProductId, 0, 'telegram');
    osh_check('reconciliation cannot clear message ownership while a worker holds the job lock', $workerInRequest && $markedUnknown && empty($busyReconcile['ok']) && $stateAfterBusyReconcile && $stateAfterBusyReconcile->state === 'unknown' && $stateAfterBusyReconcile->remote_id === '321', [$workerInRequest, $markedUnknown, $busyReconcile, $stateAfterBusyReconcile]);

    if ($reconcileRaceBarrier !== '') {
        file_put_contents($reconcileRaceBarrier . '/release-job-lock', '1');
    }
    $raceLockName = 'osh_l_' . substr(md5((defined('DB_NAME') ? DB_NAME : '') . ':' . $wpdb->prefix . ':job_' . $reconcileRaceJobId), 0, 40);
    $releaseDeadline = microtime(true) + 5;
    while ((int) $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $raceLockName)) !== 1 && microtime(true) < $releaseDeadline) {
        usleep(5000);
    }
    $raceLockFree = (int) $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $raceLockName)) === 1;
    $sentReconcile = $raceLockFree ? OSH_Queue::reconcileJob($reconcileRaceJobId, 'sent', '321', 'worker lock lost during request') : ['ok' => false];
    $reconciledState = OSH_Channel_State::get($reconcileRaceProductId, 0, 'telegram');
    if (!empty($sentReconcile['ok'])) {
        OSH_Channel_State::record($reconcileRaceProductId, 0, 'telegram', 'published', ['remote_id' => '999', 'remote_kind' => 'text']);
    }
    $raceWorkerExit = is_resource($reconcileRaceProc) ? proc_close($reconcileRaceProc) : 1;
    $reconcileRaceProc = null;
    $finalRaceState = OSH_Channel_State::get($reconcileRaceProductId, 0, 'telegram');
    $finalRaceJob = $wpdb->get_row($wpdb->prepare("SELECT status FROM {$J} WHERE id = %d", $reconcileRaceJobId));
    osh_check('late unpublish worker cannot overwrite newer published state after reconciliation', $raceLockFree && !empty($sentReconcile['ok']) && $reconciledState && $reconciledState->state === 'unpublished' && $raceWorkerExit === 0 && $finalRaceJob && $finalRaceJob->status === 'done' && $finalRaceState && $finalRaceState->state === 'published' && $finalRaceState->remote_id === '999', [$raceLockFree, $sentReconcile, $reconciledState, $raceWorkerExit, $finalRaceJob, $finalRaceState]);
    $raceRepublishGate = OSH_Admin_Channels::publishGate('telegram', $reconcileRaceProductId);
    $raceHttpCalls = file_exists($reconcileRaceLog) ? count(array_filter(explode("\n", (string) file_get_contents($reconcileRaceLog)))) : 0;
    osh_check('re-publish gate blocks a duplicate after the late-worker race (one stubbed HTTP call)', ($raceRepublishGate['code'] ?? '') === 'already_published' && $raceHttpCalls === 1, [$raceRepublishGate, $raceHttpCalls]);

    // 5. Retrying a failed row cannot create a second active job for the same dedupe key.
    $retryKey = 'phase3:retry:' . $suffix;
    $failedId = OSH_Plugin::enqueue('telegram', 'unknown_action', [], $retryKey);
    if ($failedId > 0) {
        $jobIds[] = $failedId;
        OSH_Plugin::processJob($failedId);
    }
    $failedRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $failedId));
    $freshId = OSH_Plugin::enqueue('telegram', 'sync_product', ['product_id' => 5], $retryKey);
    if ($freshId > 0) {
        $jobIds[] = $freshId;
    }
    $retryResult = $failedId > 0 ? OSH_Plugin::retryJob($failedId) : ['ok' => true];
    $failedAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $failedId));
    osh_check('failed job clears active key and blocks retry while another active job has the same key', $failedRow && $failedRow->status === 'failed' && $failedRow->active_dedupe_key === null && $freshId > 0 && empty($retryResult['ok']) && $failedAfter && $failedAfter->status === 'failed', [$failedRow, $freshId, $retryResult, $failedAfter]);

    // 6. Stale running job lease expires to unknown; its active dedupe key is preserved.
    $leaseKey = 'phase3:lease:' . $suffix;
    $leaseBase = [
        'created_at' => current_time('mysql'),
        'channel_key' => 'telegram',
        'action' => 'sync_product',
        'payload' => '{}',
        'status' => 'running',
        'attempts' => 1,
        'updated_at' => wp_date('Y-m-d H:i:s', time() - 1200),
        'correlation_id' => 'op_' . str_replace('-', '', wp_generate_uuid4()),
        'actor_id' => 1,
        'dedupe_key' => $leaseKey,
        'active_dedupe_key' => $leaseKey,
    ];
    $wpdb->insert($J, $leaseBase);
    $leaseId = (int) $wpdb->insert_id;
    if ($leaseId > 0) {
        $jobIds[] = $leaseId;
    }
    delete_transient('osh_job_recover');
    $recovered = OSH_Plugin::recoverJobs();
    $leaseRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $leaseId));
    $leaseEnqueue = OSH_Plugin::enqueue('telegram', 'sync_product', ['product_id' => 7], $leaseKey);
    if ($leaseEnqueue > 0 && $leaseEnqueue !== $leaseId) {
        $jobIds[] = $leaseEnqueue;
    }
    osh_check('stale running lease becomes unknown and still blocks duplicate enqueue', $recovered >= 1 && $leaseRow && $leaseRow->status === 'unknown' && $leaseRow->active_dedupe_key === $leaseKey && $leaseEnqueue === $leaseId, [$recovered, $leaseRow, $leaseEnqueue]);

    // 7. Migration from a real 1.10.0 schema cleans legacy duplicate active rows safely.
    $legacyKey = 'phase3:legacy:' . $suffix;
    $legacyBase = [
        'created_at' => current_time('mysql'),
        'channel_key' => 'telegram',
        'action' => 'sync_product',
        'payload' => '{}',
        'status' => 'pending',
        'attempts' => 0,
        'updated_at' => current_time('mysql'),
        'correlation_id' => 'op_' . str_replace('-', '', wp_generate_uuid4()),
        'actor_id' => 1,
        'dedupe_key' => $legacyKey,
    ];
    $legacyIndex = $wpdb->get_results("SHOW INDEX FROM {$J} WHERE Key_name = 'active_dedupe'");
    $legacyColumn = $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$J} LIKE %s", 'active_dedupe_key'));
    osh_check('phase 3 schema has active key column before legacy simulation', $legacyIndex && $legacyColumn);
    if ($legacyIndex) {
        $wpdb->query("ALTER TABLE {$J} DROP INDEX active_dedupe");
    }
    if ($legacyColumn) {
        $wpdb->query("ALTER TABLE {$J} DROP COLUMN active_dedupe_key");
    }
    $wpdb->insert($J, $legacyBase);
    $legacyKeep = (int) $wpdb->insert_id;
    $legacyBase['correlation_id'] = 'op_' . str_replace('-', '', wp_generate_uuid4());
    $wpdb->insert($J, $legacyBase);
    $legacyDup = (int) $wpdb->insert_id;
    if ($legacyKeep > 0) {
        $jobIds[] = $legacyKeep;
    }
    if ($legacyDup > 0) {
        $jobIds[] = $legacyDup;
    }
    update_option('osh_db_version', '1.10.0', false);
    $migrated = OSH_Upgrades::ensure();
    $legacyKeepRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $legacyKeep));
    $legacyDupRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $legacyDup));
    $restoredIndex = $wpdb->get_results("SHOW INDEX FROM {$J} WHERE Key_name = 'active_dedupe'");
    osh_check('migration restores unique active-dedupe index on legacy schema', $migrated === true && count($restoredIndex) === 1 && (int) $restoredIndex[0]->Non_unique === 0 && get_option('osh_db_version') === OSH_Upgrades::VERSION && !get_option('osh_upgrade_failure'), [$migrated, $restoredIndex, get_option('osh_upgrade_failure')]);
    osh_check('migration keeps one legacy active row and cancels its duplicate', $legacyKeepRow && $legacyKeepRow->status === 'pending' && $legacyKeepRow->active_dedupe_key === $legacyKey && $legacyDupRow && $legacyDupRow->status === 'cancelled' && $legacyDupRow->active_dedupe_key === null && str_contains((string) $legacyDupRow->error, 'تکراری'), [$legacyKeepRow, $legacyDupRow]);
} finally {
    remove_all_filters('pre_http_request');
    if (is_resource($reconcileRaceProc)) {
        $procStatus = proc_get_status($reconcileRaceProc);
        if (!empty($procStatus['running'])) {
            proc_terminate($reconcileRaceProc);
        }
        proc_close($reconcileRaceProc);
    }
    OSH_Plugin::updateChannel('telegram', $oldSettings, $oldStatus);
    if ($oldVerification === null) {
        delete_option('osh_telegram_verification');
    } else {
        update_option('osh_telegram_verification', $oldVerification, false);
    }
    if ($reconcileRaceProductId > 0) {
        $wpdb->delete($CS, ['product_id' => $reconcileRaceProductId]);
        wp_delete_post($reconcileRaceProductId, true);
    }
    foreach (array_unique(array_filter($jobIds)) as $jobId) {
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_job', [$jobId], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_job', [$jobId]);
        $wpdb->delete($J, ['id' => $jobId]);
    }
    $wpdb->query($wpdb->prepare("DELETE FROM {$A} WHERE id > %d", $maxAuditId));
    $cleanupBarrier($barrierDir);
    $cleanupBarrier($reconcileRaceBarrier);
}
osh_summary();
