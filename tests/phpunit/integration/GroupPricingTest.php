<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use OSH_Batches;
use OSH_Plugin;

/** Group pricing: categories, selections, previews, stale rejection, variations and partial failures. */
final class GroupPricingTest extends OshIntegrationTestCase
{
    /** @var int[] */
    private array $productIds = [];
    /** @var int[] */
    private array $termIds = [];
    /** @var string[] */
    private array $batchIds = [];
    private bool $hadLastBatch = false;
    private string $oldLastBatch = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->hadLastBatch = get_option('osh_last_batch_id', '__osh_missing__') !== '__osh_missing__';
        $this->oldLastBatch = (string) get_option('osh_last_batch_id', '');
        delete_transient('osh_price_preview_' . get_current_user_id());
    }

    protected function tearDown(): void
    {
        global $wpdb;
        delete_transient('osh_price_preview_' . get_current_user_id());
        foreach ($this->batchIds as $batchId) {
            OSH_Batches::cancel($batchId);
            $wpdb->delete(OSH_Plugin::table('price_history'), ['batch_id' => $batchId]);
            $wpdb->delete(OSH_Plugin::table('batch_items'), ['batch_id' => $batchId]);
            $wpdb->delete(OSH_Plugin::table('batches'), ['id' => $batchId]);
        }
        foreach ($this->productIds as $productId) {
            $this->deleteProduct($productId);
        }
        foreach ($this->termIds as $termId) {
            wp_delete_term($termId, 'product_cat');
        }
        if ($this->hadLastBatch) {
            update_option('osh_last_batch_id', $this->oldLastBatch, false);
        } else {
            delete_option('osh_last_batch_id');
        }
        parent::tearDown();
    }

    private function makeTerm(string $name): int
    {
        $term = wp_insert_term($name . ' ' . wp_generate_password(5, false), 'product_cat');
        $this->assertIsArray($term);
        $termId = (int) $term['term_id'];
        $this->termIds[] = $termId;
        return $termId;
    }

    private function makeCategorizedProduct(int $termId, float $price, array $args = []): int
    {
        $product = $this->makeProduct(array_merge(['regular_price' => $price, 'stock' => 5], $args));
        $productId = $product->get_id();
        $this->productIds[] = $productId;
        if ($termId > 0) {
            wp_set_object_terms($productId, [$termId], 'product_cat');
        }
        return $productId;
    }

    private function makeTrackedVariableProduct(): array
    {
        $parent = $this->makeVariableProduct([5, 7]);
        $this->productIds[] = $parent->get_id();
        $children = array_map('intval', $parent->get_children());
        sort($children);
        return [$parent->get_id(), $children];
    }

    private function pricingPost(string $phase, array $payload): array
    {
        return $this->post([OSH_Plugin::class, 'applyPricing'], array_merge([
            'osh_nonce' => wp_create_nonce('osh_apply_pricing'),
            'phase' => $phase,
            'round' => '1000',
        ], $payload));
    }

    private function previewState(): array
    {
        $state = get_transient('osh_price_preview_' . get_current_user_id());
        $this->assertIsArray($state, 'preview transient should exist');
        return $state;
    }

    private function storedRegularPrice(int $productId): float
    {
        wp_cache_delete($productId, 'post_meta');
        wp_cache_delete($productId, 'posts');
        return (float) wc_get_product($productId)->get_regular_price();
    }

    private function storedSalePrice(int $productId): string
    {
        wp_cache_delete($productId, 'post_meta');
        wp_cache_delete($productId, 'posts');
        $sale = wc_get_product($productId)->get_sale_price();
        return $sale === null ? '' : (string) $sale;
    }

    public function test_multi_category_preview_and_selected_apply_updates_actual_prices(): void
    {
        $catA = $this->makeTerm('OSH Cat A');
        $catB = $this->makeTerm('OSH Cat B');
        $catC = $this->makeTerm('OSH Cat C');
        $pA = $this->makeCategorizedProduct($catA, 100000);
        $pB = $this->makeCategorizedProduct($catB, 200000);
        $pC = $this->makeCategorizedProduct($catC, 300000);

        $preview = $this->pricingPost('preview', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '10',
            'categories' => [$catA, $catB],
            'categories_provided' => '1',
            'category' => (string) $catA,
        ]);
        $this->assertSame('success', $preview['type'], $preview['notice']);
        $state = $this->previewState();
        $keys = array_column($state['rows'], 'key');
        sort($keys);
        $expectedKeys = [$pA . ':0', $pB . ':0'];
        sort($expectedKeys);
        $this->assertSame($expectedKeys, $keys);
        $byKey = array_column($state['rows'], null, 'key');
        $this->assertEqualsWithDelta(110000.0, (float) $byKey[$pA . ':0']['new'], 0.01);
        $this->assertEqualsWithDelta(10.0, (float) $byKey[$pA . ':0']['delta'], 0.01);
        $this->assertSame('', $byKey[$pA . ':0']['skip']);
        // Preview does not mutate stored prices.
        $this->assertEqualsWithDelta(100000.0, $this->storedRegularPrice($pA), 0.01);
        $this->assertEqualsWithDelta(200000.0, $this->storedRegularPrice($pB), 0.01);

        $apply = $this->pricingPost('apply', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '10',
            'categories' => [$catA, $catB],
            'categories_provided' => '1',
            'category' => (string) $catA,
            'preview_token' => (string) $state['token'],
            'selection_provided' => '1',
            'keys' => [$pA . ':0'],
        ]);
        $this->assertSame('success', $apply['type'], $apply['notice']);
        $this->assertStringContainsString('صف اعمال', $apply['notice']);
        $batchId = (string) get_option('osh_last_batch_id', '');
        $this->assertNotSame('', $batchId);
        $this->batchIds[] = $batchId;
        $this->assertFalse(get_transient('osh_price_preview_' . get_current_user_id()));

        $processed = OSH_Batches::process($batchId);
        $this->assertSame('done', $processed['status'] ?? null);
        $this->assertEqualsWithDelta(110000.0, $this->storedRegularPrice($pA), 0.01);
        $this->assertEqualsWithDelta(200000.0, $this->storedRegularPrice($pB), 0.01);
        $this->assertEqualsWithDelta(300000.0, $this->storedRegularPrice($pC), 0.01);
        $this->assertSame('', $this->storedSalePrice($pA));

        // Duplicate submission of the consumed preview is rejected and cannot double-apply.
        $duplicate = $this->pricingPost('apply', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '10',
            'categories' => [$catA, $catB],
            'categories_provided' => '1',
            'category' => (string) $catA,
            'preview_token' => (string) $state['token'],
            'selection_provided' => '1',
            'keys' => [$pA . ':0'],
        ]);
        $this->assertSame('error', $duplicate['type']);
        $this->assertStringContainsString('پیش‌نمایش', $duplicate['notice']);
        $this->assertEqualsWithDelta(110000.0, $this->storedRegularPrice($pA), 0.01);
    }

    public function test_deselect_all_categories_marker_and_legacy_category_fallback(): void
    {
        $catA = $this->makeTerm('OSH Ledger A');
        $catB = $this->makeTerm('OSH Ledger B');
        $pA = $this->makeCategorizedProduct($catA, 100000);
        $pB = $this->makeCategorizedProduct($catB, 100000);

        // UI marker says the (empty) category select is intentional; legacy hidden category is ignored.
        $allPreview = $this->pricingPost('preview', [
            'mode' => 'fixed',
            'direction' => 'decrease',
            'amount' => '5000',
            'round' => '1',
            'categories_provided' => '1',
            'category' => (string) $catA,
        ]);
        $this->assertSame('success', $allPreview['type'], $allPreview['notice']);
        $state = $this->previewState();
        $keys = array_column($state['rows'], 'key');
        sort($keys);
        $expectedKeys = [$pA . ':0', $pB . ':0'];
        sort($expectedKeys);
        $this->assertSame($expectedKeys, $keys);
        foreach ($state['rows'] as $row) {
            $this->assertEqualsWithDelta(95000.0, (float) $row['new'], 0.01);
        }

        // A legacy caller posting only category (without the marker) keeps its old single-category meaning.
        delete_transient('osh_price_preview_' . get_current_user_id());
        $legacyPreview = $this->pricingPost('preview', [
            'mode' => 'fixed',
            'direction' => 'decrease',
            'amount' => '5000',
            'round' => '1',
            'category' => (string) $catA,
        ]);
        $this->assertSame('success', $legacyPreview['type'], $legacyPreview['notice']);
        $legacyState = $this->previewState();
        $this->assertSame([$pA . ':0'], array_column($legacyState['rows'], 'key'));

        // Set mode uses direct target price and honors rounding.
        delete_transient('osh_price_preview_' . get_current_user_id());
        $setPreview = $this->pricingPost('preview', [
            'mode' => 'set',
            'amount' => '77777',
            'round' => '1',
            'categories' => [$catB],
            'categories_provided' => '1',
        ]);
        $this->assertSame('success', $setPreview['type'], $setPreview['notice']);
        $setState = $this->previewState();
        $this->assertCount(1, $setState['rows']);
        $this->assertEqualsWithDelta(77777.0, (float) $setState['rows'][0]['new'], 0.01);
    }

    public function test_preview_rejects_stale_snapshot_and_invalid_selection_and_blocks_skipped_rows(): void
    {
        $product = $this->makeProduct(['regular_price' => 100000, 'stock' => 5]);
        $productId = $product->get_id();
        $this->productIds[] = $productId;

        $preview = $this->pricingPost('preview', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '10',
            'products' => [$productId],
            'categories_provided' => '1',
        ]);
        $this->assertSame('success', $preview['type'], $preview['notice']);
        $state = $this->previewState();
        $this->assertEqualsWithDelta(110000.0, (float) $state['rows'][0]['new'], 0.01);

        // Out-of-band manual price change makes the preview snapshot stale.
        wp_cache_delete($productId, 'post_meta');
        $fresh = wc_get_product($productId);
        $fresh->set_regular_price('120000');
        $fresh->save();

        $stale = $this->pricingPost('apply', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '10',
            'products' => [$productId],
            'categories_provided' => '1',
            'preview_token' => (string) $state['token'],
            'selection_provided' => '1',
            'keys' => [$productId . ':0'],
        ]);
        $this->assertSame('error', $stale['type']);
        $this->assertStringContainsString('کهنه', $stale['notice']);
        $this->assertSame('', (string) get_option('osh_last_batch_id', ''));
        $this->assertEqualsWithDelta(120000.0, $this->storedRegularPrice($productId), 0.01);

        // New preview after price change succeeds.
        $freshPreview = $this->pricingPost('preview', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '10',
            'products' => [$productId],
            'categories_provided' => '1',
        ]);
        $this->assertSame('success', $freshPreview['type'], $freshPreview['notice']);
        $freshState = $this->previewState();
        $this->assertEqualsWithDelta(132000.0, (float) $freshState['rows'][0]['new'], 0.01);

        // Unknown selected key is rejected.
        $invalidKey = $this->pricingPost('apply', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '10',
            'products' => [$productId],
            'categories_provided' => '1',
            'preview_token' => (string) $freshState['token'],
            'selection_provided' => '1',
            'keys' => ['999999:0'],
        ]);
        $this->assertSame('error', $invalidKey['type']);
        $this->assertEqualsWithDelta(120000.0, $this->storedRegularPrice($productId), 0.01);

        // Explicit all-unchecked selection is rejected instead of falling back to apply-all.
        $freshPreviewAgain = $this->pricingPost('preview', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '10',
            'products' => [$productId],
            'categories_provided' => '1',
        ]);
        $this->assertSame('success', $freshPreviewAgain['type'], $freshPreviewAgain['notice']);
        $freshAgain = $this->previewState();
        $emptySelection = $this->pricingPost('apply', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '10',
            'products' => [$productId],
            'categories_provided' => '1',
            'preview_token' => (string) $freshAgain['token'],
            'selection_provided' => '1',
        ]);
        $this->assertSame('error', $emptySelection['type']);
        $this->assertStringContainsString('انتخاب', $emptySelection['notice']);
        $this->assertEqualsWithDelta(120000.0, $this->storedRegularPrice($productId), 0.01);
    }

    public function test_variations_out_of_stock_and_explicit_skip_reasons(): void
    {
        $parentId = 0;
        $variationIds = [];
        $variable = $this->makeVariableProduct([5, 7]);
        $parentId = $variable->get_id();
        $this->productIds[] = $parentId;
        $variationIds = array_map('intval', $variable->get_children());
        sort($variationIds);
        $this->assertCount(2, $variationIds);

        // Take the second variation out of stock; pricing still applies with an explicit preview row.
        $second = wc_get_product($variationIds[1]);
        $second->set_stock_status('outofstock');
        $second->save();

        // A simple product whose existing sale price is above the new regular price must be skipped.
        $saleProduct = $this->makeProduct(['regular_price' => 100000, 'stock' => 5]);
        $saleProductId = $saleProduct->get_id();
        $this->productIds[] = $saleProductId;
        $saleProduct->set_sale_price('90000');
        $saleProduct->save();

        $termId = $this->makeTerm('OSH Variation Group');
        foreach (array_merge([$parentId], $variationIds, [$saleProductId]) as $id) {
            if ($id === $saleProductId || $id === $parentId) {
                wp_set_object_terms($id, [$termId], 'product_cat');
            }
        }

        $preview = $this->pricingPost('preview', [
            'mode' => 'percent',
            'direction' => 'decrease',
            'amount' => '50',
            'round' => '1',
            'categories' => [$termId],
            'categories_provided' => '1',
        ]);
        $this->assertSame('success', $preview['type'], $preview['notice']);
        $state = $this->previewState();
        $byKey = array_column($state['rows'], null, 'key');
        $v1Key = $parentId . ':' . $variationIds[0];
        $v2Key = $parentId . ':' . $variationIds[1];
        $saleKey = $saleProductId . ':0';
        $this->assertArrayHasKey($v1Key, $byKey);
        $this->assertArrayHasKey($v2Key, $byKey);
        $this->assertArrayHasKey($saleKey, $byKey);
        $this->assertSame($variationIds[0], (int) $byKey[$v1Key]['variation_id']);
        $this->assertSame('', $byKey[$v1Key]['skip']);
        $this->assertEqualsWithDelta(50000.0, (float) $byKey[$v1Key]['new'], 0.01);
        $this->assertSame('', $byKey[$v2Key]['skip'], 'out-of-stock variation remains explicitly previewable');
        $this->assertEqualsWithDelta(50500.0, (float) $byKey[$v2Key]['new'], 0.01);
        $this->assertNotSame('', $byKey[$saleKey]['skip']);
        $this->assertStringContainsString('حراج', $byKey[$saleKey]['skip']);

        // Selecting a skipped row is rejected server-side before any batch is queued.
        $rejected = $this->pricingPost('apply', [
            'mode' => 'percent',
            'direction' => 'decrease',
            'amount' => '50',
            'round' => '1',
            'categories' => [$termId],
            'categories_provided' => '1',
            'preview_token' => (string) $state['token'],
            'selection_provided' => '1',
            'keys' => [$saleKey],
        ]);
        $this->assertSame('error', $rejected['type']);
        $this->assertStringContainsString('قابل اعمال نیست', $rejected['notice']);
        $this->assertSame('', (string) get_option('osh_last_batch_id', ''));

        // Re-preview and apply only one variation; the other variation and sale product stay untouched.
        $previewAgain = $this->pricingPost('preview', [
            'mode' => 'percent',
            'direction' => 'decrease',
            'amount' => '50',
            'round' => '1',
            'categories' => [$termId],
            'categories_provided' => '1',
        ]);
        $this->assertSame('success', $previewAgain['type'], $previewAgain['notice']);
        $stateAgain = $this->previewState();
        $apply = $this->pricingPost('apply', [
            'mode' => 'percent',
            'direction' => 'decrease',
            'amount' => '50',
            'round' => '1',
            'categories' => [$termId],
            'categories_provided' => '1',
            'preview_token' => (string) $stateAgain['token'],
            'selection_provided' => '1',
            'keys' => [$v1Key],
        ]);
        $this->assertSame('success', $apply['type'], $apply['notice']);
        $batchId = (string) get_option('osh_last_batch_id', '');
        $this->assertNotSame('', $batchId);
        $this->batchIds[] = $batchId;
        $processed = OSH_Batches::process($batchId);
        $this->assertSame('done', $processed['status'] ?? null);
        $this->assertEqualsWithDelta(50000.0, $this->storedRegularPrice($variationIds[0]), 0.01);
        $this->assertEqualsWithDelta(101000.0, $this->storedRegularPrice($variationIds[1]), 0.01);
        $this->assertEqualsWithDelta(100000.0, $this->storedRegularPrice($saleProductId), 0.01);
        $this->assertSame('90000', $this->storedSalePrice($saleProductId));
    }

    public function test_partial_failure_in_batch_reports_per_item_and_can_resume(): void
    {
        $pA = $this->makeProduct(['regular_price' => 100000, 'stock' => 5]);
        $pB = $this->makeProduct(['regular_price' => 100000, 'stock' => 5]);
        $pAId = $pA->get_id();
        $pBId = $pB->get_id();
        $this->productIds[] = $pAId;
        $this->productIds[] = $pBId;

        $preview = $this->pricingPost('preview', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '10',
            'round' => '1',
            'products' => [$pAId, $pBId],
            'categories_provided' => '1',
        ]);
        $this->assertSame('success', $preview['type'], $preview['notice']);
        $state = $this->previewState();
        $apply = $this->pricingPost('apply', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '10',
            'round' => '1',
            'products' => [$pAId, $pBId],
            'categories_provided' => '1',
            'preview_token' => (string) $state['token'],
            'selection_provided' => '1',
            'keys' => [$pAId . ':0', $pBId . ':0'],
        ]);
        $this->assertSame('success', $apply['type'], $apply['notice']);
        $batchId = (string) get_option('osh_last_batch_id', '');
        $this->batchIds[] = $batchId;

        // Simulate a concurrent sale-price conflict on pB when the worker runs.
        $saleFilter = static function ($sale, $product) use ($pBId) {
            return $product && (int) $product->get_id() === $pBId ? '999999' : $sale;
        };
        $backoffFilter = static fn (): array => [0];
        add_filter('woocommerce_product_get_sale_price', $saleFilter, 10, 2);
        add_filter('osh_batch_backoff', $backoffFilter);
        try {
            $first = OSH_Batches::process($batchId);
        } finally {
            remove_filter('woocommerce_product_get_sale_price', $saleFilter, 10);
            remove_filter('osh_batch_backoff', $backoffFilter);
        }
        $this->assertSame('pending', $first['status'] ?? null);
        $this->assertSame(1, (int) ($first['success'] ?? 0));
        $this->assertSame(1, (int) ($first['retrying'] ?? 0));
        $this->assertSame(1, (int) ($first['remaining'] ?? 0));
        $this->assertEqualsWithDelta(110000.0, $this->storedRegularPrice($pAId), 0.01);
        $this->assertEqualsWithDelta(100000.0, $this->storedRegularPrice($pBId), 0.01);
        global $wpdb;
        $failedItem = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . OSH_Plugin::table('batch_items') . ' WHERE batch_id = %s AND product_id = %d',
            $batchId,
            $pBId
        ));
        $this->assertNotNull($failedItem);
        $this->assertSame('pending', $failedItem->status);
        $this->assertStringContainsString('حراج', (string) $failedItem->error);
        $wpdb->update(OSH_Plugin::table('batch_items'), ['next_attempt_at' => current_time('mysql')], ['id' => (int) $failedItem->id], ['%s'], ['%d']);

        $second = OSH_Batches::process($batchId);
        $this->assertSame('done', $second['status'] ?? null);
        $this->assertEqualsWithDelta(110000.0, $this->storedRegularPrice($pBId), 0.01);
    }

    public function test_changed_plan_is_rejected_and_existing_sale_price_and_rounding_are_respected(): void
    {
        $catA = $this->makeTerm('OSH Sale Cat A');
        $catB = $this->makeTerm('OSH Sale Cat B');
        $pA = $this->makeCategorizedProduct($catA, 100000);
        $pB = $this->makeCategorizedProduct($catB, 100000);
        $productA = wc_get_product($pA);
        $productA->set_sale_price('85000');
        $productA->save();

        $preview = $this->pricingPost('preview', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '10',
            'round' => '1000',
            'categories' => [$catA],
            'categories_provided' => '1',
        ]);
        $this->assertSame('success', $preview['type'], $preview['notice']);
        $state = $this->previewState();
        $this->assertEqualsWithDelta(110000.0, (float) $state['rows'][0]['new'], 0.01);
        $this->assertEqualsWithDelta(10.0, (float) $state['rows'][0]['delta'], 0.01);
        $this->assertSame('85000', $state['rows'][0]['old_sale']);

        // Any plan edit after preview changes the signature and must be rejected server-side.
        $changed = $this->pricingPost('apply', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '15',
            'round' => '1000',
            'categories' => [$catA],
            'categories_provided' => '1',
            'preview_token' => (string) $state['token'],
            'selection_provided' => '1',
            'keys' => [$pA . ':0'],
        ]);
        $this->assertSame('error', $changed['type']);
        $this->assertStringContainsString('پیش‌نمایش', $changed['notice']);
        $this->assertSame('', (string) get_option('osh_last_batch_id', ''));
        $this->assertEqualsWithDelta(100000.0, $this->storedRegularPrice($pA), 0.01);

        $apply = $this->pricingPost('apply', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '10',
            'round' => '1000',
            'categories' => [$catA],
            'categories_provided' => '1',
            'preview_token' => (string) $state['token'],
            'selection_provided' => '1',
            'keys' => [$pA . ':0'],
        ]);
        $this->assertSame('success', $apply['type'], $apply['notice']);
        $batchId = (string) get_option('osh_last_batch_id', '');
        $this->assertNotSame('', $batchId);
        $this->batchIds[] = $batchId;
        $this->assertSame('done', OSH_Batches::process($batchId)['status'] ?? null);
        $this->assertEqualsWithDelta(110000.0, $this->storedRegularPrice($pA), 0.01);
        $this->assertSame('85000', $this->storedSalePrice($pA), 'existing sale price must be preserved');

        // WooCommerce rounding: 12% of 100000 = 112000, rounded to nearest 5000 = 110000.
        $roundedPreview = $this->pricingPost('preview', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '12',
            'round' => '5000',
            'categories' => [$catB],
            'categories_provided' => '1',
        ]);
        $this->assertSame('success', $roundedPreview['type'], $roundedPreview['notice']);
        $roundedState = $this->previewState();
        $this->assertEqualsWithDelta(110000.0, (float) $roundedState['rows'][0]['new'], 0.01);
        $applyRounded = $this->pricingPost('apply', [
            'mode' => 'percent',
            'direction' => 'increase',
            'amount' => '12',
            'round' => '5000',
            'categories' => [$catB],
            'categories_provided' => '1',
            'preview_token' => (string) $roundedState['token'],
            'selection_provided' => '1',
            'keys' => [$pB . ':0'],
        ]);
        $this->assertSame('success', $applyRounded['type'], $applyRounded['notice']);
        $roundedBatch = (string) get_option('osh_last_batch_id', '');
        $this->batchIds[] = $roundedBatch;
        $this->assertSame('done', OSH_Batches::process($roundedBatch)['status'] ?? null);
        $this->assertEqualsWithDelta(110000.0, $this->storedRegularPrice($pB), 0.01);
    }

    public function test_pricing_page_renders_select_all_checked_rows_disabled_skips_and_stale_warning(): void
    {
        $cat = $this->makeTerm('OSH Render Cat');
        $eligible = $this->makeCategorizedProduct($cat, 100000);
        $conflict = $this->makeCategorizedProduct($cat, 100000);
        $price = wc_get_product($conflict);
        $price->set_sale_price('98000');
        $price->save();

        $preview = $this->pricingPost('preview', [
            'mode' => 'fixed',
            'direction' => 'decrease',
            'amount' => '5000',
            'round' => '1',
            'categories' => [$cat],
            'categories_provided' => '1',
        ]);
        $this->assertSame('success', $preview['type'], $preview['notice']);
        $state = $this->previewState();
        $keyEligible = $eligible . ':0';
        $keyConflict = $conflict . ':0';
        $rows = array_column($state['rows'], null, 'key');
        $this->assertSame('', $rows[$keyEligible]['skip']);
        $this->assertNotSame('', $rows[$keyConflict]['skip']);

        $oldGet = $_GET;
        $_GET = ['page' => 'osh-pricing'];
        try {
            ob_start();
            OSH_Plugin::pagePricing();
            $html = (string) ob_get_clean();
        } finally {
            $_GET = $oldGet;
        }
        $this->assertStringContainsString('name="categories[]" multiple', $html);
        $this->assertStringContainsString('name="direction"', $html);
        $this->assertStringContainsString('name="categories_provided" value="1"', $html);
        $this->assertStringContainsString('data-osh-price-preview', $html);
        $this->assertStringContainsString('data-osh-preview-select-all checked', $html);
        $this->assertStringContainsString('data-osh-price-stale hidden', $html);
        $this->assertMatchesRegularExpression('/value="' . preg_quote($keyEligible, '/') . '"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/value="' . preg_quote($keyConflict, '/') . '"[^>]*disabled/', $html);
        $this->assertStringContainsString('data-osh-price-apply', $html);
        $this->assertStringContainsString('قابل اعمال', $html);
        $this->assertStringContainsString('قیمت حراج بالاتر', $html);
        $this->assertStringContainsString('پیش‌نمایش کهنه', $html);
    }
}
