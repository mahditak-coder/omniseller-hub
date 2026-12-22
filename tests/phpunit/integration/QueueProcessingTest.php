<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use OSH_Admin_Channels;
use OSH_Batches;
use OSH_Channel_State;
use OSH_Plugin;
use OSH_Operations;
use OSH_Queue;
use OSH_Tasks;

/** P0 queues: atomic job claims, retries, dead letters, idempotency and resumable tasks. */
final class QueueProcessingTest extends OshIntegrationTestCase
{
    public function test_channel_job_retriers_then_succeeds_without_duplicate_send(): void
    {
        global $wpdb;
        $jobs = OSH_Plugin::table('jobs');
        $prices = OSH_Plugin::table('channel_prices');
        $states = OSH_Plugin::table('channel_product_state');
        $telegramSnapshot = $this->channelSnapshot('telegram');
        $jobIds = [];
        $productId = 0;
        $calls = 0;

        try {
            $this->configureChannel('telegram', '123456:PHPUNITTOKEN', '999');
            $product = $this->makeProduct(['stock' => 6]);
            $productId = $product->get_id();
            $wpdb->replace($prices, [
                'product_id' => $productId,
                'variation_id' => 0,
                'channel_key' => 'telegram',
                'price' => 90000,
                'rule_id' => 0,
                'owner_type' => 'manual',
                'owner_id' => 0,
                'updated_at' => current_time('mysql'),
            ]);

            $fake429 = static function ($pre, $args) use (&$calls) {
                $calls++;
                return [
                    'response' => ['code' => 429, 'message' => 'Too Many Requests'],
                    'body' => wp_json_encode(['ok' => false, 'parameters' => ['retry_after' => 1]]),
                    'headers' => [],
                    'cookies' => [],
                ];
            };
            add_filter('pre_http_request', $fake429, 10, 3);
            $jobId = (int) OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $productId]);
            $jobIds[] = $jobId;
            $this->assertGreaterThan(0, $jobId);
            OSH_Plugin::processJob($jobId);
            $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $this->assertSame('pending', $job->status);
            $this->assertSame(1, (int) $job->attempts);
            $this->assertNotNull($job->next_attempt_at);
            $this->assertSame(1, $calls);
            remove_filter('pre_http_request', $fake429, 10);

            $wpdb->update($jobs, ['next_attempt_at' => wp_date('Y-m-d H:i:s', time() - 5)], ['id' => $jobId]);
            $successCalls = 0;
            $fake200 = static function ($pre, $args) use (&$successCalls) {
                $successCalls++;
                return [
                    'response' => ['code' => 200, 'message' => 'OK'],
                    'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 4242]]),
                    'headers' => [],
                    'cookies' => [],
                ];
            };
            add_filter('pre_http_request', $fake200, 10, 3);
            OSH_Plugin::processJob($jobId);
            $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $this->assertSame('done', $job->status);
            $this->assertSame('4242', $job->external_id);
            $this->assertSame(1, $successCalls);

            OSH_Plugin::processJob($jobId);
            $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $this->assertSame('done', $job->status);
            $this->assertSame(2, (int) $job->attempts, 'a successful job must never be sent or claimed again');
            $this->assertSame(1, $successCalls);

