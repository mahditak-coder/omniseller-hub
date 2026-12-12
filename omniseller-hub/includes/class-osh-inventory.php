<?php
/**
 * Central inventory with transactional reservations and idempotency.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Inventory
{
    /**
     * Reserves stock for an order inside a DB transaction.
     * Calling it twice for the same order/product is idempotent.
     *
     * @return array{ok: bool, idempotent?: bool, reserved?: int, error?: string}
     */
    public static function reserve(int $productId, int $qty, int $orderId): array
    {
        global $wpdb;
        $qty = max(1, $qty);
        $inventory = OSH_Plugin::table('inventory');
        $reservations = OSH_Plugin::table('reservations');

        $wpdb->query('START TRANSACTION');
        try {
            $existing = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$reservations} WHERE order_id = %d AND product_id = %d FOR UPDATE",
                $orderId,
                $productId
            ));
            if ($existing) {
                $wpdb->query('COMMIT');
                return ['ok' => true, 'idempotent' => true, 'reserved' => (int) $existing->qty];
            }

            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main' FOR UPDATE",
                $productId
            ));
            if (!$row) {
                throw new RuntimeException('موجودی این محصول همگام نشده است');
            }
            $available = (int) $row->qty - (int) $row->reserved;
            if ($available < $qty) {
                throw new RuntimeException('موجودی کافی نیست: ' . $available);
            }
            $updated = $wpdb->update(
                $inventory,
                ['reserved' => (int) $row->reserved + $qty, 'updated_at' => current_time('mysql')],
                ['id' => (int) $row->id],
                ['%d', '%s'],
                ['%d']
            );
            if ($updated === false) {
                throw new RuntimeException('به‌روزرسانی موجودی ناموفق بود');
            }
            $inserted = $wpdb->insert($reservations, [
                'order_id' => $orderId,
                'product_id' => $productId,
                'qty' => $qty,
                'status' => 'reserved',
                'created_at' => current_time('mysql')
            ], ['%d', '%d', '%d', '%s', '%s']);
            if ($inserted === false) {
                throw new RuntimeException('ثبت رزرو ناموفق بود');
            }
            $wpdb->query('COMMIT');
            return ['ok' => true, 'idempotent' => false, 'reserved' => $qty];
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            return ['ok' => false, 'error' => $error->getMessage()];
        }
    }

    /** Releases every reservation of an order (e.g. on cancel/refund). */
    public static function release(int $orderId): array
    {
        global $wpdb;
        $inventory = OSH_Plugin::table('inventory');
        $reservations = OSH_Plugin::table('reservations');

        $wpdb->query('START TRANSACTION');
        try {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$reservations} WHERE order_id = %d AND status = 'reserved' FOR UPDATE",
                $orderId
            ));
            $released = 0;
            foreach ($rows as $row) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$inventory} SET reserved = GREATEST(0, reserved - %d), updated_at = %s WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'",
                    (int) $row->qty,
                    current_time('mysql'),
                    (int) $row->product_id
                ));
                $wpdb->update($reservations, ['status' => 'released'], ['id' => (int) $row->id], ['%s'], ['%d']);
                $released++;
            }
            $wpdb->query('COMMIT');
            return ['ok' => true, 'released' => $released];
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            return ['ok' => false, 'error' => $error->getMessage()];
        }
    }
}
