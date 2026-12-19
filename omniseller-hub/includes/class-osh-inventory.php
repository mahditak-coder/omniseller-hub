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
    /** WooCommerce owns physical stock for its primary warehouse. */
    public const PRIMARY_WAREHOUSE = 'main';
    private static array $adjusting = [];

    /** Woo callbacks may already be inside a checkout/refund transaction. */
    private static function transaction(callable $operation): array
    {
        return OSH_DB::transaction($operation);
    }

    private static function lockedRow(int $productId, int $variationId, string $warehouse): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('inventory') . ' WHERE product_id = %d AND variation_id = %d AND warehouse = %s FOR UPDATE', $productId, $variationId, $warehouse));
        if ($wpdb->last_error) {
            throw new RuntimeException(esc_html__('خواندن موجودی ناموفق بود.', 'omniseller-hub'));
        }
        return $row;
    }

    public static function available(int $qty, int $reserved): int
    {
        return max(0, $qty - $reserved);
    }

    /**
     * Reserves stock for an order line inside a DB transaction.
     * Set the desired hold for (order, product, variation, warehouse).
     *
     * @return array{ok: bool, idempotent?: bool, reserved?: int, error?: string}
     */
    public static function reserve(int $productId, int $qty, int $orderId, int $variationId = 0, string $warehouse = 'main'): array
    {
        global $wpdb;
        if ($qty < 1 || $orderId < 1 || $productId < 1 || $variationId < 0 || !preg_match('/^[a-z0-9_-]{1,64}$/D', $warehouse)) {
            return ['ok' => false, 'error' => __('اطلاعات رزرو نامعتبر است.', 'omniseller-hub')];
        }
        $inventory = OSH_Plugin::table('inventory');
        $reservations = OSH_Plugin::table('reservations');

        return self::transaction(static function () use ($wpdb, $reservations, $inventory, $orderId, $productId, $variationId, $warehouse, $qty) {
            $existing = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$reservations} WHERE order_id = %d AND product_id = %d AND variation_id = %d AND warehouse = %s FOR UPDATE",
                $orderId,
                $productId,
                $variationId,
                $warehouse
            ));
            if ($wpdb->last_error) {
                throw new RuntimeException(esc_html__('خواندن رزرو ناموفق بود.', 'omniseller-hub'));
            }
            $prior = $existing && $existing->status === 'reserved' ? (int) $existing->qty : 0;
            $row = self::lockedRow($productId, $variationId, $warehouse);
            if (!$row || (int) $row->reserved < $prior) {
                throw new RuntimeException(esc_html__('موجودی این محصول همگام نشده است', 'omniseller-hub'));
            }
            if ($prior === $qty) {
                return ['idempotent' => true, 'reserved' => $qty];
            }
            $available = self::available((int) $row->qty, (int) $row->reserved);
            if ($available < $qty - $prior) {
                throw new RuntimeException(esc_html__('موجودی کافی نیست: ', 'omniseller-hub') . esc_html((string) $available));
            }
            $updated = $wpdb->update(
                $inventory,
                ['reserved' => (int) $row->reserved + $qty - $prior, 'updated_at' => current_time('mysql')],
                ['id' => (int) $row->id],
                ['%d', '%s'],
                ['%d']
            );
            if ($updated === false) {
                throw new RuntimeException(esc_html__('به‌روزرسانی موجودی ناموفق بود', 'omniseller-hub'));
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
                throw new RuntimeException(esc_html__('ثبت رزرو ناموفق بود', 'omniseller-hub'));
            }
            self::ledger($productId, $variationId, $warehouse, 'reserve', $row->qty, $row->qty, $row->reserved, $row->reserved + $qty - $prior, $orderId);
            return ['idempotent' => false, 'reserved' => $qty];
        });
    }

    /** Releases every reservation of an order (cancel/refund/failure). */
    public static function release(int $orderId, ?string $warehouse = null, ?int $productId = null, ?int $variationId = null): array
    {
        global $wpdb;
        $inventory = OSH_Plugin::table('inventory');
        $reservations = OSH_Plugin::table('reservations');

        return self::transaction(static function () use ($wpdb, $reservations, $inventory, $orderId, $warehouse, $productId, $variationId) {
            $where = "order_id = %d AND status = 'reserved'";
            $args = [$orderId];
            if ($warehouse !== null) { $where .= ' AND warehouse = %s'; $args[] = $warehouse; }
            if ($productId !== null) { $where .= ' AND product_id = %d'; $args[] = $productId; }
            if ($variationId !== null) { $where .= ' AND variation_id = %d'; $args[] = $variationId; }
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$reservations} WHERE {$where} FOR UPDATE", ...$args));
            if ($wpdb->last_error) {
                throw new RuntimeException(esc_html__('خواندن رزروها ناموفق بود.', 'omniseller-hub'));
            }
            $released = 0;
            foreach ($rows as $row) {
                $stock = self::lockedRow($row->product_id, $row->variation_id, $row->warehouse);
                if (!$stock || $stock->reserved < $row->qty || $row->qty < 1) {
                    throw new RuntimeException(esc_html__('مغایرت رزرو و موجودی انبار؛ آزادسازی متوقف شد.', 'omniseller-hub'));
                }
                $remaining = $stock->reserved - $row->qty;
                if ($wpdb->update($inventory, ['reserved' => $remaining, 'updated_at' => current_time('mysql')], ['id' => $stock->id], ['%d', '%s'], ['%d']) !== 1 ||
                    $wpdb->update($reservations, ['status' => 'released'], ['id' => (int) $row->id], ['%s'], ['%d']) !== 1) {
                    throw new RuntimeException(esc_html__('آزادسازی رزرو ناموفق بود', 'omniseller-hub'));
                }
                self::ledger($row->product_id, $row->variation_id, $row->warehouse, 'release', $stock->qty, $stock->qty, $stock->reserved, $remaining, $orderId);
                $released++;
            }
            return ['released' => $released];
        });
    }

    /**
     * Releases up to the refunded quantity of each order line across warehouses.
     *
     * @param array<int, array{product_id:int, variation_id?:int, qty:int}> $lines
     * @return array{ok: bool, released?: int, unmatched?: int, error?: string}
     */
    public static function releaseItems(int $orderId, array $lines): array
    {
        global $wpdb;
        if ($orderId < 1) {
            return ['ok' => false, 'error' => __('شناسه سفارش نامعتبر است.', 'omniseller-hub')];
        }
        $inventory = OSH_Plugin::table('inventory');
        $reservations = OSH_Plugin::table('reservations');
        return self::transaction(static function () use ($wpdb, $inventory, $reservations, $orderId, $lines) {
            $released = 0;
            $unmatched = 0;
            foreach ($lines as $line) {
                $productId = (int) ($line['product_id'] ?? 0);
                $variationId = (int) ($line['variation_id'] ?? 0);
                $wanted = max(0, (int) ($line['qty'] ?? 0));
                if ($productId < 1 || $wanted < 1) {
                    continue;
                }
                $holds = $wpdb->get_results($wpdb->prepare(
                    "SELECT * FROM {$reservations} WHERE order_id = %d AND product_id = %d AND variation_id = %d AND status = 'reserved' ORDER BY id FOR UPDATE",
                    $orderId,
                    $productId,
                    $variationId
                ));
                if ($wpdb->last_error) {
                    throw new RuntimeException(esc_html__('خواندن رزرو سفارش ناموفق بود.', 'omniseller-hub'));
                }
                foreach ($holds as $holdRow) {
                    if ($wanted < 1) {
                        break;
                    }
                    $hold = (int) $holdRow->qty;
                    $take = min($wanted, $hold);
                    if ($take < 1) {
                        continue;
                    }
                    $stock = self::lockedRow($productId, $variationId, (string) $holdRow->warehouse);
                    if (!$stock || (int) $stock->reserved < $take) {
                        throw new RuntimeException(esc_html__('مغایرت رزرو و موجودی انبار.', 'omniseller-hub'));
                    }
                    $remaining = (int) $stock->reserved - $take;
                    if ($wpdb->update($inventory, ['reserved' => $remaining, 'updated_at' => current_time('mysql')], ['id' => (int) $stock->id], ['%d', '%s'], ['%d']) !== 1) {
                        throw new RuntimeException(esc_html__('به‌روزرسانی رزرو ناموفق بود.', 'omniseller-hub'));
                    }
                    $update = $take === $hold
                        ? $wpdb->update($reservations, ['status' => 'released'], ['id' => (int) $holdRow->id], ['%s'], ['%d'])
                        : $wpdb->update($reservations, ['qty' => $hold - $take], ['id' => (int) $holdRow->id], ['%d'], ['%d']);
                    if ($update !== 1) {
                        throw new RuntimeException(esc_html__('ثبت آزادسازی رزرو ناموفق بود.', 'omniseller-hub'));
                    }
                    self::ledger($productId, $variationId, (string) $holdRow->warehouse, 'release', (int) $stock->qty, (int) $stock->qty, (int) $stock->reserved, $remaining, $orderId, __('آزادسازی بازپرداخت', 'omniseller-hub'));
                    $wanted -= $take;
                    $released += $take;
                }
                $unmatched += $wanted;
            }
            return ['released' => $released, 'unmatched' => $unmatched];
        });
    }

    /** Re-aligns one product/variation's main row with WooCommerce. */
    public static function reconcileItem(int $productId, int $variationId = 0): array
    {
        $product = wc_get_product($variationId ?: $productId);
        if (!self::ownsStock($product)) {
            return ['ok' => false, 'error' => __('این مورد مدیریت موجودی مستقل ووکامرس ندارد.', 'omniseller-hub')];
        }
        return self::mirror($product, 'repair');
    }


    /** Appends a movement; call inside the same transaction as the inventory row update. */
    private static function ledger(int $productId, int $variationId, string $warehouse, string $event, int $qtyBefore, int $qtyAfter, int $reservedBefore, int $reservedAfter, int $orderId = 0, string $reason = ''): void
    {
        global $wpdb;
        if ($wpdb->insert(OSH_Plugin::table('stock_ledger'), [
            'product_id' => $productId, 'variation_id' => $variationId, 'warehouse' => $warehouse,
            'event' => $event, 'qty_before' => $qtyBefore, 'qty_after' => $qtyAfter,
            'reserved_before' => $reservedBefore, 'reserved_after' => $reservedAfter,
            'order_id' => $orderId, 'user_id' => get_current_user_id(),
            'reason' => function_exists('mb_substr') ? mb_substr($reason, 0, 190) : substr($reason, 0, 190),
            'created_at' => current_time('mysql'),
        ], ['%d','%d','%s','%s','%d','%d','%d','%d','%d','%d','%s','%s']) === false) {
            throw new RuntimeException(esc_html__('ثبت گردش موجودی ناموفق بود', 'omniseller-hub'));
        }
    }

    /** Synchronize stock changes made through WooCommerce CRUD. */
    public static function stockChanged($product): void
    {
        if (!self::ownsStock($product) || isset(self::$adjusting[$product->get_id()])) {
            return;
        }
        $result = self::mirror($product, 'woo_stock_sync');
        if (!$result['ok']) {
            OSH_Plugin::audit('stock_sync_failed', 'product', $product->get_id(), $result);
        }
    }

    public static function ownsStock($product): bool
    {
        return $product instanceof WC_Product && $product->managing_stock() && (int) $product->get_stock_managed_by_id() === $product->get_id();
    }

    /** Lock the default Woo product store for reads; all writes go through Woo. */
    private static function lockedQty(int $id): int
    {
        global $wpdb;
        $values = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock' FOR UPDATE", $id));
        if (count($values) !== 1 || !is_numeric($values[0]) || (int) $values[0] != $values[0] || abs((int) $values[0]) > 2147483647) {
            throw new RuntimeException(esc_html__('موجودی عدد صحیح و یکتای ووکامرس پیدا نشد.', 'omniseller-hub'));
        }
        return (int) $values[0];
    }

    private static function mirror($product, string $event): array
    {
        return self::transaction(static function () use ($product, $event) {
            $id = $product->get_id();
            $variationId = $product->is_type('variation') ? $id : 0;
            $productId = $variationId ? $product->get_parent_id() : $id;
            $qty = self::lockedQty($id);
            $row = self::lockedRow($productId, $variationId, 'main');
            $old = self::writeStock($row, $productId, $variationId, 'main', $qty, $event);
            return ['old' => $old, 'new' => $qty];
        });
    }

    private static function writeStock(?object $row, int $productId, int $variationId, string $warehouse, int $qty, string $event, string $reason = ''): int
    {
        global $wpdb;
        $table = OSH_Plugin::table('inventory');
        if ($row && (int) $row->qty === $qty && in_array($event, ['sync', 'woo_stock_sync'], true)) {
            return (int) $row->qty;
        }
        $oldQty = (int) ($row->qty ?? 0);
        $reserved = (int) ($row->reserved ?? 0);
        if (!$row) {
            if ($wpdb->insert($table, ['product_id' => $productId, 'variation_id' => $variationId, 'warehouse' => $warehouse, 'qty' => $qty, 'reserved' => 0, 'updated_at' => current_time('mysql')], ['%d', '%d', '%s', '%d', '%d', '%s']) === false) {
                throw new RuntimeException(esc_html__('ثبت موجودی ناموفق بود', 'omniseller-hub'));
            }
        } elseif ($wpdb->update($table, ['qty' => $qty, 'updated_at' => current_time('mysql')], ['id' => (int) $row->id], ['%d', '%s'], ['%d']) === false) {
            throw new RuntimeException(esc_html__('به‌روزرسانی موجودی ناموفق بود', 'omniseller-hub'));
        }
        self::ledger($productId, $variationId, $warehouse, $row ? $event : 'opening', $oldQty, $qty, $reserved, $reserved, 0, $reason);
        return $oldQty;
    }

    /** Count reconciled owners, never duplicate stock inherited from a parent. */
    public static function syncProduct($product, string $warehouse = 'main', int &$errors = 0): int
    {
        if (!$product || $warehouse !== self::PRIMARY_WAREHOUSE) {
            $errors++;
            return 0;
        }
        $rows = 0;
        if (self::ownsStock($product)) {
            $result = self::mirror($product, 'sync');
            if ($result['ok']) {
                $rows++;
            } else {
                $errors++;
                OSH_Plugin::audit('stock_sync_failed', 'product', $product->get_id(), $result);
            }
        }
        if ($product->is_type('variable')) {
            foreach ($product->get_children() as $variationId) {
                $rows += self::syncProduct(wc_get_product($variationId), $warehouse, $errors);
            }
        }
        return $rows;
    }

    /**
     * Batched sync that never loads the whole catalog into memory.
     *
     * @return array{products:int, rows:int, pages:int, errors:int}
     */
    public static function syncAll(int $batchSize = 100, string $warehouse = 'main'): array
    {
        $batchSize = max(1, min(500, $batchSize));
        $page = 1;
        $products = 0;
        $rows = 0;
        $pages = 0;
        $errors = 0;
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
                $rows += self::syncProduct($product, $warehouse, $errors);
            }
            if ($page >= $pages) {
                break;
            }
            $page++;
        }
        return ['products' => $products, 'rows' => $rows, 'pages' => min(1000, $page), 'errors' => $errors + (int) ($pages > 1000)];
    }

    /**
     * Adds (or removes) stock for one product/variation in one warehouse,
     * inside a transaction with a row lock. Never drops below zero.
     *
     * @return array{ok: bool, old?: int, new?: int, error?: string}
     */
    public static function adjustStock(int $productId, int $variationId, string $warehouse, int $delta, string $reason = ''): array
    {
        if ($productId < 1 || $variationId < 0 || !$delta || abs($delta) > 2147483647 || !preg_match('/^[a-z0-9_-]{1,64}$/D', $warehouse)) {
            return ['ok' => false, 'error' => __('شناسه محصول، انبار یا تعداد معتبر نیست.', 'omniseller-hub')];
        }
        if ($warehouse === self::PRIMARY_WAREHOUSE) {
            return ['ok' => false, 'error' => __('موجودی انبار اصلی از ووکامرس پیروی می‌کند؛ از موجودی محصول در ووکامرس استفاده کنید.', 'omniseller-hub')];
        }
        return self::transaction(static function () use ($productId, $variationId, $warehouse, $delta, $reason) {
            $row = self::lockedRow($productId, $variationId, $warehouse);
            $old = (int) ($row->qty ?? 0);
            $reserved = (int) ($row->reserved ?? 0);
            $new = max(0, $old + $delta);
            if ($new === $old) {
                throw new RuntimeException(esc_html__('تغییر موجودی اثری ندارد.', 'omniseller-hub'));
            }
            if ($new < $reserved) {
                throw new RuntimeException(esc_html__('موجودی جدید از تعداد رزروشده کمتر است.', 'omniseller-hub'));
            }
            self::writeStock($row, $productId, $variationId, $warehouse, $new, 'adjust', $reason);
            return ['old' => $old, 'new' => $new];
        });
    }

    /** Main warehouse changes use Woo's canonical stock API under a row lock. */
    public static function adjustWooStock(int $productId, int $variationId, int $delta, string $reason = ''): array
    {
        $id = $variationId ?: $productId;
        $product = wc_get_product($id);
        if (!self::ownsStock($product) || !$delta || abs($delta) > 2147483647) {
            return ['ok' => false, 'error' => __('این محصول یا تنوع، مدیریت موجودی مستقل ووکامرس ندارد.', 'omniseller-hub')];
        }
        return self::transaction(static function () use ($product, $id, $productId, $variationId, $delta, $reason) {
            $old = self::lockedQty($id);
            $new = max(0, $old + $delta);
            if ($new === $old) {
                throw new RuntimeException(esc_html__('تغییر موجودی اثری ندارد.', 'omniseller-hub'));
            }
            self::$adjusting[$id] = true;
            try {
                $result = wc_update_product_stock($product, $new, 'set', true);
                if ((int) $result !== $new) {
                    throw new RuntimeException(esc_html__('ذخیره موجودی در ووکامرس ناموفق بود.', 'omniseller-hub'));
                }
                $product->save();
            } finally {
                unset(self::$adjusting[$id]);
            }
            $parent = $variationId ? $product->get_parent_id() : $productId;
            self::writeStock(self::lockedRow($parent, $variationId, self::PRIMARY_WAREHOUSE), $parent, $variationId, self::PRIMARY_WAREHOUSE, $new, 'adjust', $reason);
            return ['old' => $old, 'new' => $new];
        });
    }

    /**
     * Repairs only divergent rows: Woo stays authoritative for main stock and
     * reservation counters must equal the sum of active holds.
     *
     * @return array{products:int, qty_fixed:int, reserved_fixed:int, errors:int}
     */
    public static function reconcile(): array
    {
        global $wpdb;
        $report = ['products' => 0, 'qty_fixed' => 0, 'reserved_fixed' => 0, 'errors' => 0];
        if (!function_exists('wc_get_product')) {
            return $report;
        }
        $pageSize = (int) apply_filters('osh_reconcile_page_size', 200);
        $pageSize = max(1, min(1000, $pageSize));
        $lastId = 0;
        do {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_stock' AND post_id > %d ORDER BY post_id LIMIT %d",
                $lastId,
                $pageSize
            ));
            foreach ($ids as $id) {
                $lastId = (int) $id;
                $product = wc_get_product($lastId);
                if (!self::ownsStock($product)) {
                    continue;
                }
                $report['products']++;
                $result = self::mirror($product, 'repair');
                if (empty($result['ok'])) {
                    $report['errors']++;
                } elseif ($result['old'] !== $result['new']) {
                    $report['qty_fixed']++;
                }
            }
        } while (count($ids) === $pageSize);

        $inventory = OSH_Plugin::table('inventory');
        $reservations = OSH_Plugin::table('reservations');
        $lastCandidate = 0;
        do {
            $candidates = $wpdb->get_results($wpdb->prepare(
                "SELECT i.id, i.product_id, i.variation_id, i.warehouse
                 FROM {$inventory} i
                 LEFT JOIN (SELECT product_id, variation_id, warehouse, SUM(qty) qty FROM {$reservations} WHERE status = 'reserved' GROUP BY product_id, variation_id, warehouse) r
                   ON r.product_id = i.product_id AND r.variation_id = i.variation_id AND r.warehouse = i.warehouse
                 WHERE i.id > %d AND i.reserved <> COALESCE(r.qty, 0)
                 ORDER BY i.id LIMIT %d",
                $lastCandidate,
                $pageSize
            )) ?: [];
            if (!$candidates) {
                break;
            }
            $lastCandidate = (int) end($candidates)->id;
            $fixed = self::transaction(static function () use ($wpdb, $inventory, $reservations, $candidates) {
                $fixed = 0;
                foreach ($candidates as $candidate) {
                    // Same lock order as reserve(): holds first, then the stock row.
                    $holds = $wpdb->get_results($wpdb->prepare(
                        "SELECT qty FROM {$reservations} WHERE product_id = %d AND variation_id = %d AND warehouse = %s AND status = 'reserved' FOR UPDATE",
                        $candidate->product_id, $candidate->variation_id, $candidate->warehouse
                    ));
                    if ($wpdb->last_error) {
                        throw new RuntimeException(esc_html__('خواندن رزروها ناموفق بود.', 'omniseller-hub'));
                    }
                    $actual = array_sum(array_map('intval', wp_list_pluck($holds, 'qty')));
                    $stock = self::lockedRow((int) $candidate->product_id, (int) $candidate->variation_id, (string) $candidate->warehouse);
                    if (!$stock || (int) $stock->reserved === $actual) {
                        continue;
                    }
                    if ($wpdb->update($inventory, ['reserved' => $actual, 'updated_at' => current_time('mysql')], ['id' => (int) $stock->id], ['%d', '%s'], ['%d']) !== 1) {
                        throw new RuntimeException(esc_html__('اصلاح شمارنده رزرو ناموفق بود.', 'omniseller-hub'));
                    }
                    self::ledger((int) $stock->product_id, (int) $stock->variation_id, (string) $stock->warehouse, 'repair', (int) $stock->qty, (int) $stock->qty, (int) $stock->reserved, $actual);
                    $fixed++;
                }
                return ['fixed' => $fixed];
            });
            if (empty($fixed['ok'])) {
                $report['errors']++;
            } else {
                $report['reserved_fixed'] += $fixed['fixed'];
            }
        } while (count($candidates) === $pageSize);
        return $report;
    }
}
