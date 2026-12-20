<?php
/** WooCommerce order lifecycle: paid reduction, cancel restore, partial refund holds, HPOS. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();

global $wpdb;
$simple = osh_make_product(['stock' => 10]);
$variable = osh_make_variable_product([5, 7]);
$variations = $variable->get_children();
$simpleId = $simple->get_id();
$variationId = (int) $variations[0];
$inventory = OSH_Plugin::table('inventory');
$reservations = OSH_Plugin::table('reservations');
$orderA = null;
$orderB = null;
try {
    $expectLegacy = getenv('OSH_EXPECT_LEGACY_ORDERS') === '1';
    osh_check($expectLegacy ? 'legacy order storage is active for the order suite' : 'HPOS is enabled for the order suite', $expectLegacy ? !osh_hpos_enabled() : osh_hpos_enabled(), $expectLegacy ? 'HPOS must be disabled for this run' : 'HPOS must be enabled for this test');

    $orderA = wc_create_order(['status' => 'pending']);
    $orderA->add_product(wc_get_product($simpleId), 2);
    $orderA->add_product(wc_get_product($variationId), 1);
    $orderA->calculate_totals();
    $orderA->save();
    $orderA->update_status('processing');
    osh_check('paid order reduces simple stock once', (int) wc_get_product($simpleId)->get_stock_quantity() === 8, wc_get_product($simpleId)->get_stock_quantity());
    osh_check('paid order reduces variation stock once', (int) wc_get_product($variationId)->get_stock_quantity() === 4, wc_get_product($variationId)->get_stock_quantity());
    $mainSimple = (int) $wpdb->get_var($wpdb->prepare("SELECT qty FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'", $simpleId));
    $mainVariation = (int) $wpdb->get_var($wpdb->prepare("SELECT qty FROM {$inventory} WHERE product_id = %d AND variation_id = %d AND warehouse = 'main'", $variable->get_id(), $variationId));
    osh_check('central rows mirror WooCommerce', $mainSimple === 8 && $mainVariation === 4, [$mainSimple, $mainVariation]);

    $orderA->update_status('cancelled');
    osh_check('cancel restores simple stock', (int) wc_get_product($simpleId)->get_stock_quantity() === 10, wc_get_product($simpleId)->get_stock_quantity());
    osh_check('cancel restores variation stock', (int) wc_get_product($variationId)->get_stock_quantity() === 5, wc_get_product($variationId)->get_stock_quantity());

    // Partial refunds release only the refunded hold quantity.
    osh_delete_order($orderA);
    $orderA = null;
    $orderB = wc_create_order(['status' => 'pending']);
    $orderB->add_product(wc_get_product($simpleId), 3);
    $orderB->calculate_totals();
    $orderB->save();
    $orderB->update_status('processing');
    $orderId = $orderB->get_id();
    // Seed a legacy secondary-warehouse hold to prove old rows remain releasable and preserved.
    $legacy = 'legacy_wh';
    $wpdb->insert($inventory, ['product_id' => $simpleId, 'variation_id' => 0, 'warehouse' => $legacy, 'qty' => 5, 'reserved' => 2, 'updated_at' => current_time('mysql')]);
    $wpdb->insert($reservations, ['order_id' => $orderId, 'product_id' => $simpleId, 'variation_id' => 0, 'warehouse' => $legacy, 'qty' => 2, 'status' => 'reserved', 'created_at' => current_time('mysql')]);
    $itemId = array_key_first($orderB->get_items());
    $refund = wc_create_refund(['order_id' => $orderId, 'amount' => 100000, 'line_items' => [$itemId => ['qty' => 1, 'refund_total' => 100000]], 'restock_items' => false]);
    osh_check('partial refund is created', $refund instanceof WC_Order_Refund, is_wp_error($refund) ? $refund->get_error_message() : $refund->get_id());
    $holdRow = $wpdb->get_row($wpdb->prepare("SELECT qty, status FROM {$reservations} WHERE order_id = %d AND product_id = %d AND warehouse = %s", $orderId, $simpleId, $legacy));
    $reserved = (int) $wpdb->get_var($wpdb->prepare("SELECT reserved FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = %s", $simpleId, $legacy));
    osh_check('partial refund releases one unit only', $holdRow && (int) $holdRow->qty === 1 && $reserved === 1, [$holdRow, $reserved]);
    $refund2 = wc_create_refund(['order_id' => $orderId, 'amount' => 100000, 'line_items' => [$itemId => ['qty' => 1, 'refund_total' => 100000]], 'restock_items' => false]);
    $holdRow = $wpdb->get_row($wpdb->prepare("SELECT qty, status FROM {$reservations} WHERE order_id = %d AND product_id = %d AND warehouse = %s", $orderId, $simpleId, $legacy));
    $reserved = (int) $wpdb->get_var($wpdb->prepare("SELECT reserved FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = %s", $simpleId, $legacy));
    osh_check('second refund releases the rest', $holdRow && $holdRow->status === 'released' && $reserved === 0, [$holdRow->status ?? null, $reserved]);
    osh_check('legacy secondary rows are preserved after refund release', (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$reservations} WHERE order_id = %d AND product_id = %d AND warehouse = %s", $orderId, $simpleId, $legacy)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = %s", $simpleId, $legacy)) === 1);

    // A main-warehouse hold that Woo already consumed is retired by reconciliation.
    $mainHold = OSH_Inventory::reserve($simpleId, 1, $orderId);
    osh_check('central hold created before reconciliation', !empty($mainHold['ok']) && $mainHold['reserved'] === 1, $mainHold);
    $reconcile = OSH_Plugin::reconcileOrder($orderId);
    $openHolds = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$reservations} WHERE order_id = %d AND product_id = %d AND status = 'reserved'", $orderId, $simpleId));
    osh_check('order reconcile retires consumed main holds', !empty($reconcile['ok']) && $reconcile['released'] === 1 && $openHolds === 0, $reconcile);
} finally {
    osh_delete_order($orderA);
    osh_delete_order($orderB);
    if (isset($orderId)) {
        $wpdb->delete($reservations, ['order_id' => $orderId]);
    }
    $wpdb->delete($reservations, ['warehouse' => 'legacy_wh']);
    $wpdb->delete($inventory, ['warehouse' => 'legacy_wh']);
    $simple->delete(true);
    $variable->delete(true);
}
osh_summary();
