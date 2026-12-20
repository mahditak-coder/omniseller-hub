<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use OSH_Inventory;
use OSH_Plugin;

/** P0 inventory and orders: idempotent holds, paid order reduction, cancel/refund release. */
final class InventoryOrdersTest extends OshIntegrationTestCase
{
    public function test_reservations_are_idempotent_and_partial_or_full_release_is_exact(): void
    {
        global $wpdb;
        $inventory = OSH_Plugin::table('inventory');
        $reservations = OSH_Plugin::table('reservations');
        $ledger = OSH_Plugin::table('stock_ledger');
        $orderId = 990000001;
        $productId = 0;

        try {
            $product = $this->makeProduct(['stock' => 10]);
            $productId = $product->get_id();

            $first = OSH_Inventory::reserve($productId, 2, $orderId);
            $again = OSH_Inventory::reserve($productId, 2, $orderId);
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT qty, reserved FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'",
                $productId
            ));
            $this->assertTrue((bool) ($first['ok'] ?? false));
            $this->assertSame(2, (int) $row->reserved);
            $this->assertTrue((bool) ($again['idempotent'] ?? false));
            $this->assertSame(2, (int) $row->reserved, 'repeating a hold must not double reserve');
            $stored = $wpdb->get_row($wpdb->prepare(
                "SELECT warehouse FROM {$reservations} WHERE order_id = %d AND product_id = %d",
                $orderId,
                $productId
            ));
            $this->assertSame('main', $stored->warehouse, 'new holds must target the central warehouse');

