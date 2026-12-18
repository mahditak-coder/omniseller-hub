<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use OSH_Campaigns;
use OSH_Plugin;
use OSH_Upgrades;
use OSH_Utils;

/** Phase 8: query-shape, deterministic preview and schema-index regressions. */
final class PerformanceTest extends OshIntegrationTestCase
{
    public function test_performance_indexes_are_installed_with_expected_columns(): void
    {
        global $wpdb;
        $expected = [
            'audit' => [
                'campaign_lookup' => ['object_type', 'action', 'object_id'],
            ],
            'price_history' => [
                'campaign_lookup' => ['rule_id', 'batch_id', 'status'],
                'created_at' => ['created_at'],
            ],
            'jobs' => [
                'created_at' => ['created_at'],
            ],
            'batches' => [
                'created_at' => ['created_at'],
            ],
        ];

        foreach ($expected as $table => $indexes) {
            $rows = $wpdb->get_results('SHOW INDEX FROM ' . OSH_Plugin::table($table)) ?: [];
            $actual = [];
            foreach ($rows as $row) {
                $actual[(string) $row->Key_name][(int) $row->Seq_in_index] = (string) $row->Column_name;
            }
            foreach ($indexes as $name => $columns) {
                $this->assertArrayHasKey($name, $actual, "{$table}.{$name} index missing");
                ksort($actual[$name]);
                $this->assertSame($columns, array_values($actual[$name]), "{$table}.{$name} columns");
            }
        }
        $this->assertSame(OSH_Upgrades::VERSION, get_option('osh_db_version'));
    }

