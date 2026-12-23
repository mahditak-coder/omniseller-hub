<?php
/**
 * Durable, resumable batch processor: atomic items, bounded retries and recovery.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Batches
{
    public const ACTIVE = ['pending', 'running', 'paused'];
    public const MAX_ATTEMPTS = 3;
    private const BACKOFF = [60, 300, 900];
    private const STALE_SECONDS = 900;

    /** Creates a batch and its items in one transaction. Returns '' on failure. */
    public static function create(string $type, array $rows): string
    {
        global $wpdb;
        $id = 'bt_' . gmdate('YmdHis') . '_' . wp_generate_password(5, false);
        $unique = [];
        foreach ($rows as $row) {
            $key = (int) $row['product_id'] . ':' . (int) ($row['variation_id'] ?? 0);
            if (isset($unique[$key]) || (float) $row['new_price'] <= 0) {
                continue;
            }
            $unique[$key] = $row;
        }
        if (!$unique) {
            return '';
        }
        $result = OSH_DB::transaction(static function () use ($wpdb, $id, $type, $unique) {
            $now = current_time('mysql');
            if ($wpdb->insert(OSH_Plugin::table('batches'), [
                'id' => $id, 'type' => $type, 'status' => 'pending', 'total' => count($unique),
                'success' => 0, 'failed' => 0, 'message' => '', 'created_at' => $now, 'updated_at' => $now,
                'correlation_id' => 'op_' . str_replace('-', '', wp_generate_uuid4()), 'actor_id' => get_current_user_id()
            ], ['%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d']) === false) {
                throw new RuntimeException(esc_html__('ثبت عملیات ناموفق بود.', 'omniseller-hub'));
            }
            foreach ($unique as $row) {
                if ($wpdb->insert(OSH_Plugin::table('batch_items'), [
                    'batch_id' => $id, 'product_id' => (int) $row['product_id'],
                    'variation_id' => (int) ($row['variation_id'] ?? 0), 'new_price' => (float) $row['new_price'],
                    'status' => 'pending', 'attempts' => 0, 'updated_at' => $now
                ], ['%s', '%d', '%d', '%f', '%s', '%d', '%s']) === false) {
                    throw new RuntimeException(esc_html__('ثبت ردیف عملیات ناموفق بود.', 'omniseller-hub'));
                }
            }
            return ['id' => $id];
        });
        if (!$result['ok']) {
            return '';
        }
        self::schedule($id);
        return $id;
    }

    /**
     * Starts a streaming batch whose items are appended page by page. This
     * keeps memory bounded by one catalog chunk instead of the whole catalog.
     */
    public static function begin(string $type): string
    {
        global $wpdb;
        $id = 'bt_' . gmdate('YmdHis') . '_' . wp_generate_password(5, false);
        $now = current_time('mysql');
        $inserted = $wpdb->insert(OSH_Plugin::table('batches'), [
            'id' => $id, 'type' => $type, 'status' => 'building', 'total' => 0,
            'success' => 0, 'failed' => 0, 'message' => '', 'created_at' => $now, 'updated_at' => $now,
            'correlation_id' => 'op_' . str_replace('-', '', wp_generate_uuid4()), 'actor_id' => get_current_user_id()
        ], ['%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d']);
        return $inserted ? $id : '';
    }

    /** Appends one bounded page of items. Duplicate tuples are ignored. */
    public static function append(string $id, array $rows): int
    {
        global $wpdb;
        if ($id === '') {
            return 0;
        }
        $now = current_time('mysql');
        $added = 0;
        $seen = [];
        foreach ($rows as $row) {
            $key = (int) $row['product_id'] . ':' . (int) ($row['variation_id'] ?? 0);
            if (isset($seen[$key]) || (float) $row['new_price'] <= 0) {
                continue;
            }
            $seen[$key] = true;
            $suppress = $wpdb->suppress_errors(true);
            $inserted = $wpdb->insert(OSH_Plugin::table('batch_items'), [
                'batch_id' => $id, 'product_id' => (int) $row['product_id'],
                'variation_id' => (int) ($row['variation_id'] ?? 0), 'new_price' => (float) $row['new_price'],
                'status' => 'pending', 'attempts' => 0, 'updated_at' => $now
            ], ['%s', '%d', '%d', '%f', '%s', '%d', '%s']);
            $wpdb->suppress_errors($suppress);
            if ($inserted) {
                $added++;
            }
        }
        return $added;
    }

    /** Finalizes a streaming batch and schedules processing. Returns '' when empty. */
    public static function finish(string $id): string
    {
        global $wpdb;
        if ($id === '') {
            return '';
        }
        $items = OSH_Plugin::table('batch_items');
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$items} WHERE batch_id = %s", $id));
        if ($total < 1) {
            $wpdb->delete(OSH_Plugin::table('batches'), ['id' => $id], ['%s']);
            return '';
        }
        $wpdb->update(OSH_Plugin::table('batches'), [
            'status' => 'pending', 'total' => $total, 'updated_at' => current_time('mysql')
        ], ['id' => $id], ['%s', '%d', '%s'], ['%s']);
        self::schedule($id);
        return $id;
    }

    /** Queues exactly one follow-up chunk; duplicates are suppressed. */
    public static function schedule(string $id, int $delay = 1): void
    {
        $args = [$id];
        $when = time() + max(1, $delay);
        if (function_exists('as_schedule_single_action')) {
            if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action('osh_process_batch', $args, 'omniseller-hub')) {
                as_schedule_single_action($when, 'osh_process_batch', $args, 'omniseller-hub');
            }
            return;
        }
        if (!wp_next_scheduled('osh_process_batch', $args)) {
            wp_schedule_single_event($when, 'osh_process_batch', $args);
        }
        if ($delay <= 1 && !wp_doing_cron() && function_exists('spawn_cron')) {
            spawn_cron($when);
        }
    }

    private static function unschedule(string $id): void
    {
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_batch', [$id], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_batch', [$id]);
    }

    /** Atomic worker lock: only one process can move a batch from pending (or a stale run) to running. */
    private static function lock(string $id): bool
    {
        global $wpdb;
        $table = OSH_Plugin::table('batches');
        $staleBefore = wp_date('Y-m-d H:i:s', time() - self::STALE_SECONDS);
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = 'running', updated_at = %s WHERE id = %s AND (status = 'pending' OR (status = 'running' AND updated_at < %s))",
            current_time('mysql'),
            $id,
            $staleBefore
        ));
        return $updated === 1;
    }

    /** Processes one bounded chunk. Safe to call again after a crash. */
    public static function process(string $id, int $limit = 10): array
    {
        global $wpdb;
        $batches = OSH_Plugin::table('batches');
        $items = OSH_Plugin::table('batch_items');
        if (!self::lock($id)) {
            return ['ok' => false, 'reason' => __('این عملیات در حال اجراست یا متوقف شده است', 'omniseller-hub')];
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$items} WHERE batch_id = %s AND status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= %s) ORDER BY id LIMIT %d",
            $id,
            current_time('mysql'),
            max(1, min(50, $limit))
        ));
        $success = 0;
        $retrying = 0;
        $failed = 0;
        foreach ($rows as $row) {
            $live = self::get($id);
            if (!$live || in_array((string) $live->status, ['paused', 'cancelled'], true)) {
                break;
            }
            try {
                $outcome = self::applyItem($row, $id);
            } catch (Throwable $error) {
                // One unexpected item failure must not abort the rest of the chunk.
                $outcome = self::recordFailure($row, __('خطای پیش‌بینی‌نشده: ', 'omniseller-hub') . $error->getMessage());
            }
            if (!empty($outcome['ok'])) {
                $success++;
            } elseif (!empty($outcome['retry'])) {
                $retrying++;
            } else {
                $failed++;
            }
        }
        // Counters are always derived from items, so they self-heal after a crash.
        $counts = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) total, COALESCE(SUM(status = 'done'), 0) done, COALESCE(SUM(status = 'failed'), 0) failed, COALESCE(SUM(status = 'pending'), 0) pending, MIN(CASE WHEN status = 'pending' THEN next_attempt_at END) next_at FROM {$items} WHERE batch_id = %s",
            $id
        ));
        $current = self::get($id);
        if (!$current || !$counts) {
            return ['ok' => false, 'reason' => __('عملیات پیدا نشد', 'omniseller-hub')];
        }
        $status = in_array($current->status, ['paused', 'cancelled'], true)
            ? $current->status
            : ((int) $counts->pending > 0 ? 'pending' : 'done');
        $wpdb->update($batches, [
            'status' => $status,
            'total' => (int) $counts->total,
            'success' => (int) $counts->done,
            'failed' => (int) $counts->failed,
            'updated_at' => current_time('mysql')
        ], ['id' => $id], ['%s', '%d', '%d', '%d', '%s'], ['%s']);
        if ($status === 'pending') {
            $next = $counts->next_at ? (OSH_Utils::toTimestamp((string) $counts->next_at) ?? 0) : 0;
            self::schedule($id, $next > time() ? $next - time() : 2);
        }
        return ['ok' => true, 'batch' => $id, 'processed' => count($rows), 'success' => $success, 'retrying' => $retrying, 'failed' => $failed, 'remaining' => (int) $counts->pending, 'status' => $status];
    }

    /**
     * Applies one item atomically: price, history and item status commit together.
     * A crash therefore leaves either the complete result or a retryable item.
     */
    private static function applyItem(object $row, string $batchId): array
    {
        global $wpdb;
        $target = (float) $row->new_price;
        $postId = (int) $row->variation_id ?: (int) $row->product_id;
        $result = OSH_DB::transaction(static function () use ($wpdb, $row, $batchId, $target, $postId) {
            // Serialize against any other writer of this product's regular price.
            $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_regular_price' FOR UPDATE", $postId));
            if ($wpdb->last_error) {
                throw new RuntimeException(esc_html__('قفل قیمت محصول ممکن نشد.', 'omniseller-hub'));
            }
            wp_cache_delete($postId, 'post_meta');
            $item = wc_get_product($postId);
            if (!$item) {
                throw new RuntimeException(esc_html__('محصول یا تنوع پیدا نشد', 'omniseller-hub'));
            }
            $history = OSH_Plugin::table('price_history');
            $items = OSH_Plugin::table('batch_items');
            $existing = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$history} WHERE batch_id = %s AND product_id = %d AND variation_id = %d AND channel_key = 'woocommerce' LIMIT 1",
                $batchId,
                (int) $row->product_id,
                (int) $row->variation_id
            ));
            if ($existing) {
                // A previous run applied it but could not finish the bookkeeping.
                if ($wpdb->update($items, ['status' => 'done', 'error' => null, 'next_attempt_at' => null, 'updated_at' => current_time('mysql')], ['id' => (int) $row->id], ['%s', '%s', '%s', '%s'], ['%d']) !== 1) {
                    throw new RuntimeException(esc_html__('ثبت وضعیت ردیف ناموفق بود.', 'omniseller-hub'));
                }
                return ['state' => 'recovered'];
            }
            $old = (float) $item->get_regular_price();
            $sale = $item->get_sale_price();
            if ($sale !== '' && $sale !== null && (float) $sale > $target) {
                throw new RuntimeException(esc_html__('قیمت حراج فعلی بالاتر از قیمت جدید است؛ ابتدا قیمت حراج را اصلاح کنید.', 'omniseller-hub'));
            }
            $state = abs($old - $target) < 0.009 ? 'unchanged' : 'applied';
            if ($state === 'applied') {
                $item->set_regular_price((string) $target);
                $item->save();
                if (abs((float) $item->get_regular_price() - $target) > 0.009) {
                    throw new RuntimeException(esc_html__('قیمت ذخیره‌شده با هدف مطابقت ندارد.', 'omniseller-hub'));
                }
            }
            if ($wpdb->insert($history, [
                'batch_id' => $batchId, 'created_at' => current_time('mysql'), 'user_id' => get_current_user_id(),
                'channel_key' => 'woocommerce', 'rule_id' => 0, 'product_id' => (int) $row->product_id,
                'variation_id' => (int) $row->variation_id, 'old_price' => $old, 'new_price' => $target, 'status' => $state
            ], ['%s', '%s', '%d', '%s', '%d', '%d', '%d', '%f', '%f', '%s']) === false) {
                throw new RuntimeException(esc_html__('ثبت تاریخچه قیمت ناموفق بود.', 'omniseller-hub'));
            }
            if ($wpdb->update($items, ['status' => 'done', 'error' => null, 'next_attempt_at' => null, 'updated_at' => current_time('mysql')], ['id' => (int) $row->id], ['%s', '%s', '%s', '%s'], ['%d']) !== 1) {
                throw new RuntimeException(esc_html__('ثبت وضعیت ردیف ناموفق بود.', 'omniseller-hub'));
            }
            return ['state' => $state];
        });
        if ($result['ok']) {
            return ['ok' => true];
        }
        return self::recordFailure($row, (string) ($result['error'] ?? __('خطای نامشخص', 'omniseller-hub')));
    }

    /** Bounded retry bookkeeping shared by handled and unexpected item errors. */
    private static function recordFailure(object $row, string $message): array
    {
        global $wpdb;
        $attempts = (int) $row->attempts + 1;
        $max = max(1, (int) apply_filters('osh_batch_max_attempts', self::MAX_ATTEMPTS));
        $backoff = array_values((array) apply_filters('osh_batch_backoff', self::BACKOFF));
        $retry = $attempts < $max;
        $delay = $retry ? max(0, (int) ($backoff[min($attempts - 1, count($backoff) - 1)] ?? 60)) : 0;
        $wpdb->update(OSH_Plugin::table('batch_items'), [
            'attempts' => $attempts,
            'status' => $retry ? 'pending' : 'failed',
            'next_attempt_at' => $retry ? wp_date('Y-m-d H:i:s', time() + $delay) : null,
            'error' => mb_substr($message, 0, 300),
            'updated_at' => current_time('mysql')
        ], ['id' => (int) $row->id], ['%d', '%s', '%s', '%s', '%s'], ['%d']);
        return ['ok' => false, 'retry' => $retry, 'error' => $message];
    }

    public static function pause(string $id): void
    {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare("UPDATE " . OSH_Plugin::table('batches') . " SET status = 'paused', updated_at = %s WHERE id = %s AND status IN ('pending','running')", current_time('mysql'), $id));
        if ($changed) {
            self::unschedule($id);
        }
    }

    public static function resume(string $id): array
    {
        global $wpdb;
        $table = OSH_Plugin::table('batches');
        $row = self::get($id);
        if (!$row || !in_array($row->status, ['paused', 'failed'], true)) {
            return ['ok' => false, 'reason' => __('این عملیات قابل ادامه نیست', 'omniseller-hub')];
        }
        if ($wpdb->update($table, ['status' => 'pending', 'updated_at' => current_time('mysql')], ['id' => $id], ['%s', '%s'], ['%s']) !== 1) {
            return ['ok' => false, 'reason' => __('ادامه عملیات ممکن نشد', 'omniseller-hub')];
        }
        self::schedule($id);
        return ['ok' => true, 'batch' => $id];
    }

    public static function cancel(string $id): void
    {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare("UPDATE " . OSH_Plugin::table('batches') . " SET status = 'cancelled', updated_at = %s WHERE id = %s AND status IN ('pending','running','paused','failed')", current_time('mysql'), $id));
        if ($changed) {
            self::unschedule($id);
        }
    }

    public static function get(string $id): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('batches') . ' WHERE id = %s', $id)) ?: null;
    }

    public static function recent(int $limit = 8): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('batches') . ' ORDER BY created_at DESC LIMIT %d', $limit));
    }

    public static function items(string $id, int $limit = 100): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('batch_items') . ' WHERE batch_id = %s ORDER BY id LIMIT %d', $id, $limit));
    }

    /** Re-queues dead-letter items only; successful rows are never processed twice. */
    public static function retryFailed(string $id): array
    {
        global $wpdb;
        if (!self::get($id)) {
            return ['ok' => false, 'error' => __('عملیات پیدا نشد', 'omniseller-hub')];
        }
        $items = OSH_Plugin::table('batch_items');
        $count = $wpdb->query($wpdb->prepare("UPDATE {$items} SET status = 'pending', attempts = 0, next_attempt_at = NULL, error = NULL, updated_at = %s WHERE batch_id = %s AND status = 'failed'", current_time('mysql'), $id));
        if (!$count) {
            return ['ok' => false, 'error' => __('مورد ناموفقی برای تلاش مجدد نیست', 'omniseller-hub')];
        }
        $wpdb->update(OSH_Plugin::table('batches'), ['status' => 'pending', 'failed' => 0, 'updated_at' => current_time('mysql')], ['id' => $id], ['%s', '%d', '%s'], ['%s']);
        self::schedule($id);
        return ['ok' => true, 'retried' => (int) $count];
    }

    /** Requeues crashed workers and batches whose scheduled action disappeared. */
    public static function recover(): array
    {
        global $wpdb;
        if (get_transient('osh_batch_recover')) {
            return ['recovered' => [], 'rescheduled' => []];
        }
        set_transient('osh_batch_recover', 1, 5 * MINUTE_IN_SECONDS);
        $table = OSH_Plugin::table('batches');
        $staleBefore = wp_date('Y-m-d H:i:s', time() - self::STALE_SECONDS);
        $recovered = [];
        foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE status = 'running' AND updated_at < %s", $staleBefore)) as $id) {
            $changed = $wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'pending', updated_at = %s WHERE id = %s AND status = 'running' AND updated_at < %s", current_time('mysql'), $id, $staleBefore));
            if ($changed === 1) {
                self::schedule($id);
                $recovered[] = $id;
            }
        }
        // A request that died while building a streaming batch leaves no runnable items.
        $wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'failed', message = %s, updated_at = %s WHERE status = 'building' AND updated_at < %s", __('ساخت دسته نیمه‌کاره ماند؛ دوباره اجرا کنید.', 'omniseller-hub'), current_time('mysql'), $staleBefore));
        $rescheduled = [];
        foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE status = 'pending' AND updated_at < %s LIMIT 20", wp_date('Y-m-d H:i:s', time() - 300))) as $id) {
            self::schedule($id);
            $rescheduled[] = $id;
        }
        return ['recovered' => $recovered, 'rescheduled' => $rescheduled];
    }
}
