<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use OSH_Channel_State;
use OSH_Plugin;

/** P0 message deletion: Telegram/Bale deleteMessage, idempotency and guarded retry. */
final class MessageDeletionTest extends OshIntegrationTestCase
{
    public function test_deleting_published_product_deletes_telegram_message_once(): void
    {
        global $wpdb;
        $jobs = OSH_Plugin::table('jobs');
        $states = OSH_Plugin::table('channel_product_state');
        $telegramSnapshot = $this->channelSnapshot('telegram');
        $jobIds = [];
        $productId = 0;
        $requests = [];

        try {
            $this->configureChannel('telegram', '123456:PHPUNITTOKEN', '999');
            $product = $this->makeProduct(['stock' => 4]);
            $productId = $product->get_id();
            OSH_Channel_State::record($productId, 0, 'telegram', 'published', [
                'remote_id' => '4242',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint($product, 'telegram'),
            ]);
            $http = $this->captureHttp(200, ['ok' => true, 'result' => true], $requests);
            add_filter('pre_http_request', $http, 10, 3);

            $product->delete(true);
            $job = $this->latestDeleteJob('telegram', $productId);
            $this->assertNotNull($job, 'deleting a published product must queue an unpublish_product job');
            $jobIds[] = (int) $job->id;
            $this->assertSame('unpublish_product', $job->action);
            $this->assertStringContainsString('"remote_id":"4242"', (string) $job->payload);

            OSH_Plugin::processJob((int) $job->id);
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", (int) $job->id));
            $deleteCalls = array_values(array_filter($requests, static fn ($request) => str_ends_with($request['url'], '/deleteMessage')));
            $this->assertSame('done', $row->status);
            $this->assertNull($row->error);
            $this->assertSame('4242', $row->external_id);
            $this->assertCount(1, $deleteCalls);
            $this->assertStringContainsString('/bot123456:PHPUNITTOKEN/deleteMessage', $deleteCalls[0]['url']);
            $this->assertSame('999', (string) ($deleteCalls[0]['body']['chat_id'] ?? ''));
            $this->assertSame('4242', (string) ($deleteCalls[0]['body']['message_id'] ?? ''));
            $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$states} WHERE product_id = %d", $productId)));

            OSH_Plugin::processJob((int) $job->id);
            $afterRepeat = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", (int) $job->id));
            $deleteCallsAfter = array_values(array_filter($requests, static fn ($request) => str_ends_with($request['url'], '/deleteMessage')));
            $this->assertSame('done', $afterRepeat->status);
            $this->assertSame(1, (int) $afterRepeat->attempts);
            $this->assertCount(1, $deleteCallsAfter, 'a completed delete must never be sent twice');
        } finally {
            remove_all_filters('pre_http_request');
            $this->restoreChannel('telegram', $telegramSnapshot);
            foreach (array_unique($jobIds) as $jobId) {
                $this->deleteJobRow($jobId);
            }
            if ($productId > 0) {
                $wpdb->delete($states, ['product_id' => $productId]);
                $this->deleteProduct($productId);
            }
        }
    }

    public function test_never_published_product_creates_no_delete_job_or_http_call(): void
    {
        global $wpdb;
        $telegramSnapshot = $this->channelSnapshot('telegram');
        $productId = 0;
        $requests = [];

        try {
            $this->configureChannel('telegram', '123456:PHPUNITTOKEN', '999');
            $product = $this->makeProduct(['stock' => 1]);
            $productId = $product->get_id();
            $http = $this->captureHttp(200, ['ok' => true, 'result' => true], $requests);
            add_filter('pre_http_request', $http, 10, 3);

            $product->delete(true);
            $this->assertNull($this->latestDeleteJob('telegram', $productId));
            $this->assertSame([], $requests);
        } finally {
            remove_all_filters('pre_http_request');
            $this->restoreChannel('telegram', $telegramSnapshot);
            if ($productId > 0) {
                $this->deleteProduct($productId);
            }
        }
    }

    public function test_bale_delete_uses_bale_endpoint_and_stored_ids(): void
    {
        global $wpdb;
        $jobs = OSH_Plugin::table('jobs');
        $states = OSH_Plugin::table('channel_product_state');
        $baleSnapshot = $this->channelSnapshot('bale');
        $jobIds = [];
        $productId = 0;
        $requests = [];

        try {
            $this->configureChannel('bale', '998877:PHPUNITBALE', '-100123');
            $product = $this->makeProduct(['stock' => 2]);
            $productId = $product->get_id();
            OSH_Channel_State::record($productId, 0, 'bale', 'published', [
                'remote_id' => '8484',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint($product, 'bale'),
            ]);
            $http = $this->captureHttp(200, ['ok' => true, 'result' => true], $requests);
            add_filter('pre_http_request', $http, 10, 3);

            $product->delete(true);
            $job = $this->latestDeleteJob('bale', $productId);
            $this->assertNotNull($job);
            $jobIds[] = (int) $job->id;
            OSH_Plugin::processJob((int) $job->id);
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", (int) $job->id));
            $deleteCalls = array_values(array_filter($requests, static fn ($request) => str_ends_with($request['url'], '/deleteMessage')));
            $this->assertSame('done', $row->status);
            $this->assertCount(1, $deleteCalls);
            $this->assertStringStartsWith('https://tapi.bale.ai/bot998877:PHPUNITBALE/deleteMessage', $deleteCalls[0]['url']);
            $this->assertSame('-100123', (string) ($deleteCalls[0]['body']['chat_id'] ?? ''));
            $this->assertSame('8484', (string) ($deleteCalls[0]['body']['message_id'] ?? ''));
        } finally {
            remove_all_filters('pre_http_request');
            $this->restoreChannel('bale', $baleSnapshot);
            foreach (array_unique($jobIds) as $jobId) {
                $this->deleteJobRow($jobId);
            }
            if ($productId > 0) {
                $wpdb->delete($states, ['product_id' => $productId]);
                $this->deleteProduct($productId);
            }
        }
    }

    public function test_failed_delete_is_retryable_only_by_admin_with_valid_nonce(): void
    {
        global $wpdb;
        $jobs = OSH_Plugin::table('jobs');
        $states = OSH_Plugin::table('channel_product_state');
        $telegramSnapshot = $this->channelSnapshot('telegram');
        $jobIds = [];
        $productId = 0;
        $subscriberId = 0;
        $requests = [];

        try {
            $this->configureChannel('telegram', '123456:PHPUNITTOKEN', '999');
            $product = $this->makeProduct(['stock' => 1]);
            $productId = $product->get_id();
            OSH_Channel_State::record($productId, 0, 'telegram', 'published', [
                'remote_id' => '5555',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint($product, 'telegram'),
            ]);
            $failHttp = $this->captureHttp(403, ['ok' => false, 'description' => 'Forbidden'], $requests);
            add_filter('pre_http_request', $failHttp, 10, 3);

            $product->delete(true);
            $job = $this->latestDeleteJob('telegram', $productId);
            $this->assertNotNull($job);
            $jobId = (int) $job->id;
            $jobIds[] = $jobId;
            OSH_Plugin::processJob($jobId);
            $failed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $this->assertSame('failed', $failed->status);
            $this->assertSame(1, (int) $failed->attempts);
            $this->assertStringContainsString('HTTP 403', (string) $failed->error);
            remove_filter('pre_http_request', $failHttp, 10);

            $suffix = wp_generate_password(6, false);
            $subscriberId = (int) wp_insert_user([
                'user_login' => 'osh_del_sub_' . $suffix,
                'user_pass' => wp_generate_password(16),
                'user_email' => 'del_sub_' . $suffix . '@example.test',
                'role' => 'subscriber',
            ]);

            $validNonce = wp_create_nonce('osh_retry_job');
            [$deniedSub, $statusSub, $redirectSub] = $this->invokeGuarded(
                [OSH_Plugin::class, 'retryJobHandler'],
                ['job_id' => (string) $jobId, 'osh_nonce' => $validNonce],
                $subscriberId
            );
            $stillFailed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $this->assertTrue($deniedSub);
            $this->assertSame('wp_die:403', $statusSub);
            $this->assertSame('', $redirectSub);
            $this->assertSame('failed', $stillFailed->status);
            $this->assertSame(1, (int) $stillFailed->attempts);

            [$deniedForged, $statusForged, $redirectForged] = $this->invokeGuarded(
                [OSH_Plugin::class, 'retryJobHandler'],
                ['job_id' => (string) $jobId, 'osh_nonce' => 'forged-nonce'],
                1
            );
            $stillFailed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $this->assertTrue($deniedForged);
            $this->assertSame('wp_die:403', $statusForged);
            $this->assertSame('', $redirectForged);
            $this->assertSame('failed', $stillFailed->status);
            $this->assertSame(1, (int) $stillFailed->attempts);

            $retryResult = $this->post([OSH_Plugin::class, 'retryJobHandler'], [
                'job_id' => (string) $jobId,
                'osh_nonce' => wp_create_nonce('osh_retry_job'),
            ]);
            $queued = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $this->assertSame('success', $retryResult['type']);
            $this->assertSame('osh-reports', $retryResult['page']);
            $this->assertSame('pending', $queued->status);
            $this->assertSame(0, (int) $queued->attempts);

            $requests = [];
            $okHttp = $this->captureHttp(200, ['ok' => true, 'result' => true], $requests);
            add_filter('pre_http_request', $okHttp, 10, 3);
            OSH_Plugin::processJob($jobId);
            $recovered = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobs} WHERE id = %d", $jobId));
            $retryCalls = array_values(array_filter($requests, static fn ($request) => str_ends_with($request['url'], '/deleteMessage')));
            $this->assertSame('done', $recovered->status);
            $this->assertNull($recovered->error);
            $this->assertCount(1, $retryCalls);
            $this->assertSame('5555', (string) ($retryCalls[0]['body']['message_id'] ?? ''));
        } finally {
            remove_all_filters('pre_http_request');
            $this->restoreChannel('telegram', $telegramSnapshot);
            wp_set_current_user(1);
            if ($subscriberId > 0) {
                wp_delete_user($subscriberId);
            }
            foreach (array_unique($jobIds) as $jobId) {
                $this->deleteJobRow($jobId);
            }
            if ($productId > 0) {
                $wpdb->delete($states, ['product_id' => $productId]);
                $this->deleteProduct($productId);
            }
        }
    }

    /** Captures HTTP calls and returns a canned WordPress HTTP response. */
    private function captureHttp(int $code, array $body, array &$requests): callable
    {
        return static function ($preempt, $args, $url) use ($code, $body, &$requests) {
            $requests[] = ['url' => (string) $url, 'body' => (array) ($args['body'] ?? [])];
            return [
                'response' => ['code' => $code, 'message' => $code === 200 ? 'OK' : 'Error'],
                'body' => wp_json_encode($body),
                'headers' => [],
                'cookies' => [],
            ];
        };
    }

    private function latestDeleteJob(string $channel, int $productId): ?object
    {
        global $wpdb;
        $jobs = OSH_Plugin::table('jobs');
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$jobs} WHERE channel_key = %s AND action = 'unpublish_product' AND payload LIKE %s ORDER BY id DESC LIMIT 1",
            $channel,
            '%"product_id":' . $productId . '%'
        )) ?: null;
    }
}
