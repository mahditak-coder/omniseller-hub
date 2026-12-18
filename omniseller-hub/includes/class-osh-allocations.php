<?php
/**
 * Per-channel stock shares. WooCommerce remains the physical source of truth.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Allocations
{
    public const TABLE = 'channel_allocations';

    /** Sellable physical stock for an item in the primary warehouse. */
    public static function physical(int $productId, int $variationId = 0): ?int
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT qty, reserved FROM ' . OSH_Plugin::table('inventory') . " WHERE product_id = %d AND variation_id = %d AND warehouse = 'main'",
            $productId,
            $variationId
        ));
        return $row ? max(0, (int) $row->qty - (int) $row->reserved) : null;
    }

    /** @return array{ok: bool, allocated?: int, error?: string} */
    public static function set(int $productId, int $variationId, string $channel, int $qty): array
    {
        global $wpdb;
        if ($qty < 0) {
            return ['ok' => false, 'error' => __('سهم کانال نمی‌تواند منفی باشد.', 'omniseller-hub')];
        }
        $table = OSH_Plugin::table(self::TABLE);
        $inventory = OSH_Plugin::table('inventory');
        return OSH_DB::transaction(static function () use ($wpdb, $productId, $variationId, $channel, $qty, $table, $inventory) {
            // One stock row serializes every allocation write for this item.
            $stock = $wpdb->get_row($wpdb->prepare("SELECT qty, reserved FROM {$inventory} WHERE product_id = %d AND variation_id = %d AND warehouse = 'main' FOR UPDATE", $productId, $variationId));
            if (!$stock) {
                throw new RuntimeException(esc_html__('موجودی این مورد هنوز همگام نشده است.', 'omniseller-hub'));
            }
            $product = $variationId ? wc_get_product($variationId) : wc_get_product($productId);
            if (!$product || ($variationId && (int) $product->get_parent_id() !== $productId)) {
                throw new RuntimeException(esc_html__('محصول یا Variation معتبر نیست.', 'omniseller-hub'));
            }
            if (!OSH_Connector_Registry::get($channel)) {
                throw new RuntimeException(esc_html__('کانال معتبر نیست.', 'omniseller-hub'));
            }
            $physical = max(0, (int) $stock->qty - (int) $stock->reserved);
            $others = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COALESCE(SUM(allocated), 0) FROM {$table} WHERE product_id = %d AND variation_id = %d AND channel_key <> %s",
                $productId,
                $variationId,
                $channel
            ));
            if ($qty + $others > $physical) {
                throw new RuntimeException(esc_html(sprintf(esc_html__('مجموع سهم‌ها (%d) از موجودی قابل فروش (%d) بیشتر می‌شود.', 'omniseller-hub'), $qty + $others, $physical)));
            }
            if ($wpdb->replace($table, [
                'product_id' => $productId,
                'variation_id' => $variationId,
                'channel_key' => $channel,
                'allocated' => $qty,
                'updated_at' => current_time('mysql'),
            ], ['%d', '%d', '%s', '%d', '%s']) === false) {
                throw new RuntimeException(esc_html__('ثبت سهم کانال ناموفق بود.', 'omniseller-hub'));
            }
            OSH_Plugin::audit('allocation_set', 'product', $productId, ['variation' => $variationId, 'channel' => $channel, 'allocated' => $qty, 'physical' => $physical]);
            return ['allocated' => $qty];
        });
    }

    /**
     * Null means no allocation exists for the item (unrestricted, legacy
     * behaviour). An explicit zero blocks the channel.
     */
    public static function available(int $productId, int $variationId, string $channel): ?int
    {
        global $wpdb;
        $table = OSH_Plugin::table(self::TABLE);
        $configured = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE product_id = %d AND variation_id = %d", $productId, $variationId));
        if ($configured === 0) {
            return null;
        }
        $value = $wpdb->get_var($wpdb->prepare("SELECT allocated FROM {$table} WHERE product_id = %d AND variation_id = %d AND channel_key = %s", $productId, $variationId, $channel));
        return $value === null ? 0 : (int) $value;
    }

    public static function remove(int $id): bool
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table(self::TABLE) . ' WHERE id = %d', $id));
        if (!$row) {
            return false;
        }
        $deleted = $wpdb->delete(OSH_Plugin::table(self::TABLE), ['id' => $id], ['%d']) === 1;
        if ($deleted) {
            OSH_Plugin::audit('allocation_removed', 'product', (int) $row->product_id, ['variation' => (int) $row->variation_id, 'channel' => $row->channel_key, 'allocated' => (int) $row->allocated]);
        }
        return $deleted;
    }

    /** @return array<int, object> allocations joined with their physical row */
    public static function rows(int $limit = 50): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT a.*, i.qty, i.reserved FROM ' . OSH_Plugin::table(self::TABLE) . ' a LEFT JOIN ' . OSH_Plugin::table('inventory') . " i ON i.product_id = a.product_id AND i.variation_id = a.variation_id AND i.warehouse = 'main' ORDER BY a.updated_at DESC LIMIT %d",
            max(1, $limit)
        ));
    }

    /** Items where the sum of channel shares exceeds sellable stock (or stock is missing). */
    public static function conflicts(): array
    {
        global $wpdb;
        return $wpdb->get_results(
            'SELECT a.product_id, a.variation_id, SUM(a.allocated) allocated, MAX(i.qty) qty, MAX(i.reserved) reserved, COUNT(*) channels, MAX(i.product_id) has_stock
             FROM ' . OSH_Plugin::table(self::TABLE) . ' a
             LEFT JOIN ' . OSH_Plugin::table('inventory') . " i ON i.product_id = a.product_id AND i.variation_id = a.variation_id AND i.warehouse = 'main'
             GROUP BY a.product_id, a.variation_id
             HAVING allocated > GREATEST(0, COALESCE(MAX(i.qty), 0) - COALESCE(MAX(i.reserved), 0)) OR MAX(i.product_id) IS NULL"
        );
    }
}
