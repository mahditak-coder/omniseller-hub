<?php
/** Reservation domain: hold, idempotency, partial release and full release in the central warehouse. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();

global $wpdb;
$product = osh_make_product(['stock' => 10]);
$pid = $product->get_id();
$orderId = 990000001;
$inventory = OSH_Plugin::table('inventory');
$reservations = OSH_Plugin::table('reservations');
try {
    $first = OSH_Inventory::reserve($pid, 2, $orderId);
    $again = OSH_Inventory::reserve($pid, 2, $orderId);
    $row = $wpdb->get_row($wpdb->prepare("SELECT qty, reserved FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'", $pid));
    osh_check('central hold is created', !empty($first['ok']) && (int) $row->reserved === 2, [$first, $row->reserved ?? null]);
    osh_check('hold is idempotent', !empty($again['idempotent']) && (int) $row->reserved === 2, $again);
    $stored = $wpdb->get_row($wpdb->prepare("SELECT warehouse, qty, status FROM {$reservations} WHERE order_id = %d AND product_id = %d AND variation_id = 0", $orderId, $pid));
    osh_check('hold is stored in the main warehouse only', $stored && $stored->warehouse === 'main' && (int) $stored->qty === 2, $stored);

    $partial = OSH_Inventory::releaseItems($orderId, [['product_id' => $pid, 'variation_id' => 0, 'qty' => 1]]);
    $hold = $wpdb->get_row($wpdb->prepare("SELECT qty, status FROM {$reservations} WHERE order_id = %d AND product_id = %d AND warehouse = 'main'", $orderId, $pid));
    $row = $wpdb->get_row($wpdb->prepare("SELECT reserved FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'", $pid));
    osh_check('partial release keeps the remainder', !empty($partial['ok']) && (int) $hold->qty === 1 && (int) $row->reserved === 1, [$partial, $hold, $row->reserved]);

    $full = OSH_Inventory::release($orderId, 'main', $pid, 0);
    $hold = $wpdb->get_row($wpdb->prepare("SELECT qty, status FROM {$reservations} WHERE order_id = %d AND product_id = %d AND warehouse = 'main'", $orderId, $pid));
    $row = $wpdb->get_row($wpdb->prepare("SELECT reserved FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'", $pid));
    osh_check('full release clears the hold', !empty($full['ok']) && $hold->status === 'released' && (int) $row->reserved === 0, [$full, $hold->status, $row->reserved]);
} finally {
    $wpdb->delete($reservations, ['order_id' => $orderId]);
    $wpdb->delete($inventory, ['product_id' => $pid, 'warehouse' => 'main']);
    $product->delete(true);
}
osh_summary();
