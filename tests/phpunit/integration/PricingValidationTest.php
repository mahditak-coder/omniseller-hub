<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use OSH_Batches;
use OSH_Plugin;

/** P0 pricing: handler validation, preview signature binding and batch application. */
final class PricingValidationTest extends OshIntegrationTestCase
{
    public function test_pricing_handler_rejects_invalid_input_and_requires_matching_preview(): void
    {
        global $wpdb;
        $batches = OSH_Plugin::table('batches');
        $items = OSH_Plugin::table('batch_items');
        $history = OSH_Plugin::table('price_history');
        $productId = 0;
        $batchId = '';
        $hadLastBatch = get_option('osh_last_batch_id', '__osh_missing__') !== '__osh_missing__';
        $oldLastBatch = get_option('osh_last_batch_id', '');

        try {
            $product = $this->makeProduct(['regular_price' => 100000, 'stock' => 5]);
            $productId = $product->get_id();
            $nonce = wp_create_nonce('osh_apply_pricing');
            $base = [
                'osh_nonce' => $nonce,
                'mode' => 'percent',
                'amount' => '10',
                'round' => '1',
                'products' => [$productId],
            ];

            $invalidAmount = $this->post([OSH_Plugin::class, 'applyPricing'], array_merge($base, ['amount' => 'not-a-number', 'phase' => 'preview']));
            $this->assertSame('osh-pricing', $invalidAmount['page']);
            $this->assertSame('error', $invalidAmount['type']);
            $this->assertStringContainsString('مقدار تغییر قیمت نامعتبر', $invalidAmount['notice']);

            $invalidCategory = $this->post([OSH_Plugin::class, 'applyPricing'], [
                'osh_nonce' => $nonce,
                'mode' => 'percent',
                'amount' => '10',
                'round' => '1',
                'category' => '-5',
                'phase' => 'preview',
            ]);
            $this->assertSame('osh-pricing', $invalidCategory['page']);
            $this->assertSame('error', $invalidCategory['type']);
            $this->assertStringContainsString('دسته‌بندی', $invalidCategory['notice']);

            delete_transient('osh_price_preview_' . get_current_user_id());
            $withoutPreview = $this->post([OSH_Plugin::class, 'applyPricing'], $base + ['phase' => 'apply']);
            $this->assertSame('error', $withoutPreview['type']);
            $this->assertStringContainsString('اول پیش‌نمایش', $withoutPreview['notice']);

            $preview = $this->post([OSH_Plugin::class, 'applyPricing'], $base + ['phase' => 'preview']);
            $this->assertSame('osh-pricing', $preview['page']);
            $this->assertSame('success', $preview['type'], (string) ($preview['notice'] ?? ''));
            $this->assertStringContainsString('پیش‌نمایش', $preview['notice']);
            $stored = get_transient('osh_price_preview_' . get_current_user_id());
            $this->assertIsArray($stored);
            $this->assertCount(1, $stored['rows'] ?? []);
            $this->assertEqualsWithDelta(110000.0, (float) ($stored['rows'][0]['new'] ?? 0), 0.01);

            $mismatch = $this->post([OSH_Plugin::class, 'applyPricing'], array_merge($base, ['amount' => '20', 'phase' => 'apply']));
            $this->assertSame('error', $mismatch['type']);
            $this->assertStringContainsString('اول پیش‌نمایش', $mismatch['notice']);

            $apply = $this->post([OSH_Plugin::class, 'applyPricing'], $base + ['phase' => 'apply']);
            $this->assertSame('osh-pricing', $apply['page']);
            $this->assertSame('success', $apply['type'], (string) ($apply['notice'] ?? ''));
            $this->assertStringContainsString('صف اعمال', $apply['notice']);

            $batchId = (string) get_option('osh_last_batch_id', '');
            $this->assertNotSame('', $batchId);
            $processed = OSH_Batches::process($batchId);
            $this->assertSame('done', $processed['status'] ?? null);
            $this->assertEqualsWithDelta(110000.0, (float) wc_get_product($productId)->get_regular_price(), 0.01);
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$history} WHERE batch_id = %s AND product_id = %d",
                $batchId,
                $productId
            )));
            $this->assertFalse(get_transient('osh_price_preview_' . get_current_user_id()));
        } finally {
            delete_transient('osh_price_preview_' . get_current_user_id());
            if ($hadLastBatch) {
                update_option('osh_last_batch_id', $oldLastBatch, false);
            } else {
                delete_option('osh_last_batch_id');
            }
            if ($batchId !== '') {
                OSH_Batches::cancel($batchId);
                $wpdb->delete($history, ['batch_id' => $batchId]);
                $wpdb->delete($items, ['batch_id' => $batchId]);
                $wpdb->delete($batches, ['id' => $batchId]);
            }
            if ($productId > 0) {
                $this->deleteProduct($productId);
            }
        }
    }
}
