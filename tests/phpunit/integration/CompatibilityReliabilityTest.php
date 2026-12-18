<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;
use OSH_Channel_State;
use OSH_Orders;
use OSH_Plugin;
use OSH_Reports;
use OSH_Utils;
use WC_Order;
use WP_Error;

/** Phase 7: HPOS/WooCommerce compatibility and defined error states for network operations. */
final class CompatibilityReliabilityTest extends OshIntegrationTestCase
{
    public function test_hpos_compatibility_is_declared_and_order_source_uses_woocommerce_apis(): void
    {
        $this->assertTrue(class_exists(FeaturesUtil::class));
        $compat = FeaturesUtil::get_compatible_plugins_for_feature('custom_order_tables');
        $this->assertContains('omniseller-hub/omniseller-hub.php', (array) ($compat['compatible'] ?? []));
        $this->assertNotContains('omniseller-hub/omniseller-hub.php', (array) ($compat['incompatible'] ?? []));

        global $wpdb;
        $inventory = OSH_Plugin::table('inventory');
        $reservations = OSH_Plugin::table('reservations');
        $ledger = OSH_Plugin::table('stock_ledger');
        $oldGet = $_GET;
        $product = $this->makeProduct(['stock' => 5, 'name' => 'OSH7 Reliability Order']);
        $productId = $product->get_id();
        $order = null;

        try {
            $created = OSH_Orders::createManual([
                'product_id' => $productId,
                'qty' => 1,
                'source' => 'telegram',
                'status' => 'processing',
                'customer' => 'PHPUnit Reliability',
            ]);
            $this->assertTrue((bool) ($created['ok'] ?? false), (string) ($created['error'] ?? ''));
            $order = wc_get_order((int) ($created['order_id'] ?? 0));
            $this->assertInstanceOf(WC_Order::class, $order);
            $this->assertSame('processing', $order->get_status());
            $this->assertSame('telegram', OSH_Orders::source($order));
            $this->assertSame(4, (int) wc_get_product($productId)->get_stock_quantity());

            $hposEnabled = class_exists(OrderUtil::class) && OrderUtil::custom_orders_table_usage_is_enabled();
            if ($hposEnabled) {
                $this->assertSame(
                    '',
                    (string) get_post_meta($order->get_id(), '_osh_order_source', true),
                    'HPOS order source must be stored through CRUD meta, not postmeta'
                );
            }

            $createdAt = $order->get_date_created();
            $this->assertNotNull($createdAt);
            $orderDate = wp_date('Y-m-d', $createdAt->getTimestamp());
            $report = OSH_Reports::salesReport($orderDate, $orderDate);
            $this->assertTrue((bool) ($report['ok'] ?? false), (string) ($report['error'] ?? ''));
            $currency = strtoupper((string) $order->get_currency());
            $this->assertArrayHasKey($currency, (array) ($report['currencies'] ?? []));
            $this->assertGreaterThanOrEqual((float) $order->get_total(), (float) $report['currencies'][$currency]['gross']);
            $this->assertGreaterThanOrEqual(1, (int) ($report['sources']['telegram']['orders'] ?? 0));

            $_GET = ['page' => 'osh-orders', 'source' => 'telegram'];
            ob_start();
            OSH_Plugin::pageOrders();
            $html = (string) ob_get_clean();
            $this->assertStringContainsString('#' . $order->get_order_number(), $html);
            $this->assertStringContainsString('تلگرام', $html);
            $this->assertStringNotContainsString('Warning:', $html);
        } finally {
            $_GET = $oldGet;
            if ($order) {
                $orderId = $order->get_id();
                $this->deleteOrder($order);
                $wpdb->delete($reservations, ['order_id' => $orderId]);
                $wpdb->delete($ledger, ['order_id' => $orderId]);
            }
            $wpdb->delete($reservations, ['product_id' => $productId]);
            $wpdb->delete($ledger, ['product_id' => $productId]);
            $wpdb->delete($inventory, ['product_id' => $productId]);
            $this->deleteProduct($productId);
        }
    }

