<?php
/**
 * Central inventory: transactional reservations, idempotency and safe sync.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Inventory
{
    public static function available(int $qty, int $reserved): int
    {
        return max(0, $qty - $reserved);
    }

    /**
     * Reserves stock for an order line inside a DB transaction.
     * Idempotent per (order, product, variation).
     *
     * @return array{ok: bool, idempotent?: bool, reserved?: int, error?: string}
     */
    public static function reserve(int $productId, int $qty, int $orderId, int $variationId = 0, string $warehouse = 'main'): array
    {
        global $wpdb;
        $qty = max(1, $qty);
        $inventory = OSH_Plugin::table('inventory');
        $reservations = OSH_Plugin::table('reservations');

        $wpdb->query('START TRANSACTION');
        try {
            $existing = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$reservations} WHERE order_id = %d AND product_id = %d AND variation_id = %d FOR UPDATE",
                $orderId,
                $productId,
                $variationId
            ));
            if ($existing && $existing->status === 'reserved') {
                $wpdb->query('COMMIT');
                return ['ok' => true, 'idempotent' => true, 'reserved' => (int) $existing->qty];
            }

            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$inventory} WHERE product_id = %d AND variation_id = %d AND warehouse = %s FOR UPDATE",
                $productId,
                $variationId,
                $warehouse
            ));
            if (!$row) {
                throw new RuntimeException('موجودی این محصول همگام نشده است');
            }
            $available = self::available((int) $row->qty, (int) $row->reserved);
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
            if ($existing) {
                // a released reservation can be reserved again for the same order
                $saved = $wpdb->update(
                    $reservations,
                    ['status' => 'reserved', 'qty' => $qty, 'warehouse' => $warehouse],
                    ['id' => (int) $existing->id],
                    ['%s', '%d', '%s'],
                    ['%d']
                );
            } else {
                $saved = $wpdb->insert($reservations, [
                    'order_id' => $orderId,
                    'product_id' => $productId,
                    'variation_id' => $variationId,
                    'warehouse' => $warehouse,
                    'qty' => $qty,
                    'status' => 'reserved',
                    'created_at' => current_time('mysql')
                ], ['%d', '%d', '%d', '%s', '%d', '%s', '%s']);
            }
            if ($saved === false) {
                throw new RuntimeException('ثبت رزرو ناموفق بود');
            }
            $wpdb->query('COMMIT');
            return ['ok' => true, 'idempotent' => false, 'reserved' => $qty];
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            return ['ok' => false, 'error' => $error->getMessage()];
        }
    }

    /** Releases every reservation of an order (cancel/refund/failure). */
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
                    "UPDATE {$inventory} SET reserved = GREATEST(0, reserved - %d), updated_at = %s WHERE product_id = %d AND variation_id = %d AND warehouse = %s",
                    (int) $row->qty,
                    current_time('mysql'),
                    (int) $row->product_id,
                    (int) $row->variation_id,
                    $row->warehouse ?: 'main'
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

    /**
     * Upserts a stock row WITHOUT touching the reserved column.
     * This is the fix for reservations being zeroed during sync.
     */
    private static function upsert(int $productId, int $variationId, int $qty, string $warehouse = 'main'): void
    {
        global $wpdb;
        $table = OSH_Plugin::table('inventory');
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (product_id, variation_id, warehouse, qty, reserved, updated_at)
             VALUES (%d, %d, %s, %d, 0, %s)
             ON DUPLICATE KEY UPDATE qty = VALUES(qty), updated_at = VALUES(updated_at)",
            $productId,
            $variationId,
            $warehouse,
            $qty,
            current_time('mysql')
        ));
    }

    /** Syncs one product (and every variation independently). Returns rows written. */
    public static function syncProduct($product, string $warehouse = 'main'): int
    {
        if (!$product) {
            return 0;
        }
        // A variable parent normally does not manage stock itself: its
        // variations do, and each one is synced independently.
        if ($product->is_type('variable')) {
            $rows = 0;
            foreach ($product->get_children() as $variationId) {
                $variation = wc_get_product($variationId);
                if (!$variation || !$variation->managing_stock()) {
                    continue;
                }
                self::upsert($product->get_id(), (int) $variationId, (int) $variation->get_stock_quantity(), $warehouse);
                $rows++;
            }
            return $rows;
        }
        if (!$product->managing_stock()) {
            return 0;
        }
        self::upsert($product->get_id(), 0, (int) $product->get_stock_quantity(), $warehouse);
        return 1;
    }

    /**
     * Batched sync that never loads the whole catalog into memory.
     *
     * @return array{products:int, rows:int, pages:int}
     */
    public static function syncAll(int $batchSize = 100, string $warehouse = 'main'): array
    {
        $batchSize = max(1, min(500, $batchSize));
        $page = 1;
        $products = 0;
        $rows = 0;
        $pages = 0;
        while ($page <= 1000) {
            $result = wc_get_products([
                'limit' => $batchSize,
                'page' => $page,
                'return' => 'objects',
                'paginate' => true,
                'status' => 'publish'
            ]);
            $pages = (int) ($result->max_num_pages ?? 1);
            foreach ($result->products as $product) {
                $products++;
                $rows += self::syncProduct($product, $warehouse);
            }
            if ($page >= $pages) {
                break;
            }
            $page++;
        }
        return ['products' => $products, 'rows' => $rows, 'pages' => $page];
    }

    /**
     * Adds (or removes) stock for one product/variation in one warehouse,
     * inside a transaction with a row lock. Never drops below zero.
     *
     * @return array{ok: bool, old?: int, new?: int, error?: string}
     */
    public static function adjustStock(int $productId, int $variationId, string $warehouse, int $delta): array
    {
        global $wpdb;
        $warehouse = $warehouse !== '' ? $warehouse : 'main';
        $table = OSH_Plugin::table('inventory');

        $wpdb->query('START TRANSACTION');
        try {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$table} WHERE product_id = %d AND variation_id = %d AND warehouse = %s FOR UPDATE",
                $productId,
                $variationId,
                $warehouse
            ));
            if ($row) {
                $old = (int) $row->qty;
                $new = max(0, $old + $delta);
                $updated = $wpdb->update(
                    $table,
                    ['qty' => $new, 'updated_at' => current_time('mysql')],
                    ['id' => (int) $row->id],
                    ['%d', '%s'],
                    ['%d']
                );
                if ($updated === false) {
                    throw new RuntimeException('به‌روزرسانی موجودی ناموفق بود');
                }
            } else {
                $old = 0;
                $new = max(0, $delta);
                $inserted = $wpdb->insert($table, [
                    'product_id' => $productId,
                    'variation_id' => $variationId,
                    'warehouse' => $warehouse,
                    'qty' => $new,
                    'reserved' => 0,
                    'updated_at' => current_time('mysql')
                ], ['%d', '%d', '%s', '%d', '%d', '%s']);
                if ($inserted === false) {
                    throw new RuntimeException('ثبت ردیف موجودی ناموفق بود');
                }
            }
            $wpdb->query('COMMIT');
            return ['ok' => true, 'old' => $old, 'new' => $new];
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            return ['ok' => false, 'error' => $error->getMessage()];
        }
    }
}
