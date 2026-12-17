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

    /**
     * Serializes automation runs on this site. A second concurrent runner skips
     * instead of sending duplicate notifications or audits.
     *
     * @return array{rules:int, actions:int, matched:int, blocked:int, released:int, notifications_sent:int, notifications_accepted:int, notifications_failed:int, notifications_suppressed:int, details:array, skipped?:bool}
     */
    public static function run(): array
    {
        $lock = OSH_DB::acquireLock('automation', 0);
        if ($lock === '') {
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
                'details' => [['status' => 'skipped', 'error' => 'اجرای خودکار دیگری در حال انجام است.']],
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
            return ['rules' => 0, 'actions' => 0, 'matched' => 0, 'blocked' => 0, 'released' => 0, 'notifications_sent' => 0, 'notifications_accepted' => 0, 'notifications_failed' => 0, 'notifications_suppressed' => 0, 'details' => ['error' => 'ووکامرس فعال نیست']];
        }
        $rules = $wpdb->get_results('SELECT * FROM ' . OSH_Plugin::table('rules') . ' WHERE active = 1 ORDER BY id ASC');
        $actions = 0;
        $matchedTotal = 0;
        $blockedTotal = 0;
        $releasedTotal = 0;
        $notificationsSent = 0;
        $notificationsFailed = 0;
        $notificationsSuppressed = 0;
        $details = [];
        $maxPagesFilter = max(1, (int) apply_filters('osh_automation_max_pages', self::MAX_PAGES));
        $cooldown = max(0, (int) apply_filters('osh_notification_cooldown', HOUR_IN_SECONDS));
        foreach ($rules as $rule) {
            $channel = sanitize_key((string) $rule->channel_key);
            if ($channel === '') {
                continue;
            }
            $args = ['limit' => self::PAGE_SIZE, 'return' => 'objects', 'status' => 'publish', 'paginate' => true];
            if ((int) $rule->category_id) {
                $term = get_term((int) $rule->category_id, 'product_cat');
                if (!$term || is_wp_error($term)) {
                    continue;
                }
                $args['category'] = [$term->slug];
            }
            $matched = 0;
            $ruleActions = 0;
            $seen = [];
            $maxPages = $maxPagesFilter;
            $truncated = false;
            $page = 1;
            do {
                $args['page'] = $page;
                $result = wc_get_products($args);
                $products = is_object($result) && isset($result->products) ? $result->products : (array) $result;
                $totalPages = is_object($result) && isset($result->max_num_pages) ? (int) $result->max_num_pages : $page;
                if ($totalPages > $maxPagesFilter) {
                    $truncated = true;
                }
                foreach ($products as $product) {
                    $productId = (int) $product->get_id();
                    $stock = $product->get_stock_quantity();
                    if (!self::matches($stock === null ? null : (int) $stock, (string) $rule->operator, (int) $rule->threshold)) {
                        continue;
                    }
                    $matched++;
                    $seen[$productId] = true;
                    if ($rule->action === 'block_channel') {
                        $existing = OSH_Channel_State::get($productId, 0, $channel);
                        $marker = self::blockMarker((int) $rule->id);
                        $alreadyBlocked = $existing && $existing->state === 'blocked' && str_starts_with((string) $existing->error, $marker);
                        if (!in_array($channel, array_keys(OSH_Connector_Registry::all()), true)) {
                            continue;
                        }
                        if ($alreadyBlocked) {
                            continue;
                        }
                        // Soft block only: preserve channel_prices rows, ownership and campaign history.
                        $ok = OSH_Channel_State::record($productId, 0, $channel, 'blocked', [
                            'error' => $marker . 'توقف انتشار خودکار به دلیل موجودی کم (قاعده #' . (int) $rule->id . ')',
                        ]);
                        if ($ok) {
                            $ruleActions++;
                            $blockedTotal++;
                            OSH_Plugin::audit('automation_blocked', 'product', $productId, [
                                'rule' => (int) $rule->id,
                                'channel' => $channel,
                                'stock' => $stock,
                                'soft_block' => true,
                                'price_preserved' => true,
                            ]);
                        }
                    } elseif ($rule->action === 'notify') {
                        $recipient = sanitize_email((string) apply_filters('osh_notification_email', get_option('admin_email'), $rule, $product));
                        $accepted = false;
                        $error = '';
                        $status = 'failed';
                        $detailsRow = [
                            'rule' => (int) $rule->id,
                            'stock' => $stock,
                            'channel' => $channel,
                            'recipient' => $recipient,
                            'transport_accepted' => false,
                            'delivery_confirmed' => false,
                            'status' => 'failed',
                            'error' => $error,
                        ];
                        if ($recipient === '') {
                            $error = 'گیرنده ایمیل معتبر تنظیم نشده است';
                            $detailsRow['error'] = $error;
                            OSH_Plugin::audit('automation_notify', 'product', $productId, $detailsRow);
                        } else {
                            $cooldownKey = self::notificationKey((int) $rule->id, $productId, $recipient, $channel);
                            if ($cooldown > 0 && get_transient($cooldownKey)) {
                                $notificationsSuppressed++;
                                $ruleActions++;
                                $details[] = ['rule' => (int) $rule->id, 'product' => $productId, 'stock' => $stock, 'channel' => $channel, 'status' => 'suppressed', 'transport_accepted' => false, 'delivery_confirmed' => false, 'recipient' => $recipient, 'error' => ''];
                                continue;
                            }
                            $ruleActions++;
                            // Durable attempt marker: if the process dies during wp_mail this remains "attempted", never accepted.
                            $detailsRow['status'] = 'attempted';
                            $detailsRow['state'] = 'attempted';
                            OSH_Plugin::audit('automation_notify', 'product', $productId, $detailsRow);
                            $attemptAuditId = (int) $wpdb->insert_id;
                            $subject = sprintf('[%s] هشدار موجودی: %s', wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES), $product->get_name());
                            $message = sprintf(
                                "قاعده: %s\nمحصول: %s (#%d)\nکانال: %s\nموجودی فعلی: %s\nشرط: %s %d\n",
                                $rule->name,
                                $product->get_name(),
                                $productId,
                                $channel,
                                $stock === null ? '—' : (string) $stock,
                                $rule->operator === 'eq' ? '=' : '<=',
                                (int) $rule->threshold
                            );
                            try {
                                $mailResult = wp_mail($recipient, $subject, $message);
                                $accepted = $mailResult === true;
                                if (is_wp_error($mailResult)) {
                                    $error = $mailResult->get_error_message();
                                } elseif (!$accepted) {
                                    $error = 'wp_mail ارسال را تأیید نکرد';
                                }
                            } catch (Throwable $e) {
                                $accepted = false;
                                $error = $e->getMessage();
                            }
                            $error = mb_substr(sanitize_text_field($error), 0, 200);
                            $status = $accepted ? 'accepted' : 'failed';
                            $detailsRow['status'] = $status;
                            $detailsRow['state'] = $status;
                            $detailsRow['transport_accepted'] = $accepted;
                            $detailsRow['delivery_confirmed'] = false;
                            $detailsRow['error'] = $error;
                            $encoded = wp_json_encode($detailsRow, JSON_UNESCAPED_UNICODE);
                            if ($attemptAuditId > 0) {
                                $wpdb->update(
                                    OSH_Plugin::table('audit'),
                                    ['details' => $encoded],
                                    ['id' => $attemptAuditId],
                                    ['%s'],
                                    ['%d']
                                );
                            } else {
                                OSH_Plugin::audit('automation_notify', 'product', $productId, $detailsRow);
                            }
                            if ($accepted && $cooldown > 0) {
                                set_transient($cooldownKey, 1, $cooldown);
                            }
                        }
                        if ($accepted) {
                            $notificationsSent++;
                        } else {
                            $notificationsFailed++;
                        }
                        $details[] = ['rule' => (int) $rule->id, 'product' => $productId, 'stock' => $stock, 'channel' => $channel, 'status' => $status, 'transport_accepted' => $accepted, 'delivery_confirmed' => false, 'recipient' => $recipient, 'error' => $error];
                    }
                }
                $page++;
            } while ($page <= min($maxPages, $totalPages));

            if ($rule->action === 'block_channel' && !$truncated) {
                $released = self::releaseRule((int) $rule->id, $channel, $seen);
                $releasedTotal += $released;
            }
            $matchedTotal += $matched;
            $actions += $ruleActions;
            if ($truncated) {
                $details[] = ['rule' => (int) $rule->id, 'status' => 'truncated', 'max_pages' => $maxPagesFilter];
            }
            $wpdb->update(
                OSH_Plugin::table('rules'),
                ['last_run' => current_time('mysql'), 'last_actions' => $matched],
                ['id' => (int) $rule->id],
                ['%s', '%d'],
                ['%d']
            );
        }
        OSH_Plugin::audit('automation_run', 'rule', 0, [
            'rules' => count($rules),
            'matched' => $matchedTotal,
            'actions' => $actions,
            'blocked' => $blockedTotal,
            'released' => $releasedTotal,
            'notifications_sent' => $notificationsSent,
            'notifications_accepted' => $notificationsSent,
            'notifications_failed' => $notificationsFailed,
            'notifications_suppressed' => $notificationsSuppressed,
        ]);
        return [
            'rules' => count($rules),
            'actions' => $actions,
            'matched' => $matchedTotal,
            'blocked' => $blockedTotal,
            'released' => $releasedTotal,
            'notifications_sent' => $notificationsSent,
            'notifications_accepted' => $notificationsSent,
            'notifications_failed' => $notificationsFailed,
            'notifications_suppressed' => $notificationsSuppressed,
            'details' => $details,
        ];
    }

    /** Available channels for a rule target. */
    public static function channels(): array
    {
        global $wpdb;
        return $wpdb->get_results('SELECT channel_key, label FROM ' . OSH_Plugin::table('channels') . ' ORDER BY id');
    }
}