    public function test_campaign_target_keys_are_ordered_and_use_batched_variation_lookups(): void
    {
        global $wpdb;
        $campaigns = OSH_Plugin::table('campaigns');
        $termId = 0;
        $productIds = [];
        $campaignId = 0;
        OSH_Campaigns::flushTargetCache();

        try {
            $term = wp_insert_term('OSH Perf Target ' . wp_generate_password(6, false), 'product_cat');
            $this->assertIsArray($term);
            $termId = (int) $term['term_id'];

            for ($i = 0; $i < 8; $i++) {
                $variable = $this->makeVariableProduct([5, 7]);
                $productIds[] = $variable->get_id();
            }
            for ($i = 0; $i < 4; $i++) {
                $simple = $this->makeProduct(['stock' => 5]);
                $productIds[] = $simple->get_id();
            }
            foreach ($productIds as $productId) {
                wp_set_object_terms($productId, [$termId], 'product_cat');
            }

            // Keep a non-zero campaign id with no explicit product selection.
            $this->assertNotFalse($wpdb->insert($campaigns, [
                'name' => 'OSH Perf Target Campaign ' . wp_generate_password(6, false),
                'category_id' => $termId,
                'type' => 'percent',
                'amount' => 10,
                'round_to' => 1000,
                'channels' => 'telegram',
                'start_at' => current_time('mysql'),
                'end_at' => date('Y-m-d H:i:s', time() + 3600),
                'status' => 'draft',
                'created_at' => current_time('mysql'),
                'updated_at' => current_time('mysql'),
            ]));
            $campaignId = (int) $wpdb->insert_id;
            $campaign = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$campaigns} WHERE id = %d", $campaignId));
            $this->assertNotNull($campaign);

            sort($productIds);
            $expected = [];
            foreach ($productIds as $productId) {
                $expected[$productId . ':0'] = [$productId, 0];
                $children = wc_get_product($productId)->get_children();
                foreach ($children as $variationId) {
                    $expected[$productId . ':' . (int) $variationId] = [$productId, (int) $variationId];
                }
            }

            OSH_Campaigns::flushTargetCache();
            $queries = 0;
            $counter = static function ($query) use (&$queries) {
                $queries++;
                return $query;
            };
            add_filter('query', $counter);
            try {
                $keys = OSH_Campaigns::targetKeys($campaign);
            } finally {
                remove_filter('query', $counter);
            }

            $this->assertSame($expected, $keys);
            $this->assertLessThan(25, $queries, "targetKeys used {$queries} queries for 12 products");
            $this->assertGreaterThan(1, count(OSH_Utils::variationChildren($productIds)), 'fixture has variable products');

            $queries = 0;
            add_filter('query', $counter);
            try {
                $cached = OSH_Campaigns::targetKeys($campaign);
            } finally {
                remove_filter('query', $counter);
            }
            $this->assertSame($expected, $cached);
            $this->assertSame(0, $queries, 'static target cache should avoid repeat queries');
        } finally {
            OSH_Campaigns::flushTargetCache();
            if ($campaignId > 0) {
                $wpdb->delete($campaigns, ['id' => $campaignId]);
            }
            foreach ($productIds as $productId) {
                $this->deleteProduct((int) $productId);
            }
            if ($termId > 0) {
                wp_delete_term($termId, 'product_cat');
            }
        }
    }

    public function test_dry_run_price_preview_is_deterministic_and_respects_limit(): void
    {
        $termId = 0;
        $productIds = [];
        $limit = 5;
        $filter = static function () use (&$limit): int {
            return $limit;
        };
        add_filter('osh_price_preview_limit', $filter);

        try {
            $term = wp_insert_term('OSH Perf Price ' . wp_generate_password(6, false), 'product_cat');
            $this->assertIsArray($term);
            $termId = (int) $term['term_id'];
            for ($i = 0; $i < 7; $i++) {
                $product = $this->makeProduct(['regular_price' => 100000, 'stock' => 5]);
                $productIds[] = $product->get_id();
            }
            foreach ($productIds as $productId) {
                wp_set_object_terms($productId, [$termId], 'product_cat');
            }
            sort($productIds);

            $queries = 0;
            $counter = static function ($query) use (&$queries) {
                $queries++;
                return $query;
            };
            add_filter('query', $counter);
            try {
                $preview = OSH_Plugin::applyPriceBatch([
                    'mode' => 'percent',
                    'amount' => 10,
                    'round' => 1000,
                    'category' => $termId,
                    'dryRun' => true,
                ]);
            } finally {
                remove_filter('query', $counter);
            }

            $this->assertCount(5, $preview['rows']);
            $this->assertTrue($preview['truncated']);
            $this->assertSame('', $preview['batchId']);
            $this->assertSame(0, $preview['queued']);
            $this->assertSame(
                array_slice($productIds, 0, 5),
                array_map(static fn (array $row): int => (int) $row['id'], $preview['rows'])
            );
            $this->assertLessThan(30, $queries, "dry-run preview used {$queries} queries for 7 products");

            $limit = 7;
            $exact = OSH_Plugin::applyPriceBatch([
                'mode' => 'percent',
                'amount' => 10,
                'round' => 1000,
                'category' => $termId,
                'dryRun' => true,
            ]);
            $this->assertCount(7, $exact['rows']);
            $this->assertFalse($exact['truncated'], 'exactly-at-limit preview is not truncated');

            $limit = 0;
            $bounded = OSH_Plugin::applyPriceBatch([
                'mode' => 'percent',
                'amount' => 10,
                'round' => 1000,
                'category' => $termId,
                'dryRun' => true,
            ]);
            $this->assertCount(1, $bounded['rows']);
            $this->assertTrue($bounded['truncated']);
        } finally {
            remove_filter('osh_price_preview_limit', $filter);
            foreach ($productIds as $productId) {
                $this->deleteProduct($productId);
            }
            if ($termId > 0) {
                wp_delete_term($termId, 'product_cat');
            }
        }
    }

    public function test_admin_assets_are_conditionally_enqueued(): void
    {
        wp_dequeue_style('osh-admin');
        wp_dequeue_style('dashicons');
        wp_dequeue_script('osh-admin-js');

        try {
            OSH_Plugin::assets('dashboard');
            $this->assertFalse(wp_style_is('osh-admin', 'enqueued'));
            $this->assertFalse(wp_script_is('osh-admin-js', 'enqueued'));

            OSH_Plugin::assets('toplevel_page_omniseller-hub');
            $this->assertTrue(wp_style_is('osh-admin', 'enqueued'));
            $this->assertTrue(wp_style_is('dashicons', 'enqueued'));
            $this->assertTrue(wp_script_is('osh-admin-js', 'enqueued'));
        } finally {
            wp_dequeue_style('osh-admin');
            wp_dequeue_style('dashicons');
            wp_dequeue_script('osh-admin-js');
        }
    }
}
