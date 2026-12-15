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

    /**
     * Evaluates every active rule against the catalog and applies its action.
     *
     * @return array{rules:int, actions:int, details:array}
     */
    public static function run(): array
    {
        global $wpdb;
        if (!function_exists('wc_get_products')) {
            return ['rules' => 0, 'actions' => 0, 'details' => ['error' => 'ووکامرس فعال نیست']];
        }
        $rules = $wpdb->get_results('SELECT * FROM ' . OSH_Plugin::table('rules') . ' WHERE active = 1');
        $actions = 0;
        $notificationsSent = 0;
        $notificationsFailed = 0;
        $details = [];
        foreach ($rules as $rule) {
            $args = ['limit' => -1, 'return' => 'objects', 'status' => 'publish'];
            if ((int) $rule->category_id) {
                $term = get_term((int) $rule->category_id, 'product_cat');
                if (!$term || is_wp_error($term)) {
                    continue;
                }
                $args['category'] = [$term->slug];
            }
            $matched = 0;
            foreach (wc_get_products($args) as $product) {
                $stock = $product->get_stock_quantity();
                if (!self::matches($stock === null ? null : (int) $stock, $rule->operator, (int) $rule->threshold)) {
                    continue;
                }
                $matched++;
                if ($rule->action === 'block_channel') {
                    $deleted = $wpdb->delete(
                        OSH_Plugin::table('channel_prices'),
                        ['product_id' => $product->get_id(), 'channel_key' => $rule->channel_key],
                        ['%d', '%s']
                    );
                    if ($deleted) {
                        $actions++;
                        OSH_Plugin::audit('automation_blocked', 'product', $product->get_id(), ['rule' => (int) $rule->id, 'channel' => $rule->channel_key, 'stock' => $stock]);
                    }
                } else {
                    $actions++;
                    $recipient = sanitize_email((string) apply_filters('osh_notification_email', get_option('admin_email'), $rule, $product));
                    $accepted = false;
                    $error = '';
                    $status = 'failed';
                    $detailsRow = [
                        'rule' => (int) $rule->id,
                        'stock' => $stock,
                        'channel' => $rule->channel_key,
                        'recipient' => $recipient,
                        'transport_accepted' => false,
                        'delivery_confirmed' => false,
                        'status' => 'failed',
                        'error' => $error,
                    ];
                    if ($recipient === '') {
                        $error = 'گیرنده ایمیل معتبر تنظیم نشده است';
                        $detailsRow['error'] = $error;
                        OSH_Plugin::audit('automation_notify', 'product', $product->get_id(), $detailsRow);
                    } else {
                        // Durable attempt marker: if the process dies during wp_mail this remains "attempted", never accepted.
                        $detailsRow['status'] = 'attempted';
                        $detailsRow['state'] = 'attempted';
                        OSH_Plugin::audit('automation_notify', 'product', $product->get_id(), $detailsRow);
                        $attemptAuditId = (int) $wpdb->insert_id;
                        $subject = sprintf('[%s] هشدار موجودی: %s', wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES), $product->get_name());
                        $message = sprintf(
                            "قاعده: %s\nمحصول: %s (#%d)\nکانال: %s\nموجودی فعلی: %s\nشرط: %s %d\n",
                            $rule->name,
                            $product->get_name(),
                            $product->get_id(),
                            $rule->channel_key,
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
                            OSH_Plugin::audit('automation_notify', 'product', $product->get_id(), $detailsRow);
                        }
                    }
                    if ($accepted) {
                        $notificationsSent++;
                    } else {
                        $notificationsFailed++;
                    }
                    $details[] = ['rule' => (int) $rule->id, 'product' => $product->get_id(), 'stock' => $stock, 'channel' => $rule->channel_key, 'status' => $status, 'transport_accepted' => $accepted, 'delivery_confirmed' => false, 'recipient' => $recipient, 'error' => $error];
                }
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
            'actions' => $actions,
            'notifications_sent' => $notificationsSent,
            'notifications_accepted' => $notificationsSent,
            'notifications_failed' => $notificationsFailed,
        ]);
        return [
            'rules' => count($rules),
            'actions' => $actions,
            'notifications_sent' => $notificationsSent,
            'notifications_accepted' => $notificationsSent,
            'notifications_failed' => $notificationsFailed,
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
