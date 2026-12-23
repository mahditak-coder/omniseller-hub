<?php
/**
 * Automation rules engine (batch evaluation, no sync loops).
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Automation
{
    public const OPERATORS = ['lte', 'eq'];
    public const ACTIONS = ['block_channel', 'notify'];
    public const PAGE_SIZE = 100;
    public const MAX_PAGES = 100;

    /** Pure predicate so it can be unit tested without WordPress. */
    public static function matches(?int $stock, string $operator, int $threshold): bool
    {
        if ($stock === null) {
            return false;
        }
        return match ($operator) {
            'eq' => $stock === $threshold,
            default => $stock <= $threshold
        };
    }

    public const BLOCK_PREFIX = 'rule:';

    /** Marker stored in channel state error when a rule soft-blocks publication. */
    public static function blockMarker(int $ruleId): string
    {
        return self::BLOCK_PREFIX . $ruleId . '|';
    }

    /** Whether automation has soft-blocked this product/channel (price rows are never deleted). */
    public static function isBlocked(int $productId, string $channel, int $variationId = 0): bool
    {
        $state = OSH_Channel_State::get($productId, $variationId, $channel);
        return $state && $state->state === 'blocked';
    }

    /** Restores a soft-blocked row to published when a remote post exists, otherwise draft. */
    private static function unblockRow(object $row, int $ruleId): bool
    {
        $restore = (string) $row->state !== '' && (string) $row->remote_id !== '' ? 'published' : 'draft';
        $ok = OSH_Channel_State::record((int) $row->product_id, (int) $row->variation_id, (string) $row->channel_key, $restore, ['error' => null]);
        if ($ok) {
            OSH_Plugin::audit('automation_unblocked', 'product', (int) $row->product_id, [
                'rule' => $ruleId,
                'channel' => (string) $row->channel_key,
                'state' => $restore,
            ]);
        }
        return $ok;
    }

    /**
     * Releases soft blocks created by a rule. When $keepProductIds is provided,
     * matching products stay blocked and only recovered products are released.
     *
     * @param array<int,bool>|null $keepProductIds
     */
    public static function releaseRule(int $ruleId, string $channelKey = '', ?array $keepProductIds = null, int $maxRows = 5000): int
    {
        global $wpdb;
        $table = OSH_Plugin::table(OSH_Channel_State::TABLE);
        $like = $wpdb->esc_like(self::blockMarker($ruleId)) . '%';
        $released = 0;
        $processed = 0;
        $lastId = 0;
        while ($processed < $maxRows) {
            if ($channelKey !== '') {
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT * FROM {$table} WHERE state = 'blocked' AND channel_key = %s AND error LIKE %s AND id > %d ORDER BY id ASC LIMIT 500",
                    $channelKey,
                    $like,
                    $lastId
                )) ?: [];
            } else {
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT * FROM {$table} WHERE state = 'blocked' AND error LIKE %s AND id > %d ORDER BY id ASC LIMIT 500",
                    $like,
                    $lastId
                )) ?: [];
            }
            if (!$rows) {
                break;
            }
            foreach ($rows as $row) {
                $lastId = max($lastId, (int) $row->id);
                $processed++;
                if ($keepProductIds !== null && isset($keepProductIds[(int) $row->product_id])) {
                    continue;
                }
                if (self::unblockRow($row, $ruleId)) {
                    $released++;
                }
                if ($processed >= $maxRows) {
                    break;
                }
            }
            if (count($rows) < 500) {
                break;
            }
        }
        return $released;
    }

    private static function notificationKey(int $ruleId, int $productId, string $recipient, string $channel): string
    {
        return 'osh_n_' . $ruleId . '_' . substr(hash('sha256', $ruleId . '|' . $productId . '|' . strtolower($recipient) . '|' . $channel), 0, 24);
    }

    /** Clears a notification cooldown marker (used after operator action or tests). */
    public static function clearNotificationCooldown(int $ruleId, int $productId, string $recipient = '', string $channel = ''): void
    {
        global $wpdb;
        if ($channel === '') {
            $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('rules') . ' WHERE id = %d', $ruleId));
            $channel = $row ? (string) $row->channel_key : '';
        }
        if ($recipient === '') {
            $recipient = (string) get_option('admin_email');
        }
        delete_transient(self::notificationKey($ruleId, $productId, $recipient, $channel));
    }

    /** Empty counters shared by a single run and its resumable continuation. */
    private static function emptyState(): array
    {
        return [
            'matched' => 0,
            'actions' => 0,
            'blocked' => 0,
            'released' => 0,
            'notifications_accepted' => 0,
            'notifications_failed' => 0,
            'notifications_suppressed' => 0,
            'details' => [],
            'phase' => 'scan',
            'scan_cursor' => 0,
            'release_cursor' => 0,
        ];
    }

    private static function emptyTotals(): array
    {
        return [
            'rules' => 0,
            'actions' => 0,
            'matched' => 0,
            'blocked' => 0,
            'released' => 0,
            'notifications_sent' => 0,
            'notifications_accepted' => 0,
            'notifications_failed' => 0,
            'notifications_suppressed' => 0,
            'details' => [],
        ];
    }

    /**
     * Serializes automation runs on this site. A second concurrent runner skips
     * instead of sending duplicate notifications or audits. Each rule is
     * evaluated in bounded keyset chunks; work that exceeds the request budget
     * is persisted as a resumable durable task.
     *
     * @return array{rules:int, actions:int, matched:int, blocked:int, released:int, notifications_sent:int, notifications_accepted:int, notifications_failed:int, notifications_suppressed:int, details:array, skipped?:bool}
     */
    public static function run(): array
    {
        $lock = OSH_DB::acquireLock('automation', 0);
        if ($lock === '') {
            return self::emptyTotals() + [
                'details' => [['status' => 'skipped', 'error' => __('اجرای خودکار دیگری در حال انجام است.', 'omniseller-hub')]],
                'skipped' => true,
            ];
        }
        try {
            return self::runLocked();
        } finally {
            OSH_DB::releaseLock($lock);
        }
    }

    /** @return array{rules:int, actions:int, matched:int, blocked:int, released:int, notifications_sent:int, notifications_accepted:int, notifications_failed:int, notifications_suppressed:int, details:array} */
    private static function runLocked(): array
    {
        global $wpdb;
        if (!function_exists('wc_get_products')) {
            return self::emptyTotals() + ['details' => ['error' => __('ووکامرس فعال نیست', 'omniseller-hub')]];
        }
        $table = OSH_Plugin::table('rules');
        $budget = max(1, (int) apply_filters('osh_automation_request_budget', 20));
        $deadline = microtime(true) + $budget;
        $totals = self::emptyTotals();
        $rulesSeen = 0;
        $cursor = 0;
        $queued = 0;
        do {
            $rules = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE active = 1 AND id > %d ORDER BY id ASC LIMIT 50", $cursor)) ?: [];
            foreach ($rules as $rule) {
                $cursor = (int) $rule->id;
                $rulesSeen++;
                $result = self::runRuleInline($rule, $deadline);
                $totals['matched'] += (int) $result['matched'];
                $totals['actions'] += (int) $result['actions'];
                $totals['blocked'] += (int) $result['blocked'];
                $totals['released'] += (int) $result['released'];
                $totals['notifications_suppressed'] += (int) $result['notifications_suppressed'];
                $totals['notifications_failed'] += (int) $result['notifications_failed'];
                foreach ((array) $result['details'] as $detail) {
                    $totals['details'][] = $detail;
                }
                if (!empty($result['queued'])) {
                    $queued++;
                }
                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        } while (count($rules) === 50);

        // Deliver notifications queued by this run (and any retry that is due).
        $drained = self::drainNotificationQueue(50, max(1, (int) ($deadline - microtime(true))));
        $totals['notifications_accepted'] += $drained['accepted'];
        $totals['notifications_failed'] += $drained['failed'];
        $totals['notifications_sent'] = $totals['notifications_accepted'];
        if (!empty($drained['results'])) {
            $byNotification = [];
            foreach ($drained['results'] as $delivery) {
                $byNotification[(int) $delivery['id']] = $delivery;
            }
            foreach ($totals['details'] as $index => $detail) {
                $notificationId = (int) ($detail['notification_id'] ?? 0);
                if ($notificationId <= 0 || !isset($byNotification[$notificationId])) {
                    continue;
                }
                $delivery = $byNotification[$notificationId];
                $totals['details'][$index]['status'] = $delivery['status'];
                $totals['details'][$index]['transport_accepted'] = $delivery['status'] === 'accepted';
                $totals['details'][$index]['delivery_confirmed'] = false;
                $totals['details'][$index]['error'] = $delivery['error'];
                unset($totals['details'][$index]['notification_id']);
            }
        }
        $totals['rules'] = $rulesSeen;
        if ($queued > 0) {
            $totals['details'][] = ['status' => 'queued', 'rules' => $queued, 'message' => __('ادامه اجرای قواعد بزرگ در پس‌زمینه ذخیره شد.', 'omniseller-hub')];
        }
        OSH_Plugin::audit('automation_run', 'rule', 0, [
            'rules' => $totals['rules'],
            'matched' => $totals['matched'],
            'actions' => $totals['actions'],
            'blocked' => $totals['blocked'],
            'released' => $totals['released'],
            'notifications_sent' => $totals['notifications_accepted'],
            'notifications_accepted' => $totals['notifications_accepted'],
            'notifications_failed' => $totals['notifications_failed'],
            'notifications_suppressed' => $totals['notifications_suppressed'],
        ]);
        return $totals;
    }

    /** Runs one rule in bounded chunks until done or the request budget expires. */
    private static function runRuleInline(object $rule, float $deadline): array
    {
        $state = self::emptyState();
        $limit = self::PAGE_SIZE;
        while (true) {
            $chunk = self::applyRuleChunk($rule, $limit, $state);
            $state = $chunk['state'];
            if (!empty($chunk['done'])) {
                self::finalizeRule($rule, $state);
                return $state + ['queued' => false];
            }
            if (microtime(true) >= $deadline) {
                $taskId = self::findTask((int) $rule->id);
                if ($taskId === null) {
                    $taskId = OSH_Tasks::enqueue('automation_rule', ['rule_id' => (int) $rule->id] + $state, (int) $state['scan_cursor']);
                }
                $state['details'][] = ['rule' => (int) $rule->id, 'status' => 'resumable', 'task' => $taskId];
                return $state + ['queued' => $taskId !== ''];
            }
        }
    }

    private static function findTask(int $ruleId): ?string
    {
        return OSH_Tasks::findActive('automation_rule', '"rule_id":' . $ruleId . ',');
    }

    /** Persists a completed rule: release stale soft blocks and record progress. */
    private static function finalizeRule(object $rule, array $state): void
    {
        global $wpdb;
        $wpdb->update(
            OSH_Plugin::table('rules'),
            ['last_run' => current_time('mysql'), 'last_actions' => (int) $state['matched']],
            ['id' => (int) $rule->id],
            ['%s', '%d'],
            ['%d']
        );
    }

    /**
     * Processes one bounded chunk of a rule.
     *
     * @param array<string,mixed> $state
     * @return array{done:bool, state:array, processed:int}
     */
    private static function applyRuleChunk(object $rule, int $limit, array $state): array
    {
        $limit = max(1, min(200, $limit));
        $channel = sanitize_key((string) $rule->channel_key);
        if ($channel === '') {
            return ['done' => true, 'state' => $state + ['phase' => 'done'], 'processed' => 0];
        }
        if ($state['phase'] === 'scan') {
            $ids = self::chunkProductIds((int) $rule->category_id, (int) $state['scan_cursor'], $limit);
            if (!$ids) {
                $state['phase'] = $rule->action === 'block_channel' ? 'release' : 'done';
                return ['done' => $state['phase'] === 'done', 'state' => $state, 'processed' => 0];
            }
            self::scanProducts($rule, $channel, $ids, $state);
            $state['scan_cursor'] = (int) end($ids);
            if (count($ids) < $limit) {
                $state['phase'] = $rule->action === 'block_channel' ? 'release' : 'done';
            }
            return ['done' => $state['phase'] === 'done', 'state' => $state, 'processed' => count($ids)];
        }
        if ($state['phase'] === 'release') {
            $rows = self::chunkBlockedRows((int) $rule->id, $channel, (int) $state['release_cursor'], $limit);
            if (!$rows) {
                $state['phase'] = 'done';
                return ['done' => true, 'state' => $state, 'processed' => 0];
            }
            foreach ($rows as $row) {
                $state['release_cursor'] = max((int) $state['release_cursor'], (int) $row->id);
                $product = wc_get_product((int) $row->product_id);
                $stock = $product ? $product->get_stock_quantity() : null;
                if (self::matches($stock === null ? null : (int) $stock, (string) $rule->operator, (int) $rule->threshold)) {
                    continue; // still low: keep the soft block
                }
                if (self::unblockRow($row, (int) $rule->id)) {
                    $state['released']++;
                }
            }
            if (count($rows) < $limit) {
                $state['phase'] = 'done';
            }
            return ['done' => $state['phase'] === 'done', 'state' => $state, 'processed' => count($rows)];
        }
        return ['done' => true, 'state' => $state, 'processed' => 0];
    }

    /** Keyset page of published product IDs, optionally restricted to a category. */
    private static function chunkProductIds(int $categoryId, int $cursor, int $limit): array
    {
        global $wpdb;
        if ($categoryId > 0) {
            $term = get_term($categoryId, 'product_cat');
            if (!$term || is_wp_error($term)) {
                return [];
            }
            $sql = $wpdb->prepare(
                "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
                 WHERE p.post_type = 'product' AND p.post_status = 'publish'
                   AND tt.taxonomy = 'product_cat' AND tt.term_id = %d AND p.ID > %d
                 ORDER BY p.ID ASC LIMIT %d",
                $categoryId,
                $cursor,
                $limit
            );
        } else {
            $sql = $wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} p
                 WHERE p.post_type = 'product' AND p.post_status = 'publish' AND p.ID > %d
                 ORDER BY p.ID ASC LIMIT %d",
                $cursor,
                $limit
            );
        }
        return array_map('intval', (array) $wpdb->get_col($sql));
    }

    /** Loads one bounded product page (paginated, never the full catalog). */
    private static function chunkProducts(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $result = wc_get_products([
            'include' => $ids,
            'limit' => count($ids),
            'return' => 'objects',
            'paginate' => true,
        ]);
        $products = is_object($result) && isset($result->products) ? (array) $result->products : (array) $result;
        $byId = [];
        foreach ($products as $product) {
            if ($product instanceof WC_Product) {
                $byId[$product->get_id()] = $product;
            }
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }
        return $ordered;
    }

    /**
     * Effective stock for low-stock rules: simple products use their own stock;
     * variable products use the lowest stock-managed variation (or the parent
     * quantity when variations inherit stock).
     */
    private static function effectiveStockForRule($product): ?int
    {
        if (!$product instanceof WC_Product) {
            return null;
        }
        if ($product->is_type('variable')) {
            $stocks = [];
            foreach ($product->get_children() as $childId) {
                $child = wc_get_product($childId);
                if ($child && $child->managing_stock() && $child->get_stock_quantity() !== null) {
                    $stocks[] = (int) $child->get_stock_quantity();
                }
            }
            if ($stocks) {
                return (int) min($stocks);
            }
        }
        $quantity = $product->get_stock_quantity();
        return $quantity === null ? null : (int) $quantity;
    }

    /** Evaluates and applies the block/notify action for one bounded product page. */
    private static function scanProducts(object $rule, string $channel, array $ids, array &$state): void
    {
        global $wpdb;
        $marker = self::blockMarker((int) $rule->id);
        $connectorExists = in_array($channel, array_keys(OSH_Connector_Registry::all()), true);
        foreach (self::chunkProducts($ids) as $product) {
            $productId = (int) $product->get_id();
            $stock = self::effectiveStockForRule($product);
            if (!self::matches($stock, (string) $rule->operator, (int) $rule->threshold)) {
                continue;
            }
            $state['matched']++;
            if ($rule->action === 'block_channel') {
                if (!$connectorExists) {
                    continue;
                }
                $existing = OSH_Channel_State::get($productId, 0, $channel);
                $alreadyBlocked = $existing && $existing->state === 'blocked' && str_starts_with((string) $existing->error, $marker);
                if ($alreadyBlocked) {
                    continue;
                }
                $ok = OSH_Channel_State::record($productId, 0, $channel, 'blocked', [
                    'error' => $marker . __('توقف انتشار خودکار به دلیل موجودی کم (قاعده #', 'omniseller-hub') . (int) $rule->id . ')',
                ]);
                if ($ok) {
                    $state['actions']++;
                    $state['blocked']++;
                    OSH_Plugin::audit('automation_blocked', 'product', $productId, [
                        'rule' => (int) $rule->id,
                        'channel' => $channel,
                        'stock' => $stock,
                        'soft_block' => true,
                        'price_preserved' => true,
                    ]);
                }
                continue;
            }
            if ($rule->action !== 'notify') {
                continue;
            }
            $recipient = sanitize_email((string) apply_filters('osh_notification_email', get_option('admin_email'), $rule, $product));
            if ($recipient === '') {
                $state['notifications_failed']++;
                $state['details'][] = ['rule' => (int) $rule->id, 'product' => $productId, 'stock' => $stock, 'channel' => $channel, 'status' => 'failed', 'transport_accepted' => false, 'delivery_confirmed' => false, 'recipient' => '', 'error' => __('گیرنده ایمیل معتبر تنظیم نشده است', 'omniseller-hub')];
                OSH_Plugin::audit('automation_notify', 'product', $productId, [
                    'rule' => (int) $rule->id,
                    'stock' => $stock,
                    'channel' => $channel,
                    'recipient' => '',
                    'transport_accepted' => false,
                    'delivery_confirmed' => false,
                    'status' => 'failed',
                    'error' => __('گیرنده ایمیل معتبر تنظیم نشده است', 'omniseller-hub'),
                ]);
                continue;
            }
            $queued = self::queueNotification($rule, $product, $stock, $channel, $recipient);
            if ($queued['status'] === 'suppressed') {
                $state['notifications_suppressed']++;
                $state['actions']++;
                $state['details'][] = ['rule' => (int) $rule->id, 'product' => $productId, 'stock' => $stock, 'channel' => $channel, 'status' => 'suppressed', 'transport_accepted' => false, 'delivery_confirmed' => false, 'recipient' => $recipient, 'error' => ''];
            } elseif ($queued['status'] === 'queued') {
                $state['actions']++;
                $state['details'][] = [
                    'rule' => (int) $rule->id,
                    'product' => $productId,
                    'stock' => $stock,
                    'channel' => $channel,
                    'status' => 'queued',
                    'transport_accepted' => false,
                    'delivery_confirmed' => false,
                    'recipient' => $recipient,
                    'error' => '',
                    'notification_id' => (int) $queued['id'],
                ];
            }
        }
    }

    /** Keyset page of soft-blocked rows owned by a rule. */
    private static function chunkBlockedRows(int $ruleId, string $channel, int $cursor, int $limit): array
    {
        global $wpdb;
        $table = OSH_Plugin::table(OSH_Channel_State::TABLE);
        $like = $wpdb->esc_like(self::blockMarker($ruleId)) . '%';
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE state = 'blocked' AND channel_key = %s AND error LIKE %s AND id > %d ORDER BY id ASC LIMIT %d",
            $channel,
            $like,
            $cursor,
            $limit
        )) ?: [];
    }

    /** Ensures queued notifications are drained by Action Scheduler even without an admin visit. */
    private static function scheduleNotificationDrain(int $delay = 1): void
    {
        $delay = max(1, $delay);
        if (function_exists('as_schedule_single_action')) {
            if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action('osh_automation_notifications', [], 'omniseller-hub')) {
                as_schedule_single_action(time() + $delay, 'osh_automation_notifications', [], 'omniseller-hub');
            }
            return;
        }
        if (!wp_next_scheduled('osh_automation_notifications')) {
            wp_schedule_single_event(time() + $delay, 'osh_automation_notifications');
        }
    }

    /**
     * Queues one notification with cooldown and active deduplication.
     * Returns suppressed|invalid|deduped|queued.
     */
    private static function queueNotification(object $rule, $product, $stock, string $channel, string $recipient): array
    {
        global $wpdb;
        $ruleId = (int) $rule->id;
        $productId = (int) $product->get_id();
        $cooldown = max(0, (int) apply_filters('osh_notification_cooldown', HOUR_IN_SECONDS));
        $cooldownKey = self::notificationKey($ruleId, $productId, $recipient, $channel);
        if ($cooldown > 0 && get_transient($cooldownKey)) {
            return ['status' => 'suppressed', 'id' => 0];
        }
        $dedupeKey = 'osh_q_' . $ruleId . '_' . substr(hash('sha256', $ruleId . '|' . $productId . '|' . strtolower($recipient) . '|' . $channel), 0, 24);
        $table = OSH_Plugin::table('notifications');
        $active = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE active_dedupe_key = %s AND status IN ('pending','sending')", $dedupeKey));
        if ($active > 0) {
            return ['status' => 'deduped', 'id' => 0];
        }
        $subject = sprintf(__('[%s] هشدار موجودی: %s', 'omniseller-hub'), wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES), $product->get_name());
        $message = sprintf(
            __('قاعده: %s
محصول: %s (#%d)
کانال: %s
موجودی فعلی: %s
شرط: %s %d
', 'omniseller-hub'),
            $rule->name,
            $product->get_name(),
            $productId,
            $channel,
            $stock === null ? '—' : (string) $stock,
            $rule->operator === 'eq' ? '=' : '<=',
            (int) $rule->threshold
        );
        $now = current_time('mysql');
        $inserted = $wpdb->insert($table, [
            'rule_id' => $ruleId,
            'product_id' => $productId,
            'channel_key' => $channel,
            'recipient' => $recipient,
            'subject' => mb_substr($subject, 0, 255),
            'message' => $message,
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => null,
            'error' => null,
            'active_dedupe_key' => $dedupeKey,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s']);
        if (!$inserted) {
            return ['status' => 'invalid', 'id' => 0];
        }
        $notificationId = (int) $wpdb->insert_id;
        self::scheduleNotificationDrain();
        return ['status' => 'queued', 'id' => $notificationId];
    }

    /**
     * Sends due queued notifications with bounded batches, an atomic claim per
     * row and exponential backoff for retryable failures.
     *
     * @return array{accepted:int, failed:int, processed:int, results:array}
     */
    public static function drainNotificationQueue(int $max = 20, int $maxSeconds = 15): array
    {
        global $wpdb;
        $max = max(1, min(200, $max));
        $deadline = microtime(true) + max(1, $maxSeconds);
        $table = OSH_Plugin::table('notifications');
        $cooldown = max(0, (int) apply_filters('osh_notification_cooldown', HOUR_IN_SECONDS));
        // A worker may have died between claiming "sending" and recording the
        // transport result. Never resend automatically; mark as failed with an
        // explicit error and keep the cooldown so a rescan does not duplicate.
        $stale = wp_date('Y-m-d H:i:s', time() - 900);
        $staleRows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE status = 'sending' AND updated_at < %s",
            $stale
        )) ?: [];
        foreach ($staleRows as $staleRow) {
            if ($cooldown > 0) {
                set_transient(self::notificationKey((int) $staleRow->rule_id, (int) $staleRow->product_id, (string) $staleRow->recipient, (string) $staleRow->channel_key), 1, $cooldown);
            }
            $claimed = $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET status = 'failed', next_attempt_at = NULL, error = %s, active_dedupe_key = NULL, updated_at = %s WHERE id = %d AND status = 'sending'",
                __('کارگر ارسال ایمیل قطع شد؛ وضعیت تحویل نامشخص است و به‌صورت خودکار دوباره ارسال نمی‌شود.', 'omniseller-hub'),
                current_time('mysql'),
                (int) $staleRow->id
            ));
            if ($claimed === 1) {
                OSH_Plugin::audit('automation_notify_recovered', 'product', (int) $staleRow->product_id, [
                    'notification_id' => (int) $staleRow->id,
                    'rule' => (int) $staleRow->rule_id,
                    'channel' => (string) $staleRow->channel_key,
                    'status' => 'failed',
                    'error' => 'stale_sending_unknown',
                ]);
            }
        }
        $backoff = array_values((array) apply_filters('osh_notification_backoff', [60, 300, 900, 1800, 3600]));
        $maxAttempts = max(1, (int) apply_filters('osh_notification_max_attempts', 5));
        $accepted = 0;
        $failed = 0;
        $processed = 0;
        $results = [];
        while ($processed < $max && microtime(true) < $deadline) {
            $now = current_time('mysql');
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$table} WHERE status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= %s) ORDER BY id ASC LIMIT 1",
                $now
            ));
            if (!$row) {
                break;
            }
            $ruleExists = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . OSH_Plugin::table('rules') . ' WHERE id = %d', (int) $row->rule_id));
            $productExists = (bool) wc_get_product((int) $row->product_id);
            if ($ruleExists <= 0 || !$productExists) {
                // Rule or product was removed; never send a stale alert.
                $wpdb->update($table, [
                    'status' => 'cancelled',
                    'active_dedupe_key' => null,
                    'updated_at' => current_time('mysql'),
                ], ['id' => (int) $row->id]);
                continue;
            }
            $claim = $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET status = 'sending', updated_at = %s WHERE id = %d AND status = 'pending'",
                $now,
                (int) $row->id
            ));
            if ($claim !== 1) {
                continue;
            }
            $processed++;
            $attempts = (int) $row->attempts + 1;
            $error = '';
            $ok = false;
            $detailsRow = [
                'rule' => (int) $row->rule_id,
                'stock' => null,
                'channel' => (string) $row->channel_key,
                'recipient' => (string) $row->recipient,
                'transport_accepted' => false,
                'delivery_confirmed' => false,
                'status' => 'attempted',
                'state' => 'attempted',
                'error' => '',
            ];
            OSH_Plugin::audit('automation_notify', 'product', (int) $row->product_id, $detailsRow);
            $attemptAuditId = (int) $wpdb->insert_id;
            try {
                $mailResult = wp_mail((string) $row->recipient, (string) $row->subject, (string) $row->message);
                $ok = $mailResult === true;
                if (is_wp_error($mailResult)) {
                    $error = $mailResult->get_error_message();
                } elseif (!$ok) {
                    $error = __('wp_mail ارسال را تأیید نکرد', 'omniseller-hub');
                }
            } catch (Throwable $exception) {
                $ok = false;
                $error = $exception->getMessage();
            }
            $error = mb_substr(sanitize_text_field($error), 0, 200);
            $status = $ok ? 'accepted' : 'failed';
            $detailsRow['status'] = $status;
            $detailsRow['state'] = $status;
            $detailsRow['transport_accepted'] = $ok;
            $detailsRow['delivery_confirmed'] = false;
            $detailsRow['error'] = $error;
            $encoded = wp_json_encode($detailsRow, JSON_UNESCAPED_UNICODE);
            if ($attemptAuditId > 0) {
                $wpdb->update(OSH_Plugin::table('audit'), ['details' => $encoded], ['id' => $attemptAuditId], ['%s'], ['%d']);
            } else {
                OSH_Plugin::audit('automation_notify', 'product', (int) $row->product_id, $detailsRow);
            }
            $results[] = [
                'id' => (int) $row->id,
                'rule_id' => (int) $row->rule_id,
                'product_id' => (int) $row->product_id,
                'status' => $status,
                'error' => $error,
            ];
            if ($ok) {
                $accepted++;
                $wpdb->update($table, [
                    'status' => 'accepted',
                    'attempts' => $attempts,
                    'next_attempt_at' => null,
                    'error' => null,
                    'active_dedupe_key' => null,
                    'updated_at' => current_time('mysql'),
                ], ['id' => (int) $row->id]);
                if ($cooldown > 0) {
                    set_transient(self::notificationKey((int) $row->rule_id, (int) $row->product_id, (string) $row->recipient, (string) $row->channel_key), 1, $cooldown);
                }
                continue;
            }
            $failed++;
            $delay = (int) ($backoff[min(max(0, $attempts - 1), count($backoff) - 1)] ?? 300);
            $terminal = $attempts >= $maxAttempts;
            $wpdb->update($table, [
                'status' => $terminal ? 'failed' : 'pending',
                'attempts' => $attempts,
                'next_attempt_at' => $terminal ? null : wp_date('Y-m-d H:i:s', time() + $delay),
                'error' => $error,
                // Keep the dedupe lock while a retry is pending; release only at a terminal state.
                'active_dedupe_key' => $terminal ? null : $row->active_dedupe_key,
                'updated_at' => current_time('mysql'),
            ], ['id' => (int) $row->id]);
        }
        $dueNow = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= %s)",
            current_time('mysql')
        ));
        if ($dueNow > 0) {
            self::scheduleNotificationDrain();
        } else {
            $nextPending = $wpdb->get_var("SELECT MIN(next_attempt_at) FROM {$table} WHERE status = 'pending'");
            if ($nextPending) {
                $nextTs = OSH_Utils::toTimestamp((string) $nextPending);
                self::scheduleNotificationDrain($nextTs !== null ? max(1, $nextTs - time()) : 60);
            }
        }
        return ['accepted' => $accepted, 'failed' => $failed, 'processed' => $processed, 'results' => $results];
    }

    /** Durable task chunk for one automation rule. */
    public static function processRuleTask(array $payload, int $cursor, int $limit): array
    {
        global $wpdb;
        $rule = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('rules') . ' WHERE id = %d', (int) ($payload['rule_id'] ?? 0)));
        if (!$rule) {
            return ['done' => true, 'processed' => 0, 'state' => ['phase' => 'done']];
        }
        $previous = array_replace(self::emptyState(), array_intersect_key($payload, self::emptyState()));
        $previousDetails = is_array($previous['details']) ? $previous['details'] : [];
        $state = $previous;
        $chunk = self::applyRuleChunk($rule, $limit, $state);
        $state = $chunk['state'];
        if (!empty($chunk['done'])) {
            self::finalizeRule($rule, $state);
        }
        $details = is_array($state['details']) ? $state['details'] : [];
        $delta = static fn (string $key): int => max(0, (int) $state[$key] - (int) $previous[$key]);
        $matchedDelta = $delta('matched');
        return [
            'done' => !empty($chunk['done']),
            'processed' => (int) $chunk['processed'],
            'success' => $matchedDelta,
            'failed' => 0,
            'state' => $state,
            'delta' => [
                'matched' => $matchedDelta,
                'actions' => $delta('actions'),
                'blocked' => $delta('blocked'),
                'released' => $delta('released'),
                'notifications_suppressed' => $delta('notifications_suppressed'),
                'notifications_failed' => $delta('notifications_failed'),
                // Only the newly appended details belong to this chunk;
                // cumulative details already live in the persisted task state.
                'details' => array_values(array_slice($details, count($previousDetails))),
            ],
        ];
    }

    /** Durable task chunk that drains due queued notifications. */
    public static function processNotificationTask(array $payload, int $cursor, int $limit): array
    {
        $result = self::drainNotificationQueue(max(1, min(200, $limit)), 10);
        return [
            'done' => true,
            'processed' => (int) $result['processed'],
            'success' => (int) $result['accepted'],
            'failed' => (int) $result['failed'],
            'delta' => ['accepted' => (int) $result['accepted'], 'failed' => (int) $result['failed']],
        ];
    }

    /** Scheduled continuation for a persisted automation rule task. */
    public static function resumeTask(string $id): void
    {
        OSH_Tasks::drain($id, 1000, self::PAGE_SIZE, 20);
    }

    /** Available channels for a rule target. */
    public static function channels(): array
    {
        global $wpdb;
        return $wpdb->get_results('SELECT channel_key, label FROM ' . OSH_Plugin::table('channels') . ' ORDER BY id');
    }
}
