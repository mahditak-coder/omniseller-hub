<?php
/** Inventory retirement: main-only operations, retired allocations, historical rows preserved. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$inventory = OSH_Plugin::table('inventory');
$reservations = OSH_Plugin::table('reservations');
$allocations = OSH_Plugin::table('channel_allocations');
$prices = OSH_Plugin::table('channel_prices');
$ledger = OSH_Plugin::table('stock_ledger');
$product = osh_make_product(['stock' => 10, 'regular_price' => 100000]);
$pid = $product->get_id();
$legacy = 'legacy_wh';
$orderId = 991000001;
$maxLedgerId = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$ledger}");
$oldGet = $_GET;

try {
    // 1. Retired allocation code and handlers are gone from the runtime.
    osh_check('allocation runtime class is retired', !class_exists('OSH_Allocations'));
    osh_check('allocation admin handlers are unregistered', !has_action('admin_post_osh_set_allocation') && !has_action('admin_post_osh_delete_allocation'));
    $runtime = (string) file_get_contents(OSH_DIR . 'omniseller-hub.php');
    foreach (glob(OSH_DIR . 'includes/*.php') ?: [] as $sourceFile) {
        $runtime .= "\n" . (string) file_get_contents($sourceFile);
    }
    osh_check('runtime has no allocation class calls or form actions', !str_contains($runtime, 'OSH_Allocations') && !str_contains($runtime, 'osh_set_allocation') && !str_contains($runtime, 'osh_delete_allocation'));
    osh_check('secondary warehouse adjustment API is retired', !method_exists('OSH_Inventory', 'adjustStock'));

    // 2. Historical allocation rows stay in the database but no longer gate publishing.
    $wpdb->replace($prices, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 90000, 'rule_id' => 0, 'updated_at' => current_time('mysql')]);
    $wpdb->replace($allocations, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'telegram', 'allocated' => 0, 'updated_at' => current_time('mysql')]);
    $legacyAllocation = (int) $wpdb->get_var($wpdb->prepare("SELECT allocated FROM {$allocations} WHERE product_id = %d AND variation_id = 0 AND channel_key = 'telegram'", $pid));
    $publish = OSH_Plugin::canPublish($pid, 'telegram');
    osh_check('zero historical allocation no longer blocks publishing', !empty($publish['ok']), $publish);
    $readiness = OSH_Plugin::readiness($pid, 'telegram');
    osh_check('readiness has no allocation or share labels', !preg_match('/سهم|تخصیص/u', implode(' ', array_column($readiness, 'label'))), $readiness);

    // 3. New reservations only target main; legacy secondary holds can still be released without deletion.
    $hold = OSH_Inventory::reserve($pid, 3, $orderId);
    $mainHold = $wpdb->get_row($wpdb->prepare("SELECT qty, status, warehouse FROM {$reservations} WHERE order_id = %d AND product_id = %d AND variation_id = 0", $orderId, $pid));
    $mainReserved = (int) $wpdb->get_var($wpdb->prepare("SELECT reserved FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'", $pid));
    osh_check('new reservation is stored in the central warehouse', !empty($hold['ok']) && $mainHold && $mainHold->warehouse === 'main' && (int) $mainHold->qty === 3 && $mainReserved === 3, [$hold, $mainHold, $mainReserved]);

    $wpdb->insert($inventory, ['product_id' => $pid, 'variation_id' => 0, 'warehouse' => $legacy, 'qty' => 5, 'reserved' => 2, 'updated_at' => current_time('mysql')]);
    $wpdb->insert($reservations, ['order_id' => $orderId, 'product_id' => $pid, 'variation_id' => 0, 'warehouse' => $legacy, 'qty' => 2, 'status' => 'reserved', 'created_at' => current_time('mysql')]);
    $released = OSH_Inventory::release($orderId);
    $legacyHold = $wpdb->get_row($wpdb->prepare("SELECT id, status FROM {$reservations} WHERE order_id = %d AND product_id = %d AND warehouse = %s", $orderId, $pid, $legacy));
    $legacyRow = $wpdb->get_row($wpdb->prepare("SELECT id, qty, reserved FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = %s", $pid, $legacy));
    $mainOpen = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$reservations} WHERE order_id = %d AND status = 'reserved'", $orderId));
    osh_check('release retires active main and legacy holds', !empty($released['ok']) && ($released['released'] ?? 0) === 2 && $mainOpen === 0, $released);
    osh_check('legacy inventory and reservation rows are preserved after release', $legacyHold && $legacyHold->status === 'released' && $legacyRow && (int) $legacyRow->qty === 5 && (int) $legacyRow->reserved === 0, [$legacyHold, $legacyRow]);

    // 4. Adjustment writes through WooCommerce to main and rejects non-main targets.
    $rejected = osh_post([OSH_Plugin::class, 'adjustInventory'], [
        'osh_nonce' => wp_create_nonce('osh_adjust_inventory'),
        'product_id' => (string) $pid,
        'variation_id' => '0',
        'warehouse' => $legacy,
        'delta' => '1',
        'reason' => 'retired test',
    ]);
    $legacyQty = (int) $wpdb->get_var($wpdb->prepare("SELECT qty FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = %s", $pid, $legacy));
    $wooQty = (int) wc_get_product($pid)->get_stock_quantity();
    osh_check('non-main adjustment is rejected and legacy row is untouched', ($rejected['type'] ?? '') === 'error' && $legacyQty === 5 && $wooQty === 10, [$rejected, $legacyQty, $wooQty]);

    $adjusted = osh_post([OSH_Plugin::class, 'adjustInventory'], [
        'osh_nonce' => wp_create_nonce('osh_adjust_inventory'),
        'product_id' => (string) $pid,
        'variation_id' => '0',
        'delta' => '2',
        'reason' => 'central restock',
    ]);
    $mainQty = (int) $wpdb->get_var($wpdb->prepare("SELECT qty FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'", $pid));
    $wooAfter = (int) wc_get_product($pid)->get_stock_quantity();
    $auditRow = $wpdb->get_row($wpdb->prepare('SELECT details FROM ' . OSH_Plugin::table('audit') . " WHERE action = 'inventory_adjusted' AND object_id = %d ORDER BY id DESC LIMIT 1", $pid));
    $auditData = $auditRow ? (json_decode((string) $auditRow->details, true) ?: []) : [];
    osh_check('central adjustment updates WooCommerce and the mirrored main row', ($adjusted['type'] ?? '') === 'success' && $wooAfter === 12 && $mainQty === 12 && ($auditData['warehouse'] ?? '') === 'main', [$adjusted, $wooAfter, $mainQty, $auditData]);
    osh_check('legacy secondary row survives a central adjustment unchanged', (int) $wpdb->get_var($wpdb->prepare("SELECT qty FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = %s", $pid, $legacy)) === 5);

    // 5. Admin inventory and sync pages no longer expose allocations or warehouse controls.
    $_GET = ['page' => 'osh-inventory', 'warehouse' => $legacy];
    ob_start();
    OSH_Plugin::pageInventory();
    $inventoryHtml = (string) ob_get_clean();
    $retiredLabels = ['سهم موجودی کانال‌ها', 'ثبت سهم کانال', 'فیلتر انبار', 'خلاصه انبارها', 'همه انبارها', 'name="warehouse"', 'osh_set_allocation', 'osh_delete_allocation'];
    $leaked = array_values(array_filter($retiredLabels, static fn (string $needle): bool => str_contains($inventoryHtml, $needle)));
    osh_check('inventory page renders central UI without retired controls', $inventoryHtml !== '' && str_contains($inventoryHtml, 'موجودی مرکزی') && str_contains($inventoryHtml, 'تعدیل موجودی مرکزی') && str_contains($inventoryHtml, 'گردش اخیر موجودی') && !str_contains($inventoryHtml, '<th>انبار</th>') && !str_contains($inventoryHtml, $legacy) && $leaked === [] && !str_contains($inventoryHtml, 'Fatal error') && !str_contains($inventoryHtml, 'Warning:'), $leaked);

    $_GET = ['page' => 'osh-sync'];
    ob_start();
    OSH_Plugin::pageSync();
    $syncHtml = (string) ob_get_clean();
    osh_check('sync center drops allocation and warehouse rows and renders cleanly', str_contains($syncHtml, 'مغایرت‌های داده') && !str_contains($syncHtml, 'تخصیص کانال') && !str_contains($syncHtml, 'سهم کانال') && !str_contains($syncHtml, '<th>انبار</th>') && !str_contains($syncHtml, 'هر انبار') && !str_contains($syncHtml, 'Fatal error') && !str_contains($syncHtml, 'Warning:'));
    osh_check('historical allocation row remains readable in storage', $legacyAllocation === 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$allocations} WHERE product_id = %d", $pid)) === 1);
} finally {
    $_GET = $oldGet;
    $wpdb->delete($reservations, ['order_id' => $orderId]);
    $wpdb->delete($reservations, ['product_id' => $pid]);
    $wpdb->delete($inventory, ['product_id' => $pid, 'warehouse' => $legacy]);
    $wpdb->delete($allocations, ['product_id' => $pid]);
    $wpdb->delete($prices, ['product_id' => $pid]);
    $wpdb->query($wpdb->prepare("DELETE FROM {$ledger} WHERE id > %d", $maxLedgerId));
    $wpdb->delete(OSH_Plugin::table('audit'), ['object_type' => 'product', 'object_id' => $pid]);
    $product->delete(true);
}
osh_summary();
