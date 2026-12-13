<?php
/**
 * Durable, resumable batch processor with a DB cursor and worker lock.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Batches
{
    public const ACTIVE = ['pending', 'running', 'paused'];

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
        $wpdb->insert(OSH_Plugin::table('batches'), [
            'id' => $id,
            'type' => $type,
            'status' => 'pending',
            'total' => count($unique),
            'success' => 0,
            'failed' => 0,
            'message' => '',
            'created_at' => current_time('mysql'),
            'updated_at' => current_time('mysql')
        ], ['%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s']);
        foreach ($unique as $row) {
            $wpdb->insert(OSH_Plugin::table('batch_items'), [
                'batch_id' => $id,
                'product_id' => (int) $row['product_id'],
                'variation_id' => (int) ($row['variation_id'] ?? 0),
                'new_price' => (float) $row['new_price'],
                'status' => 'pending',
                'updated_at' => current_time('mysql')
            ], ['%s', '%d', '%d', '%f', '%s', '%s']);
        }
        self::schedule($id);
        return $id;
    }

    public static function schedule(string $id, int $delay = 1): void
    {
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(time() + $delay, 'osh_process_batch', [$id], 'omniseller-hub');
            return;
        }
        // No Action Scheduler: run one safe chunk in the current request.
        self::process($id);
    }

    /** Atomic worker lock: only one process can move a batch from pending to running. */
    private static function lock(string $id): bool
    {
        global $wpdb;
        $table = OSH_Plugin::table('batches');
        $staleBefore = wp_date('Y-m-d H:i:s', time() - 900);
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = 'running', updated_at = %s WHERE id = %s AND (status = 'pending' OR (status = 'running' AND updated_at < %s))",
            current_time('mysql'),
            $id,
            $staleBefore
        ));
        return $updated === 1;
    }

    /** Processes one chunk. Safe to call again after a crash. */
    public static function process(string $id, int $limit = 10): array
    {
        global $wpdb;
        $batches = OSH_Plugin::table('batches');
        $items = OSH_Plugin::table('batch_items');
        if (!self::lock($id)) {
            return ['ok' => false, 'reason' => 'این عملیات در حال اجراست یا متوقف شده است'];
        }
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$items} WHERE batch_id = %s AND status = 'pending' ORDER BY id LIMIT %d", $id, max(1, $limit)));
        $success = 0;
        $failed = 0;
        foreach ($rows as $row) {
            try {
                $item = (int) $row->variation_id ? wc_get_product((int) $row->variation_id) : wc_get_product((int) $row->product_id);
                if (!$item) {
                    throw new RuntimeException('محصول یا Variation پیدا نشد');
                }
                $old = (float) $item->get_regular_price();
                $item->set_regular_price((string) $row->new_price);
                $item->save();
                $wpdb->insert(OSH_Plugin::table('price_history'), [
                    'batch_id' => $id,
                    'created_at' => current_time('mysql'),
                    'user_id' => get_current_user_id(),
                    'channel_key' => 'woocommerce',
                    'rule_id' => 0,
                    'product_id' => (int) $row->product_id,
                    'variation_id' => (int) $row->variation_id,
                    'old_price' => $old,
                    'new_price' => (float) $row->new_price,
                    'status' => 'applied'
                ], ['%s', '%s', '%d', '%s', '%d', '%d', '%d', '%f', '%f', '%s']);
                $wpdb->update($items, ['status' => 'done', 'updated_at' => current_time('mysql')], ['id' => (int) $row->id], ['%s', '%s'], ['%d']);
                $success++;
            } catch (Throwable $error) {
                $wpdb->update($items, ['status' => 'failed', 'error' => $error->getMessage(), 'updated_at' => current_time('mysql')], ['id' => (int) $row->id], ['%s', '%s', '%s'], ['%d']);
                $failed++;
            }
        }
        $pending = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$items} WHERE batch_id = %s AND status = 'pending'", $id));
        $current = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$batches} WHERE id = %s", $id));
        $status = $current->status === 'running' ? ($pending > 0 ? 'pending' : 'done') : $current->status;
        $wpdb->update($batches, [
            'status' => $status,
            'success' => (int) $current->success + $success,
            'failed' => (int) $current->failed + $failed,
            'updated_at' => current_time('mysql')
        ], ['id' => $id], ['%s', '%d', '%d', '%s'], ['%s']);
        if ($pending > 0 && $status === 'pending') {
            self::schedule($id, 2);
        }
        return ['ok' => true, 'batch' => $id, 'processed' => count($rows), 'success' => $success, 'failed' => $failed, 'remaining' => $pending, 'status' => $status];
    }

    public static function pause(string $id): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("UPDATE " . OSH_Plugin::table('batches') . " SET status = 'paused', updated_at = %s WHERE id = %s AND status IN ('pending','running')", current_time('mysql'), $id));
    }

    public static function resume(string $id): array
    {
        global $wpdb;
        $table = OSH_Plugin::table('batches');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %s", $id));
        if (!$row || !in_array($row->status, ['paused', 'failed'], true)) {
            return ['ok' => false, 'reason' => 'این عملیات قابل ادامه نیست'];
        }
        $wpdb->update($table, ['status' => 'pending', 'updated_at' => current_time('mysql')], ['id' => $id], ['%s', '%s'], ['%s']);
        self::schedule($id);
        return ['ok' => true, 'batch' => $id];
    }

    public static function cancel(string $id): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("UPDATE " . OSH_Plugin::table('batches') . " SET status = 'cancelled', updated_at = %s WHERE id = %s AND status IN ('pending','running','paused')", current_time('mysql'), $id));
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

    /** Re-queues failed items only; successful rows are never processed twice. */
    public static function retryFailed(string $id): array
    {
        global $wpdb;
        $batch = self::get($id);
        if (!$batch) {
            return ['ok' => false, 'error' => 'عملیات پیدا نشد'];
        }
        $items = OSH_Plugin::table('batch_items');
        $count = $wpdb->query($wpdb->prepare("UPDATE {$items} SET status = 'pending', error = NULL, updated_at = %s WHERE batch_id = %s AND status = 'failed'", current_time('mysql'), $id));
        if (!$count) {
            return ['ok' => false, 'error' => 'مورد ناموفقی برای تلاش مجدد نیست'];
        }
        $wpdb->update(OSH_Plugin::table('batches'), ['status' => 'pending', 'failed' => 0, 'updated_at' => current_time('mysql')], ['id' => $id], ['%s', '%d', '%s'], ['%s']);
        self::schedule($id);
        return ['ok' => true, 'retried' => (int) $count];
    }
}
