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
                    $details[] = ['rule' => (int) $rule->id, 'product' => $product->get_id(), 'stock' => $stock];
                    OSH_Plugin::audit('automation_notify', 'product', $product->get_id(), ['rule' => (int) $rule->id, 'stock' => $stock]);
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
        OSH_Plugin::audit('automation_run', 'rule', 0, ['rules' => count($rules), 'actions' => $actions]);
        return ['rules' => count($rules), 'actions' => $actions, 'details' => $details];
    }

    /** Available channels for a rule target. */
    public static function channels(): array
    {
        global $wpdb;
        return $wpdb->get_results('SELECT channel_key, label FROM ' . OSH_Plugin::table('channels') . ' ORDER BY id');
    }
}
