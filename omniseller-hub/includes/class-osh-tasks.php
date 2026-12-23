<?php
/**
 * Durable, resumable background tasks for bounded chunk processing.
 *
 * A task persists its cursor before every chunk, so an interrupted request can
 * be resumed by Action Scheduler or the next admin/cron visit without replaying
 * already processed records.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Tasks
{
    public const ACTIVE = ['pending', 'running'];
    private const STALE_SECONDS = 900;
    private const MAX_ATTEMPTS = 5;
    private const BACKOFF = [30, 120, 300, 900, 1800];

    /** Creates a task and schedules its first chunk. Returns '' on failure. */
    public static function enqueue(string $type, array $payload = [], int $cursor = 0): string
    {
        global $wpdb;
        $type = sanitize_key($type);
        if ($type === '') {
            return '';
        }
        $id = 'tk_' . gmdate('YmdHis') . '_' . wp_generate_password(5, false);
        $now = current_time('mysql');
        $inserted = $wpdb->insert(OSH_Plugin::table('tasks'), [
            'id' => $id,
            'type' => $type,
            'status' => 'pending',
            'cursor_pos' => max(0, $cursor),
            'payload' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE),
            'total' => 0,
            'processed' => 0,
            'success' => 0,
            'failed' => 0,
            'attempts' => 0,
            'next_attempt_at' => null,
            'error' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%s', '%s', '%s', '%d', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s']);
        if (!$inserted) {
            return '';
        }
        self::schedule($id);
        return $id;
    }

    /** Queues exactly one follow-up chunk; duplicate actions are suppressed. */
    public static function schedule(string $id, int $delay = 1): void
    {
        $args = [$id];
        $when = time() + max(1, $delay);
        if (function_exists('as_schedule_single_action')) {
            if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action('osh_process_task', $args, 'omniseller-hub')) {
                as_schedule_single_action($when, 'osh_process_task', $args, 'omniseller-hub');
            }
            return;
        }
        if (!wp_next_scheduled('osh_process_task', $args)) {
            wp_schedule_single_event($when, 'osh_process_task', $args);
        }
    }

    private static function unschedule(string $id): void
    {
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_task', [$id], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_task', [$id]);
    }

    public static function get(string $id): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('tasks') . ' WHERE id = %s', $id)) ?: null;
    }

    /** Finds an active task of a type whose payload contains the given marker. */
    public static function findActive(string $type, string $needle): ?string
    {
        global $wpdb;
        $id = $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM ' . OSH_Plugin::table('tasks') . " WHERE type = %s AND status IN ('pending','running') AND payload LIKE %s ORDER BY created_at ASC LIMIT 1",
            sanitize_key($type),
            '%' . $wpdb->esc_like($needle) . '%'
        ));
        return $id ? (string) $id : null;
    }

    /** Atomically claims a pending task or a stale running lease. */
    private static function claim(string $id): bool
    {
        global $wpdb;
        $table = OSH_Plugin::table('tasks');
        $now = current_time('mysql');
        $stale = wp_date('Y-m-d H:i:s', time() - self::STALE_SECONDS);
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = 'running', updated_at = %s WHERE id = %s AND ((status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= %s)) OR (status = 'running' AND updated_at < %s))",
            $now,
            $id,
            $now,
            $stale
        ));
        return $updated === 1;
    }

    /**
     * Processes exactly one bounded chunk and persists the new cursor before
     * scheduling the next chunk. Safe to call after a crash.
     */
    public static function process(string $id, int $limit = 100): array
    {
        global $wpdb;
        $taskLock = OSH_DB::acquireLock('task_' . $id, 0);
        if ($taskLock === '') {
            $existing = self::get($id);
            if ($existing && (string) $existing->status === 'pending') {
                self::schedule($id, 5);
            }
            return ['ok' => false, 'reason' => __('این کار در حال اجراست یا تمام شده است', 'omniseller-hub')];
        }
        try {
            return self::processLocked($id, $limit);
        } finally {
            OSH_DB::releaseLock($taskLock);
        }
    }

    private static function processLocked(string $id, int $limit): array
    {
        global $wpdb;
        if (!self::claim($id)) {
            return ['ok' => false, 'reason' => __('این کار در حال اجراست یا تمام شده است', 'omniseller-hub')];
        }
        $task = self::get($id);
        if (!$task) {
            return ['ok' => false, 'reason' => __('کار پیدا نشد', 'omniseller-hub')];
        }
        $payload = json_decode((string) $task->payload, true) ?: [];
        $limit = max(1, min(500, $limit));
        try {
            $result = OSH_Plugin::runTask((string) $task->type, $payload, (int) $task->cursor_pos, $limit);
        } catch (Throwable $error) {
            $result = ['done' => false, 'retry' => true, 'error' => mb_substr(sanitize_text_field($error->getMessage()), 0, 200)];
        }
        do_action('osh_task_chunk_completed', $id, $result, $task);
        $table = OSH_Plugin::table('tasks');
        $state = is_array($result['state'] ?? null) ? $result['state'] : [];
        if ($state) {
            $payload = array_replace($payload, $state);
        }
        $cursor = array_key_exists('cursor', $result) ? max(0, (int) $result['cursor']) : (int) $task->cursor_pos;
        $processed = max(0, (int) ($result['processed'] ?? 0));
        $success = max(0, (int) ($result['success'] ?? 0));
        $failed = max(0, (int) ($result['failed'] ?? 0));
        $error = (string) ($result['error'] ?? '');
        $done = !empty($result['done']);
        $retry = !empty($result['retry']);
        $attempts = (int) $task->attempts;
        if ($retry) {
            $attempts++;
        }
        $status = $done ? 'done' : 'pending';
        if ($retry && $attempts >= max(1, (int) apply_filters('osh_task_max_attempts', self::MAX_ATTEMPTS))) {
            $status = 'failed';
            $done = true;
        }
        $backoff = array_values((array) apply_filters('osh_task_backoff', self::BACKOFF));
        $delay = $retry ? max(1, (int) ($result['delay'] ?? ($backoff[min(max(0, $attempts - 1), count($backoff) - 1)] ?? 60))) : 1;
        // Persist cursor/counters first, without touching status, so a control
        // operation (pause/cancel) can never be overwritten by this chunk.
        $update = [
            'cursor_pos' => $cursor,
            'payload' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE),
            'processed' => (int) $task->processed + $processed,
            'success' => (int) $task->success + $success,
            'failed' => (int) $task->failed + $failed,
            'attempts' => $attempts,
            'error' => $error !== '' ? mb_substr($error, 0, 300) : null,
            'updated_at' => current_time('mysql'),
        ];
        $formats = ['%d', '%s', '%d', '%d', '%d', '%d', '%s', '%s'];
        if (isset($result['total'])) {
            $update['total'] = max((int) $task->total, (int) $result['total']);
            $formats[] = '%d';
        }
        $wpdb->update($table, $update, ['id' => $id], $formats, ['%s']);
        // A pause while this was not the final chunk is preserved; a pause racing
        // with the final chunk cannot leave a completed task stuck paused, and a
        // cancel always wins. The condition is evaluated atomically by MySQL.
        $nextAttempt = $retry && $status === 'pending' ? wp_date('Y-m-d H:i:s', time() + $delay) : null;
        $statusCondition = $done ? "status <> 'cancelled'" : "status NOT IN ('paused','cancelled')";
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = %s, next_attempt_at = %s WHERE id = %s AND {$statusCondition}",
            $status,
            $nextAttempt,
            $id
        ));
        $final = self::get($id);
        $finalStatus = $final ? (string) $final->status : $status;
        if ($finalStatus === 'pending') {
            self::schedule($id, $delay);
        } elseif (!in_array($finalStatus, ['paused', 'cancelled'], true)) {
            self::unschedule($id);
        }
        return [
            'ok' => true,
            'task' => $id,
            'type' => (string) $task->type,
            'status' => $finalStatus,
            'cursor' => $cursor,
            'processed' => $processed,
            'success' => $success,
            'failed' => $failed,
            'done' => $done || $finalStatus === 'cancelled',
            'retry' => $retry,
            'error' => $error,
            'state' => $payload,
            'delta' => is_array($result['delta'] ?? null) ? $result['delta'] : [],
        ];
    }

    /**
     * Processes chunks inline until completion or the safety step cap. Each
     * step is already persisted, so hitting the cap leaves a resumable task.
     */
    public static function drain(string $id, int $maxSteps = 1000, int $limit = 100, int $maxSeconds = 20): array
    {
        $aggregate = [];
        $steps = 0;
        $last = [];
        $budget = max(1, (int) apply_filters('osh_task_request_budget', $maxSeconds));
        $startedAt = microtime(true);
        while ($steps < max(1, $maxSteps)) {
            if ($steps > 0 && (microtime(true) - $startedAt) >= $budget) {
                break;
            }
            $steps++;
            $last = self::process($id, $limit);
            if (empty($last['ok'])) {
                break;
            }
            foreach ((array) ($last['delta'] ?? []) as $key => $value) {
                if (is_numeric($value)) {
                    $aggregate[$key] = ($aggregate[$key] ?? 0) + (int) $value;
                } elseif (is_array($value) && $key === 'details') {
                    $aggregate[$key] = array_merge($aggregate[$key] ?? [], $value);
                } else {
                    $aggregate[$key] = $value;
                }
            }
            if (!empty($last['done']) || !empty($last['retry'])) {
                break;
            }
            $row = self::get($id);
            if (!$row || $row->status !== 'pending') {
                break;
            }
        }
        return ['ok' => !empty($last['ok']), 'task' => $id, 'steps' => $steps, 'last' => $last, 'delta' => $aggregate, 'row' => self::get($id)];
    }

    /** Requeues crashed workers and tasks whose scheduled action disappeared. */
    public static function recover(): array
    {
        global $wpdb;
        $table = OSH_Plugin::table('tasks');
        $stale = wp_date('Y-m-d H:i:s', time() - self::STALE_SECONDS);
        $recovered = [];
        foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE status = 'running' AND updated_at < %s", $stale)) as $id) {
            $changed = $wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'pending', updated_at = %s WHERE id = %s AND status = 'running' AND updated_at < %s", current_time('mysql'), $id, $stale));
            if ($changed === 1) {
                self::schedule((string) $id);
                $recovered[] = (string) $id;
            }
        }
        $rescheduled = [];
        foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE status = 'pending' AND updated_at < %s LIMIT 20", wp_date('Y-m-d H:i:s', time() - 300))) as $id) {
            self::schedule((string) $id);
            $rescheduled[] = (string) $id;
        }
        return ['recovered' => $recovered, 'rescheduled' => $rescheduled];
    }

    /** Pauses a pending task so its cursor is kept for a later resume. */
    public static function pause(string $id): array
    {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE " . OSH_Plugin::table('tasks') . " SET status = 'paused', updated_at = %s WHERE id = %s AND status IN ('pending','running')",
            current_time('mysql'),
            $id
        ));
        if ($changed === 1) {
            self::unschedule($id);
            return ['ok' => true, 'status' => 'paused'];
        }
        return ['ok' => false, 'error' => __('فقط کار در انتظار یا در حال اجرا قابل توقف است.', 'omniseller-hub')];
    }

    /** Resumes a paused task from its persisted cursor. */
    public static function resume(string $id): array
    {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE " . OSH_Plugin::table('tasks') . " SET status = 'pending', next_attempt_at = NULL, updated_at = %s WHERE id = %s AND status = 'paused'",
            current_time('mysql'),
            $id
        ));
        if ($changed === 1) {
            self::schedule($id);
            return ['ok' => true, 'status' => 'pending'];
        }
        return ['ok' => false, 'error' => __('فقط کار متوقف‌شده قابل ادامه است.', 'omniseller-hub')];
    }

    public static function cancel(string $id): void
    {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare("UPDATE " . OSH_Plugin::table('tasks') . " SET status = 'cancelled', updated_at = %s WHERE id = %s AND status IN ('pending','running','paused')", current_time('mysql'), $id));
        if ($changed) {
            self::unschedule($id);
        }
    }
}