            $unknownId = (int) OSH_Plugin::enqueue('telegram', 'unknown_action');
            $jobIds[] = $unknownId;
            OSH_Plugin::processJob($unknownId);
            $unknown = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $unknownId));
            $this->assertSame('failed', $unknown->status);
            $this->assertStringContainsString('اقدام ناشناخته', (string) $unknown->error);
        } finally {
            remove_all_filters('pre_http_request');
            $this->restoreChannel('telegram', $telegramSnapshot);
            foreach (array_unique($jobIds) as $jobId) {
                $this->deleteJobRow($jobId);
            }
            if ($productId > 0) {
                $wpdb->delete($states, ['product_id' => $productId]);
                $wpdb->delete($prices, ['product_id' => $productId]);
                $this->deleteProduct($productId);
            }
        }
    }

    public function test_publish_state_write_failure_stays_unknown_and_blocks_duplicate_publish(): void
    {
        global $wpdb;
        $jobs = OSH_Plugin::table('jobs');
        $states = OSH_Plugin::table('channel_product_state');
        $prices = OSH_Plugin::table('channel_prices');
        $channelSnapshot = $this->channelSnapshot('telegram');
        $verificationSnapshot = get_option('osh_telegram_verification', null);
        $jobIds = [];
        $productId = 0;
        $sendCalls = 0;
        $failedStateWrites = 0;
        $stateTable = OSH_Plugin::table('channel_product_state');
        $suppressErrors = $wpdb->suppress_errors(true);
        $stateWriteFailure = static function (string $query) use ($stateTable, &$failedStateWrites): string {
            if (stripos($query, 'INSERT INTO') === 0 && stripos($query, $stateTable) !== false) {
                $failedStateWrites++;
                return 'INSERT INTO osh_intentionally_missing_channel_state (id) VALUES (1)';
            }
            return $query;
        };
        $fakeTelegram = static function ($pre, $args, $url) use (&$sendCalls) {
            if ($pre !== false) {
                return $pre;
            }
            if (!is_string($url) || !str_contains($url, '/bot')) {
                return new \WP_Error('osh_test_unexpected_http', 'Unexpected outbound HTTP request blocked in integration test.');
            }
            $sendCalls++;
            return [
                'response' => ['code' => 200, 'message' => 'OK'],
                'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 5151]]),
                'headers' => [],
                'cookies' => [],
            ];
        };

        try {
            $token = '123456:PHPUNIT-STATE-WRITE-FAILURE';
            $chat = '999';
            $this->configureChannel('telegram', $token, $chat);
            update_option('osh_telegram_verification', [
                'fingerprint' => hash('sha256', 'telegram|' . $token . '|' . $chat),
                'verified_at' => time(),
                'access_verified' => true,
            ], false);
            $product = $this->makeProduct(['stock' => 4]);
            $productId = $product->get_id();
            $wpdb->replace($prices, [
                'product_id' => $productId,
                'variation_id' => 0,
                'channel_key' => 'telegram',
                'price' => 90000,
                'rule_id' => 0,
                'owner_type' => 'manual',
                'owner_id' => 0,
                'updated_at' => current_time('mysql'),
            ]);
            $dedupeKey = 'publish:telegram:' . $productId;
            $jobId = (int) OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $productId], $dedupeKey);
            $jobIds[] = $jobId;
            $this->assertGreaterThan(0, $jobId);

            add_filter('query', $stateWriteFailure, 999);
            add_filter('pre_http_request', $fakeTelegram, 10, 3);
            OSH_Plugin::processJob($jobId);
            $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $state = OSH_Channel_State::get($productId, 0, 'telegram');
            $gate = OSH_Admin_Channels::publishGate('telegram', $productId);

            $this->assertSame(1, $sendCalls, 'the publish HTTP call is stubbed and must happen exactly once; job=' . wp_json_encode(['status' => $job->status ?? null, 'error' => $job->error ?? null]));
            $this->assertSame(1, $failedStateWrites, 'the test must force the channel-state insert to fail');
            $this->assertSame('unknown', $job->status, 'a successful remote send without durable local state must require reconciliation');
            $this->assertSame('5151', $job->external_id, 'retain the remote id for safe reconciliation');
            $this->assertSame($dedupeKey, $job->active_dedupe_key, 'keep the publish dedupe lease while state is unresolved');
            $this->assertNull($state);
            $this->assertFalse($gate['ok'], 'a missing channel-state row must not reopen the publish gate while an unresolved job exists');

            $reconcile = OSH_Queue::reconcileJob($jobId, 'sent', '5151', 'state table remains unavailable');
            $jobAfterFailedReconcile = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $this->assertFalse($reconcile['ok'], 'reconciliation must report failure if channel state still cannot be saved');
            $this->assertSame('unknown', $jobAfterFailedReconcile->status);
            $this->assertSame($dedupeKey, $jobAfterFailedReconcile->active_dedupe_key);
            $this->assertFalse(OSH_Admin_Channels::publishGate('telegram', $productId)['ok']);

            remove_filter('query', $stateWriteFailure, 999);
            $recovered = OSH_Queue::reconcileJob($jobId, 'sent', '5151', 'verified after storage recovered');
            $stateAfterRecovery = OSH_Channel_State::get($productId, 0, 'telegram');
            $jobAfterRecovery = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $this->assertTrue($recovered['ok']);
            $this->assertSame('done', $jobAfterRecovery->status);
            $this->assertSame('published', $stateAfterRecovery->state);
            $this->assertSame('5151', $stateAfterRecovery->remote_id);
            $this->assertFalse(OSH_Admin_Channels::publishGate('telegram', $productId)['ok']);
            OSH_Plugin::processJob($jobId);
            $this->assertSame(1, $sendCalls, 'reprocessing an unresolved/completed job must not send a duplicate');
        } finally {
            remove_filter('query', $stateWriteFailure, 999);
            remove_filter('pre_http_request', $fakeTelegram, 10);
            $wpdb->suppress_errors($suppressErrors);
            if ($verificationSnapshot === null) {
                delete_option('osh_telegram_verification');
            } else {
                update_option('osh_telegram_verification', $verificationSnapshot, false);
            }
            $this->restoreChannel('telegram', $channelSnapshot);
            foreach (array_unique($jobIds) as $jobId) {
                $this->deleteJobRow($jobId);
            }
            if ($productId > 0) {
                $wpdb->delete($states, ['product_id' => $productId]);
                $wpdb->delete($prices, ['product_id' => $productId]);
                $this->deleteProduct($productId);
            }
        }
    }

    public function test_successful_send_with_product_disappearing_stays_unknown_and_blocks_republish(): void
    {
        global $wpdb;
        $jobs = OSH_Plugin::table('jobs');
        $states = OSH_Plugin::table('channel_product_state');
        $prices = OSH_Plugin::table('channel_prices');
        $channelSnapshot = $this->channelSnapshot('telegram');
        $verificationSnapshot = get_option('osh_telegram_verification', null);
        $productId = 0;
        $jobId = 0;
        $sendCalls = 0;
        $deleteProductAfterSend = static function ($pre, $args, $url) use (&$productId, &$sendCalls) {
            if ($pre !== false) {
                return $pre;
            }
            if (!is_string($url) || !str_contains($url, '/bot')) {
                return new \WP_Error('osh_test_unexpected_http', 'Unexpected outbound HTTP request blocked in integration test.');
            }
            $sendCalls++;
            if ($productId > 0) {
                wp_delete_post($productId, true);
            }
            return [
                'response' => ['code' => 200, 'message' => 'OK'],
                'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 6161]]),
                'headers' => [],
                'cookies' => [],
            ];
        };

        try {
            $token = '123456:PHPUNIT-MISSING-PRODUCT';
            $chat = '999';
            $this->configureChannel('telegram', $token, $chat);
            update_option('osh_telegram_verification', [
                'fingerprint' => hash('sha256', 'telegram|' . $token . '|' . $chat),
                'verified_at' => time(),
                'access_verified' => true,
            ], false);
            $product = $this->makeProduct(['stock' => 4]);
            $productId = $product->get_id();
            $wpdb->replace($prices, [
                'product_id' => $productId,
                'variation_id' => 0,
                'channel_key' => 'telegram',
                'price' => 90000,
                'rule_id' => 0,
                'owner_type' => 'manual',
                'owner_id' => 0,
                'updated_at' => current_time('mysql'),
            ]);
            $dedupeKey = 'publish:telegram:' . $productId;
            $jobId = (int) OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $productId], $dedupeKey);
            $this->assertGreaterThan(0, $jobId);

            add_filter('pre_http_request', $deleteProductAfterSend, 10, 3);
            OSH_Plugin::processJob($jobId);
            $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $this->assertSame(1, $sendCalls, 'the only send is intercepted by the HTTP mock');
            $this->assertFalse((bool) get_post($productId), 'the product disappears during the mocked network call');
            $this->assertSame('unknown', $job->status);
            $this->assertSame('6161', $job->external_id);
            $this->assertSame($dedupeKey, $job->active_dedupe_key);
            $this->assertNull(OSH_Channel_State::get($productId, 0, 'telegram'));
            $this->assertFalse(OSH_Admin_Channels::publishGate('telegram', $productId)['ok']);

            $reconcile = OSH_Queue::reconcileJob($jobId, 'sent', '6161', 'product no longer exists');
            $afterReconcile = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $this->assertFalse($reconcile['ok'], 'cannot finalize a sent job without durable product/channel state');
            $this->assertSame('unknown', $afterReconcile->status);
            $this->assertSame('6161', $afterReconcile->external_id);
            $this->assertSame($dedupeKey, $afterReconcile->active_dedupe_key);
            $this->assertFalse(OSH_Admin_Channels::publishGate('telegram', $productId)['ok']);
        } finally {
            remove_filter('pre_http_request', $deleteProductAfterSend, 10);
            if ($verificationSnapshot === null) {
                delete_option('osh_telegram_verification');
            } else {
                update_option('osh_telegram_verification', $verificationSnapshot, false);
            }
            $this->restoreChannel('telegram', $channelSnapshot);
            if ($jobId > 0) {
                $this->deleteJobRow($jobId);
            }
            if ($productId > 0) {
                $wpdb->delete($states, ['product_id' => $productId]);
                $wpdb->delete($prices, ['product_id' => $productId]);
                $wpdb->delete($wpdb->postmeta, ['post_id' => $productId]);
                $this->deleteProduct($productId);
            }
        }
    }

    public function test_unpublish_dedupe_release_failure_has_safe_manual_recovery(): void
    {
        global $wpdb;
        $jobs = OSH_Plugin::table('jobs');
        $states = OSH_Plugin::table('channel_product_state');
        $channelSnapshot = $this->channelSnapshot('telegram');
        $verificationSnapshot = get_option('osh_telegram_verification', null);
        $productId = 0;
        $jobId = 0;
        $sendCalls = 0;
        $failedFinalizationWrites = 0;
        $finalizationQueries = [];
        $suppressErrors = $wpdb->suppress_errors(true);
        $failFinalizationWrites = static function (string $query) use ($jobs, &$failedFinalizationWrites, &$finalizationQueries): string {
            if (stripos($query, $jobs) === false) {
                return $query;
            }
            if (stripos($query, 'active_dedupe_key') !== false || stripos($query, "status = 'unknown'") !== false) {
                $finalizationQueries[] = $query;
            }
            if ((stripos($query, 'active_dedupe_key') !== false && stripos($query, 'NULL') !== false) || preg_match("/SET\\s+`?status`?\\s*=\\s*'unknown'/i", $query)) {
                $failedFinalizationWrites++;
                return 'UPDATE osh_intentionally_missing_queue_table SET status = \'unknown\'';
            }
            return $query;
        };
        $fakeTelegram = static function ($pre, $args, $url) use (&$sendCalls) {
            if ($pre !== false) {
                return $pre;
            }
            if (!is_string($url) || !str_contains($url, '/bot')) {
                return new \WP_Error('osh_test_unexpected_http', 'Unexpected outbound HTTP request blocked in integration test.');
            }
            $sendCalls++;
            return [
                'response' => ['code' => 200, 'message' => 'OK'],
                'body' => wp_json_encode(['ok' => true, 'result' => true]),
                'headers' => [],
                'cookies' => [],
            ];
        };

        try {
            $token = '123456:PHPUNIT-DEDUPE-RELEASE-FAILURE';
            $chat = '999';
            $this->configureChannel('telegram', $token, $chat);
            update_option('osh_telegram_verification', [
                'fingerprint' => hash('sha256', 'telegram|' . $token . '|' . $chat),
                'verified_at' => time(),
                'access_verified' => true,
            ], false);
            $product = $this->makeProduct(['stock' => 4]);
            $productId = $product->get_id();
            OSH_Channel_State::record($productId, 0, 'telegram', 'published', [
                'remote_id' => '777',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint($product, 'telegram'),
            ]);
            $dedupeKey = 'unpublish:telegram:' . $productId;
            $jobId = (int) OSH_Plugin::enqueue('telegram', 'unpublish_product', [
                'product_id' => $productId,
                'remote_id' => '777',
            ], $dedupeKey);
            $this->assertGreaterThan(0, $jobId);

            add_filter('query', $failFinalizationWrites, 999);
            add_filter('pre_http_request', $fakeTelegram, 10, 3);
            OSH_Plugin::processJob($jobId);
            $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $state = OSH_Channel_State::get($productId, 0, 'telegram');
            $this->assertSame(1, $sendCalls, 'the delete call is intercepted by the HTTP mock');
            $this->assertSame(2, $failedFinalizationWrites, 'both lease release and fallback status update are forced to fail; queries=' . wp_json_encode($finalizationQueries));
            $this->assertSame('done', $job->status);
            $this->assertSame($dedupeKey, $job->active_dedupe_key);
            $this->assertSame('unpublished', $state->state);
            $this->assertTrue(OSH_Admin_Channels::publishGate('telegram', $productId)['ok'], 'durable unpublished state must make a stale completed lease recoverable, not permanently block republish');

            $operations = OSH_Operations::list(['kind' => 'job', 'status' => 'unknown'], 100);
            $operation = null;
            foreach ($operations['rows'] as $row) {
                if ((int) $row->ref === $jobId) {
                    $operation = $row;
                    break;
                }
            }
            $this->assertNotNull($operation, 'stale completed lease must be surfaced as unknown in the operations UI');
            $this->assertSame('unknown', $operation->raw_status);

            remove_filter('query', $failFinalizationWrites, 999);
            $reconciled = OSH_Queue::reconcileJob($jobId, 'sent', '777', 'confirmed deleted; release stale lease');
            $recoveredJob = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $this->assertTrue($reconciled['ok'], 'manual reconciliation can clear a completed job lease without resending');
            $this->assertSame('done', $recoveredJob->status);
            $this->assertNull($recoveredJob->active_dedupe_key);
            $this->assertTrue(OSH_Admin_Channels::publishGate('telegram', $productId)['ok']);
            $this->assertSame(1, $sendCalls, 'reconciliation must not call Telegram again');
        } finally {
            remove_filter('query', $failFinalizationWrites, 999);
            remove_filter('pre_http_request', $fakeTelegram, 10);
            $wpdb->suppress_errors($suppressErrors);
            if ($verificationSnapshot === null) {
                delete_option('osh_telegram_verification');
            } else {
                update_option('osh_telegram_verification', $verificationSnapshot, false);
            }
            $this->restoreChannel('telegram', $channelSnapshot);
            if ($jobId > 0) {
                $this->deleteJobRow($jobId);
            }
            if ($productId > 0) {
                $wpdb->delete($states, ['product_id' => $productId]);
                $this->deleteProduct($productId);
            }
        }
    }

    public function test_reconciling_stale_unpublish_lease_keeps_newer_published_state(): void
    {
        global $wpdb;
        $jobs = OSH_Plugin::table('jobs');
        $states = OSH_Plugin::table('channel_product_state');
        $channelSnapshot = $this->channelSnapshot('telegram');
        $verificationSnapshot = get_option('osh_telegram_verification', null);
        $productId = 0;
        $jobId = 0;
        $newerJobId = 0;
        $sendCalls = 0;
        $suppressErrors = $wpdb->suppress_errors(true);
        $failFinalizationWrites = static function (string $query) use ($jobs): string {
            if (stripos($query, $jobs) === false) {
                return $query;
            }
            if ((stripos($query, 'active_dedupe_key') !== false && stripos($query, 'NULL') !== false) || preg_match("/SET\\s+`?status`?\\s*=\\s*'unknown'/i", $query)) {
                return 'UPDATE osh_intentionally_missing_queue_table SET status = \'unknown\'';
            }
            return $query;
        };
        $fakeTelegram = static function ($pre, $args, $url) use (&$sendCalls) {
            if ($pre !== false) {
                return $pre;
            }
            if (!is_string($url) || !str_contains($url, '/bot')) {
                return new \WP_Error('osh_test_unexpected_http', 'Unexpected outbound HTTP request blocked in integration test.');
            }
            $sendCalls++;
            return [
                'response' => ['code' => 200, 'message' => 'OK'],
                'body' => wp_json_encode(['ok' => true, 'result' => true]),
                'headers' => [],
                'cookies' => [],
            ];
        };

        try {
            $token = '123456:PHPUNIT-STALE-LEASE-NEWER-STATE';
            $chat = '999';
            $this->configureChannel('telegram', $token, $chat);
            update_option('osh_telegram_verification', [
                'fingerprint' => hash('sha256', 'telegram|' . $token . '|' . $chat),
                'verified_at' => time(),
                'access_verified' => true,
            ], false);
            $product = $this->makeProduct(['stock' => 4]);
            $productId = $product->get_id();
            OSH_Channel_State::record($productId, 0, 'telegram', 'published', [
                'remote_id' => '777',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint($product, 'telegram'),
            ]);
            $jobId = (int) OSH_Plugin::enqueue('telegram', 'unpublish_product', [
                'product_id' => $productId,
                'remote_id' => '777',
            ], 'unpublish:telegram:' . $productId);
            $this->assertGreaterThan(0, $jobId);

            add_filter('query', $failFinalizationWrites, 999);
            add_filter('pre_http_request', $fakeTelegram, 10, 3);
            OSH_Plugin::processJob($jobId);
            $staleJob = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $this->assertSame('done', $staleJob->status);
            $this->assertSame('unpublish:telegram:' . $productId, $staleJob->active_dedupe_key);
            $this->assertSame('unpublished', OSH_Channel_State::get($productId, 0, 'telegram')->state);
            remove_filter('query', $failFinalizationWrites, 999);

            // A newer publish finished after this stale unpublish lease; its
            // published state (888) must survive reconciling the old job.
            $newerJobId = (int) OSH_Plugin::enqueue('telegram', 'publish_product', [
                'product_id' => $productId,
            ], 'publish:telegram:' . $productId);
            $this->assertGreaterThan($jobId, $newerJobId);
            $wpdb->update($jobs, ['status' => 'done', 'active_dedupe_key' => null, 'updated_at' => current_time('mysql')], ['id' => $newerJobId]);
            OSH_Channel_State::record($productId, 0, 'telegram', 'published', [
                'remote_id' => '888',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint($product, 'telegram'),
            ]);

            $reconciled = OSH_Queue::reconcileJob($jobId, 'sent', '777', 'stale lease cleanup after newer publish');
            $staleAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $stateAfter = OSH_Channel_State::get($productId, 0, 'telegram');
            $gate = OSH_Admin_Channels::publishGate('telegram', $productId);
            $this->assertTrue($reconciled['ok']);
            $this->assertNull($staleAfter->active_dedupe_key, 'the stale lease must still be released');
            $this->assertSame('published', $stateAfter->state, 'reconciling an older job must not overwrite newer state');
            $this->assertSame('888', (string) $stateAfter->remote_id);
            $this->assertFalse($gate['ok'], 'a duplicate publish must stay blocked while the newer message exists');
            $this->assertSame('already_published', $gate['code']);
            $this->assertSame(1, $sendCalls, 'reconciliation must not call Telegram again');
        } finally {
            remove_filter('query', $failFinalizationWrites, 999);
            remove_filter('pre_http_request', $fakeTelegram, 10);
            $wpdb->suppress_errors($suppressErrors);
            if ($verificationSnapshot === null) {
                delete_option('osh_telegram_verification');
            } else {
                update_option('osh_telegram_verification', $verificationSnapshot, false);
            }
            $this->restoreChannel('telegram', $channelSnapshot);
            foreach ([$jobId, $newerJobId] as $cleanupJobId) {
                if ($cleanupJobId > 0) {
                    $this->deleteJobRow($cleanupJobId);
                }
            }
            if ($productId > 0) {
                $wpdb->delete($states, ['product_id' => $productId]);
                $this->deleteProduct($productId);
            }
        }
    }

    public function test_batch_retries_dead_letters_and_never_duplicates_history(): void
    {
        global $wpdb;
        $batches = OSH_Plugin::table('batches');
        $items = OSH_Plugin::table('batch_items');
        $history = OSH_Plugin::table('price_history');
        $batchId = '';
        $productIds = [];
        $productA = $this->makeProduct(['stock' => 5, 'regular_price' => 100000]);
        $productB = $this->makeProduct(['stock' => 5, 'regular_price' => 120000]);
        $a = $productA->get_id();
        $b = $productB->get_id();
        $productIds = [$a, $b];
        $oldA = (float) $productA->get_regular_price();
        $oldB = (float) $productB->get_regular_price();

        add_filter('osh_batch_max_attempts', static fn () => 2);
        add_filter('osh_batch_backoff', static fn () => [0]);
        try {
            $batchId = OSH_Batches::create('integration', [
                ['product_id' => $a, 'variation_id' => 0, 'new_price' => $oldA + 1000],
                ['product_id' => $b, 'variation_id' => 0, 'new_price' => $oldB + 2000],
                ['product_id' => 999999999, 'variation_id' => 0, 'new_price' => 5000],
            ]);
            $this->assertNotSame('', $batchId);

            $first = OSH_Batches::process($batchId);
            $this->assertSame(2, (int) ($first['success'] ?? 0));
            $this->assertSame(1, (int) ($first['retrying'] ?? 0));
            $this->assertSame($oldA + 1000, (float) wc_get_product($a)->get_regular_price());
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$history} WHERE batch_id = %s AND product_id = %d",
                $batchId,
                $a
            )));

            $second = OSH_Batches::process($batchId);
            $batch = OSH_Batches::get($batchId);
            $bad = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$items} WHERE batch_id = %s AND product_id = 999999999", $batchId));
            $this->assertSame('failed', $bad->status);
            $this->assertSame(2, (int) $bad->attempts);
            $this->assertSame('done', $batch->status);
            $this->assertSame(2, (int) $batch->success);
            $this->assertSame(1, (int) $batch->failed);
            $this->assertSame(3, (int) $batch->total);
            $this->assertSame(1, (int) ($second['failed'] ?? 0));

            $noop = OSH_Batches::process($batchId);
            $this->assertEmpty($noop['ok'] ?? false);
            $this->assertSame(2, (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$history} WHERE batch_id = %s", $batchId)));
        } finally {
            remove_all_filters('osh_batch_max_attempts');
            remove_all_filters('osh_batch_backoff');
            if ($batchId !== '') {
                OSH_Batches::cancel($batchId);
                $wpdb->delete($history, ['batch_id' => $batchId]);
                $wpdb->delete($items, ['batch_id' => $batchId]);
                $wpdb->delete($batches, ['id' => $batchId]);
            }
            foreach ($productIds as $productId) {
                $this->deleteProduct($productId);
            }
        }
    }

    public function test_durable_task_persists_cursor_recovers_stale_lease_and_never_replays(): void
    {
        global $wpdb;
        $rules = OSH_Plugin::table('rules');
        $tasks = OSH_Plugin::table('tasks');
        $termIds = [];
        $productIds = [];
        $ruleId = 0;
        $taskIds = [];
        $suffix = wp_generate_password(6, false);

        try {
            $term = wp_insert_term('OSH PHPUnit Task Cat ' . $suffix, 'product_cat');
            $this->assertNotWPError($term);
            $termId = (int) $term['term_id'];
            $termIds[] = $termId;
            for ($i = 0; $i < 3; $i++) {
                $p = $this->makeProduct(['stock' => 5]);
                $productIds[] = $p->get_id();
                wp_set_object_terms($p->get_id(), [$termId], 'product_cat');
            }
            $wpdb->insert($rules, [
                'name' => 'OSH PHPUnit Task Rule ' . $suffix,
                'channel_key' => 'telegram',
                'category_id' => $termId,
                'operator' => 'eq',
                'threshold' => -1,
                'action' => 'notify',
                'active' => 1,
                'created_at' => current_time('mysql'),
            ]);
            $ruleId = (int) $wpdb->insert_id;
            $this->assertGreaterThan(0, $ruleId);

            $taskId = OSH_Tasks::enqueue('automation_rule', ['rule_id' => $ruleId], 0);
            $this->assertNotSame('', $taskId);
            $taskIds[] = $taskId;

            $first = OSH_Tasks::process($taskId, 2);
            $row = OSH_Tasks::get($taskId);
            $this->assertTrue((bool) ($first['ok'] ?? false));
            $this->assertSame(2, (int) $first['processed']);
            $this->assertFalse((bool) $first['done']);
            $this->assertSame('pending', $row->status);
            $this->assertSame(2, (int) $row->processed);
            $payloadState = json_decode((string) $row->payload, true) ?: [];
            $this->assertGreaterThan(0, (int) ($payloadState['scan_cursor'] ?? 0));

            $second = OSH_Tasks::process($taskId, 2);
            $row = OSH_Tasks::get($taskId);
            $this->assertTrue((bool) ($second['ok'] ?? false));
            $this->assertSame(1, (int) $second['processed']);
            $this->assertTrue((bool) $second['done']);
            $this->assertSame('done', $row->status);
            $this->assertSame(3, (int) $row->processed);

            $late = OSH_Tasks::process($taskId, 2);
            $this->assertEmpty($late['ok'] ?? false);
            $this->assertSame(3, (int) OSH_Tasks::get($taskId)->processed);

            // Simulate a crashed worker with a stale running lease.
            $staleTask = OSH_Tasks::enqueue('automation_rule', ['rule_id' => $ruleId], 0);
            $this->assertNotSame('', $staleTask);
            $taskIds[] = $staleTask;
            $wpdb->update(
                $tasks,
                ['status' => 'running', 'updated_at' => wp_date('Y-m-d H:i:s', time() - 2000)],
                ['id' => $staleTask],
                ['%s', '%s'],
                ['%s']
            );
            $recovered = OSH_Tasks::recover();
            $row = OSH_Tasks::get($staleTask);
            $this->assertContains($staleTask, $recovered['recovered']);
            $this->assertSame('pending', $row->status);
            if (function_exists('as_has_scheduled_action')) {
                $this->assertNotFalse(as_has_scheduled_action('osh_process_task', [$staleTask], 'omniseller-hub'));
            }
        } finally {
            remove_all_filters('osh_task_max_attempts');
            remove_all_filters('osh_task_backoff');
            foreach (array_unique($taskIds) as $taskId) {
                $this->deleteTaskRow($taskId);
            }
            if ($ruleId > 0) {
                $wpdb->delete(OSH_Plugin::table('notifications'), ['rule_id' => $ruleId]);
                $wpdb->delete($rules, ['id' => $ruleId]);
                $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                    '_transient_osh_n_' . $ruleId . '_%',
                    '_transient_timeout_osh_n_' . $ruleId . '_%'
                ));
            }
            foreach (array_unique($productIds) as $productId) {
                $this->deleteProduct($productId);
            }
            foreach ($termIds as $termId) {
                wp_delete_term($termId, 'product_cat');
            }
        }
    }
}