    public function test_empty_invalid_and_transport_failures_are_unknown_without_retry(): void
    {
        global $wpdb;
        $jobs = OSH_Plugin::table('jobs');
        $snapshot = $this->channelSnapshot('telegram');
        $jobIds = [];
        $productIds = [];
        $mode = '';
        $calls = 0;

        $mock = static function ($pre, $args, $url) use (&$mode, &$calls) {
            if (strpos((string) $url, 'https://api.telegram.org/') !== 0) {
                return $pre;
            }
            $calls++;
            if ($mode === 'timeout') {
                return new WP_Error('http_request_failed', 'cURL error 28: Operation timed out');
            }
            if ($mode === 'empty_reply') {
                return new WP_Error('http_request_failed', 'cURL error 52: Empty reply from server');
            }
            if ($mode === 'reset') {
                return new WP_Error('http_request_failed', 'cURL error 56: Recv failure: Connection reset by peer');
            }
            if ($mode === 'refused') {
                return new WP_Error('http_request_failed', 'cURL error 7: Failed to connect: Connection refused');
            }
            if ($mode === 'empty_200') {
                return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => '', 'headers' => [], 'cookies' => []];
            }
            if ($mode === 'invalid_200') {
                return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => 'not-json 123456:PHPUNITTOKEN', 'headers' => [], 'cookies' => []];
            }
            if ($mode === 'no_code') {
                return ['response' => ['code' => 0, 'message' => ''], 'body' => '', 'headers' => [], 'cookies' => []];
            }
            if ($mode === '408') {
                return ['response' => ['code' => 408, 'message' => 'Request Timeout'], 'body' => '', 'headers' => [], 'cookies' => []];
            }
            if ($mode === '503') {
                return ['response' => ['code' => 503, 'message' => 'Service Unavailable'], 'body' => 'a' . str_repeat('😀', 200), 'headers' => [], 'cookies' => []];
            }
            return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 1]]), 'headers' => [], 'cookies' => []];
        };
        add_filter('pre_http_request', $mock, 10, 3);

        try {
            $this->configureChannel('telegram', '123456:PHPUNITTOKEN', '999');
            $cases = ['empty_200', 'invalid_200', 'no_code', 'timeout', 'empty_reply', 'reset', 'refused', '408', '503'];
            foreach ($cases as $index => $case) {
                $productId = $this->publishableProduct('Error ' . $index);
                $productIds[] = $productId;
                $mode = $case;
                $calls = 0;

                $jobId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $productId], 'publish:telegram:' . $productId);
                $this->assertGreaterThan(0, $jobId);
                $jobIds[] = $jobId;
                OSH_Plugin::processJob($jobId);

                $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
                $state = OSH_Channel_State::get($productId, 0, 'telegram');
                $this->assertSame('unknown', $job->status, $case);
                $this->assertSame(1, (int) $job->attempts, $case);
                $this->assertNull($job->next_attempt_at, $case);
                $this->assertSame(1, $calls, $case);
                $this->assertSame('unknown', $state->state, $case);

                if ($case === 'invalid_200') {
                    $this->assertStringContainsString('[REDACTED]', (string) $job->error);
                    $this->assertStringNotContainsString('PHPUNITTOKEN', (string) $job->error);
                }
                if ($case === '503') {
                    $this->assertStringContainsString('HTTP 503', (string) $job->error);
                    $this->assertSame(1, preg_match('//u', (string) $job->error), 'snippet must remain valid UTF-8');
                    $this->assertStringContainsString('😀', (string) $job->error);
                }
                if ($case === 'empty_200' || $case === 'no_code') {
                    $this->assertStringContainsString('نامشخص', (string) $job->error);
                }

                OSH_Plugin::processJob($jobId);
                $this->assertSame(1, $calls, $case . ' unknown job must not be resent automatically');
            }
        } finally {
            remove_all_filters('pre_http_request');
            $this->restoreChannel('telegram', $snapshot);
            foreach ($jobIds as $jobId) {
                $this->deleteJobRow($jobId);
            }
            $this->cleanupProducts($productIds);
        }
    }

    public function test_api_error_envelopes_keep_failed_retryable_and_ambiguous_outcomes_distinct(): void
    {
        global $wpdb;
        $jobs = OSH_Plugin::table('jobs');
        $snapshot = $this->channelSnapshot('telegram');
        $jobIds = [];
        $productIds = [];
        $response = [];
        $calls = 0;

        $mock = static function ($pre, $args, $url) use (&$response, &$calls) {
            if (strpos((string) $url, 'https://api.telegram.org/') !== 0) {
                return $pre;
            }
            $calls++;
            return $response;
        };
        add_filter('pre_http_request', $mock, 10, 3);

        try {
            $this->configureChannel('telegram', '123456:PHPUNITTOKEN', '999');

            $definiteProduct = $this->publishableProduct('Api400');
            $productIds[] = $definiteProduct;
            $response = ['response' => ['code' => 200, 'message' => 'OK'], 'body' => wp_json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found']), 'headers' => [], 'cookies' => []];
            $calls = 0;
            $definiteId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $definiteProduct], 'publish:telegram:' . $definiteProduct);
            $jobIds[] = $definiteId;
            OSH_Plugin::processJob($definiteId);
            $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $definiteId));
            $this->assertSame('failed', $job->status);
            $this->assertSame(1, $calls);
            $this->assertNull($job->next_attempt_at);
            $this->assertStringContainsString('HTTP 200', (string) $job->error);
            $this->assertStringContainsString('chat not found', (string) $job->error);

            $ambiguousProduct = $this->publishableProduct('Api500');
            $productIds[] = $ambiguousProduct;
            $response = ['response' => ['code' => 200, 'message' => 'OK'], 'body' => wp_json_encode(['ok' => false, 'error_code' => 500, 'description' => 'Internal error']), 'headers' => [], 'cookies' => []];
            $calls = 0;
            $ambiguousId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $ambiguousProduct], 'publish:telegram:' . $ambiguousProduct);
            $jobIds[] = $ambiguousId;
            OSH_Plugin::processJob($ambiguousId);
            $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $ambiguousId));
            $this->assertSame('unknown', $job->status);
            $this->assertSame(1, $calls);
            $this->assertNull($job->next_attempt_at);

            $retryProduct = $this->publishableProduct('Api429');
            $productIds[] = $retryProduct;
            $response = ['response' => ['code' => 200, 'message' => 'OK'], 'body' => wp_json_encode(['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 3]]), 'headers' => [], 'cookies' => []];
            $calls = 0;
            $before = time();
            $retryId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $retryProduct], 'publish:telegram:' . $retryProduct);
            $jobIds[] = $retryId;
            OSH_Plugin::processJob($retryId);
            $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $retryId));
            $this->assertSame('pending', $job->status);
            $this->assertSame(1, $calls);
            $this->assertNotNull($job->next_attempt_at);
            $due = OSH_Utils::toTimestamp((string) $job->next_attempt_at, wp_timezone());
            $this->assertNotNull($due);
            $this->assertGreaterThanOrEqual($before + 2, $due);
            $this->assertLessThanOrEqual($before + 5, $due);
            OSH_Plugin::processJob($retryId);
            $this->assertSame(1, $calls, 'a pending rate-limited job must not run before its retry time');

            $headerProduct = $this->publishableProduct('Api429Header');
            $productIds[] = $headerProduct;
            $response = ['response' => ['code' => 429, 'message' => 'Too Many Requests'], 'body' => wp_json_encode(['ok' => false, 'description' => 'Too Many Requests']), 'headers' => ['retry-after' => '12'], 'cookies' => []];
            $calls = 0;
            $before = time();
            $headerId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $headerProduct], 'publish:telegram:' . $headerProduct);
            $jobIds[] = $headerId;
            OSH_Plugin::processJob($headerId);
            $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $headerId));
            $this->assertSame('pending', $job->status);
            $this->assertSame(1, $calls);
            $due = OSH_Utils::toTimestamp((string) $job->next_attempt_at, wp_timezone());
            $this->assertNotNull($due);
            $this->assertGreaterThanOrEqual($before + 11, $due);
            $this->assertLessThanOrEqual($before + 14, $due);

            $headerOnlyProduct = $this->publishableProduct('Api429HeaderOnly');
            $productIds[] = $headerOnlyProduct;
            $response = ['response' => ['code' => 429, 'message' => 'Too Many Requests'], 'body' => 'gateway page', 'headers' => ['retry-after' => ['9']], 'cookies' => []];
            $calls = 0;
            $before = time();
            $headerOnlyId = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $headerOnlyProduct], 'publish:telegram:' . $headerOnlyProduct);
            $jobIds[] = $headerOnlyId;
            OSH_Plugin::processJob($headerOnlyId);
            $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $headerOnlyId));
            $this->assertSame('pending', $job->status);
            $this->assertSame(1, $calls);
            $due = OSH_Utils::toTimestamp((string) $job->next_attempt_at, wp_timezone());
            $this->assertNotNull($due);
            $this->assertGreaterThanOrEqual($before + 8, $due);
            $this->assertLessThanOrEqual($before + 11, $due);
        } finally {
            remove_all_filters('pre_http_request');
            $this->restoreChannel('telegram', $snapshot);
            foreach ($jobIds as $jobId) {
                $this->deleteJobRow($jobId);
            }
            $this->cleanupProducts($productIds);
        }
    }

    private function publishableProduct(string $label): int
    {
        global $wpdb;
        $product = $this->makeProduct([
            'name' => 'OSH7 ' . $label . ' ' . wp_generate_password(4, false),
            'stock' => 4,
        ]);
        $wpdb->replace(OSH_Plugin::table('channel_prices'), [
            'product_id' => $product->get_id(),
            'variation_id' => 0,
            'channel_key' => 'telegram',
            'price' => 90000,
            'rule_id' => 0,
            'owner_type' => 'manual',
            'owner_id' => 0,
            'updated_at' => current_time('mysql'),
        ]);
        return $product->get_id();
    }

    private function cleanupProducts(array $productIds): void
    {
        global $wpdb;
        $states = OSH_Plugin::table('channel_product_state');
        $prices = OSH_Plugin::table('channel_prices');
        foreach (array_unique($productIds) as $productId) {
            $wpdb->delete($states, ['product_id' => $productId]);
            $wpdb->delete($prices, ['product_id' => $productId]);
            $this->deleteProduct($productId);
        }
    }
}