            $partial = OSH_Inventory::releaseItems($orderId, [['product_id' => $productId, 'variation_id' => 0, 'qty' => 1]]);
            $hold = $wpdb->get_row($wpdb->prepare(
                "SELECT qty, status FROM {$reservations} WHERE order_id = %d AND product_id = %d AND warehouse = 'main'",
                $orderId,
                $productId
            ));
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT reserved FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'",
                $productId
            ));
            $this->assertTrue((bool) ($partial['ok'] ?? false));
            $this->assertSame(1, (int) $hold->qty);
            $this->assertSame(1, (int) $row->reserved);

            $full = OSH_Inventory::release($orderId, 'main', $productId, 0);
            $hold = $wpdb->get_row($wpdb->prepare(
                "SELECT qty, status FROM {$reservations} WHERE order_id = %d AND product_id = %d AND warehouse = 'main'",
                $orderId,
                $productId
            ));
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT reserved FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'",
                $productId
            ));
            $this->assertTrue((bool) ($full['ok'] ?? false));
            $this->assertSame('released', $hold->status);
            $this->assertSame(0, (int) $row->reserved);
        } finally {
            $wpdb->delete($reservations, ['order_id' => $orderId]);
            $wpdb->delete($ledger, ['order_id' => $orderId]);
            if ($productId > 0) {
                $wpdb->delete($ledger, ['product_id' => $productId]);
                $wpdb->delete($inventory, ['product_id' => $productId]);
                $this->deleteProduct($productId);
            }
        }
    }

    public function test_paid_order_reduces_stock_once_cancel_restores_and_partial_refund_releases_holds(): void
    {
        global $wpdb;
        $inventory = OSH_Plugin::table('inventory');
        $reservations = OSH_Plugin::table('reservations');
        $ledger = OSH_Plugin::table('stock_ledger');
        $warehouse = 'phpunit_legacy_wh';
        $orders = [];
        $productIds = [];

        try {
            $simple = $this->makeProduct(['stock' => 10]);
            $variable = $this->makeVariableProduct([5, 7]);
            $simpleId = $simple->get_id();
            $variableId = $variable->get_id();
            $variationId = (int) $variable->get_children()[0];
            $productIds = [$simpleId, $variableId];

            $orderA = wc_create_order(['status' => 'pending']);
            $this->assertNotWPError($orderA);
            $orders[] = $orderA;
            $orderA->add_product(wc_get_product($simpleId), 2);
            $orderA->add_product(wc_get_product($variationId), 1);
            $orderA->calculate_totals();
            $orderA->save();
            $orderA->update_status('processing');
            $this->assertSame(8, (int) wc_get_product($simpleId)->get_stock_quantity());
            $this->assertSame(4, (int) wc_get_product($variationId)->get_stock_quantity());
            $mainSimple = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT qty FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'",
                $simpleId
            ));
            $mainVariation = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT qty FROM {$inventory} WHERE product_id = %d AND variation_id = %d AND warehouse = 'main'",
                $variableId,
                $variationId
            ));
            $this->assertSame(8, $mainSimple);
            $this->assertSame(4, $mainVariation);

            $orderA->update_status('cancelled');
            $this->assertSame(10, (int) wc_get_product($simpleId)->get_stock_quantity());
            $this->assertSame(5, (int) wc_get_product($variationId)->get_stock_quantity());

            $this->deleteOrder($orderA);
            $orders = [];

            $orderB = wc_create_order(['status' => 'pending']);
            $this->assertNotWPError($orderB);
            $orders[] = $orderB;
            $orderB->add_product(wc_get_product($simpleId), 3);
            $orderB->calculate_totals();
            $orderB->save();
            $orderB->update_status('processing');
            $orderBId = $orderB->get_id();
            $this->assertSame(7, (int) wc_get_product($simpleId)->get_stock_quantity());

            // Seed a legacy secondary-warehouse hold to prove old rows remain releasable and preserved.
            $wpdb->insert($inventory, ['product_id' => $simpleId, 'variation_id' => 0, 'warehouse' => $warehouse, 'qty' => 5, 'reserved' => 2, 'updated_at' => current_time('mysql')]);
            $wpdb->insert($reservations, ['order_id' => $orderBId, 'product_id' => $simpleId, 'variation_id' => 0, 'warehouse' => $warehouse, 'qty' => 2, 'status' => 'reserved', 'created_at' => current_time('mysql')]);

            $itemId = array_key_first($orderB->get_items());
            $refund = wc_create_refund([
                'order_id' => $orderBId,
                'amount' => 100000,
                'line_items' => [$itemId => ['qty' => 1, 'refund_total' => 100000]],
                'restock_items' => false,
            ]);
            $this->assertNotWPError($refund);
            $holdRow = $wpdb->get_row($wpdb->prepare(
                "SELECT qty, status FROM {$reservations} WHERE order_id = %d AND product_id = %d AND warehouse = %s",
                $orderBId,
                $simpleId,
                $warehouse
            ));
            $reserved = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT reserved FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = %s",
                $simpleId,
                $warehouse
            ));
            $this->assertSame(1, (int) $holdRow->qty);
            $this->assertSame(1, $reserved);

            $refund2 = wc_create_refund([
                'order_id' => $orderBId,
                'amount' => 100000,
                'line_items' => [$itemId => ['qty' => 1, 'refund_total' => 100000]],
                'restock_items' => false,
            ]);
            $this->assertNotWPError($refund2);
            $holdRow = $wpdb->get_row($wpdb->prepare(
                "SELECT qty, status FROM {$reservations} WHERE order_id = %d AND product_id = %d AND warehouse = %s",
                $orderBId,
                $simpleId,
                $warehouse
            ));
            $reserved = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT reserved FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = %s",
                $simpleId,
                $warehouse
            ));
            $this->assertSame('released', $holdRow->status);
            $this->assertSame(0, $reserved);
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = %s",
                $simpleId,
                $warehouse
            )), 'legacy secondary inventory row must be preserved');

            // A main-warehouse hold consumed by Woo is retired by reconciliation.
            $mainHold = OSH_Inventory::reserve($simpleId, 1, $orderBId);
            $this->assertTrue((bool) ($mainHold['ok'] ?? false));
            $reconcile = OSH_Plugin::reconcileOrder($orderBId);
            $openHolds = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$reservations} WHERE order_id = %d AND status = 'reserved'",
                $orderBId
            ));
            $this->assertTrue((bool) ($reconcile['ok'] ?? false));
            $this->assertSame(1, (int) ($reconcile['released'] ?? 0));
            $this->assertSame(0, $openHolds);
        } finally {
            foreach ($orders as $order) {
                $this->deleteOrder($order);
            }
            $wpdb->delete($reservations, ['warehouse' => $warehouse]);
            $wpdb->delete($inventory, ['warehouse' => $warehouse]);
            foreach (array_unique($productIds) as $productId) {
                $wpdb->delete($reservations, ['product_id' => $productId]);
                $wpdb->delete($ledger, ['product_id' => $productId]);
                $wpdb->delete($inventory, ['product_id' => $productId]);
                $this->deleteProduct($productId);
            }
        }
    }
}
