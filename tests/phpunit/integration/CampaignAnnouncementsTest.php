<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use OSH_Admin_Operations;
use OSH_Campaign_Announcements;
use OSH_Campaigns;
use OSH_Channel_State;
use OSH_Plugin;
use OSH_Pricing;
use OSH_Queue;
use OSH_Tasks;
use OSH_Templates;
use WP_Error;

/** Phase 6: standalone campaign announcements with real prices, confirmed links, per-part states and end policy. */
final class CampaignAnnouncementsTest extends OshIntegrationTestCase
{
    /** @var int[] */
    private array $productIds = [];
    /** @var int[] */
    private array $campaignIds = [];
    /** @var int[] */
    private array $announcementIds = [];

    private function setChannelPrice(int $productId, string $channel, float $price, int $variationId = 0, string $ownerType = 'manual', int $ownerId = 0): void
    {
        global $wpdb;
        $wpdb->replace(OSH_Plugin::table('channel_prices'), [
            'product_id' => $productId,
            'variation_id' => $variationId,
            'channel_key' => $channel,
            'price' => $price,
            'rule_id' => $ownerType === 'rule' ? $ownerId : 0,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'updated_at' => current_time('mysql'),
        ], ['%d', '%d', '%s', '%f', '%d', '%s', '%d', '%s']);
    }

    private function verifyChannel(string $channel, string $token, string $chat): void
    {
        $this->configureChannel($channel, $token, $chat);
        update_option('osh_' . $channel . '_verification', [
            'fingerprint' => hash('sha256', $channel . '|' . $token . '|' . $chat),
            'verified_at' => time(),
            'access_verified' => true,
        ], false);
    }

    /**
     * Creates the campaign rows, applies a 10% campaign and returns
     * [campaignId, productIds] for a live campaign on telegram/woocommerce.
     *
     * @return array{0:int,1:int[]}
     */
    private function setupCampaign(int $products = 1, float $sitePrice = 200000, float $amount = 10, string $channels = 'woocommerce,telegram', array $extraProductIds = []): array
    {
        global $wpdb;
        $ids = [];
        $channelKeys = array_values(array_intersect(explode(',', $channels), ['telegram', 'bale']));
        for ($i = 0; $i < $products; $i++) {
            $product = $this->makeProduct(['regular_price' => $sitePrice, 'stock' => 5]);
            $id = $product->get_id();
            $this->productIds[] = $id;
            $ids[] = $id;
            foreach ($channelKeys as $channelKey) {
                $this->setChannelPrice($id, $channelKey, $sitePrice);
            }
        }
        foreach ($extraProductIds as $extraId) {
            $extraId = (int) $extraId;
            $this->productIds[] = $extraId;
            $ids[] = $extraId;
        }
        $now = current_time('mysql');
        $wpdb->insert(OSH_Plugin::table('campaigns'), [
            'name' => 'OSH Announce Campaign ' . wp_generate_password(4, false),
            'description' => 'fixture',
            'start_at' => wp_date('Y-m-d H:i:s', time() - 60, wp_timezone()),
            'end_at' => wp_date('Y-m-d H:i:s', time() + 3600, wp_timezone()),
            'type' => 'percent',
            'amount' => $amount,
            'round_to' => 1000,
            'channels' => $channels,
            'category_id' => 0,
            'category_ids' => '',
            'show_label' => 1,
            'show_strikethrough' => 1,
            'status' => 'SCHEDULED',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $campaignId = (int) $wpdb->insert_id;
        $this->campaignIds[] = $campaignId;
        OSH_Campaigns::setOwnershipPolicy($campaignId, 'overwrite');
        foreach ($ids as $id) {
            $wpdb->insert(OSH_Plugin::table('campaign_products'), [
                'campaign_id' => $campaignId,
                'product_id' => $id,
                'variation_id' => 0,
            ]);
        }
        $applied = OSH_Campaigns::apply($campaignId);
        $this->assertTrue((bool) ($applied['ok'] ?? false), (string) ($applied['error'] ?? ''));
        return [$campaignId, $ids];
    }

    private function addPendingHistory(int $campaignId, int $productId): void
    {
        global $wpdb;
        $wpdb->insert(OSH_Plugin::table('price_history'), [
            'batch_id' => 'cmp_' . $campaignId . '_pending',
            'created_at' => current_time('mysql'),
            'user_id' => 1,
            'channel_key' => 'woocommerce',
            'rule_id' => $campaignId,
            'product_id' => $productId,
            'variation_id' => 0,
            'old_price' => 0,
            'new_price' => 180000,
            'status' => 'pending',
        ], ['%s', '%s', '%d', '%s', '%d', '%d', '%d', '%f', '%f', '%s']);
    }

    private function trackedAnnouncement(array $result): int
    {
        $this->assertTrue((bool) ($result['ok'] ?? false), (string) ($result['error'] ?? ''));
        $id = (int) ($result['id'] ?? 0);
        $this->announcementIds[] = $id;
        return $id;
    }

    /** Jobs belonging to an announcement, ordered by id. */
    private function announcementJobs(int $announcementId, ?string $action = null): array
    {
        global $wpdb;
        $table = OSH_Plugin::table('jobs');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE (dedupe_key LIKE %s OR dedupe_key LIKE %s) ORDER BY id ASC",
            'announce:' . $announcementId . ':%',
            'announce-end:' . $announcementId . ':%'
        )) ?: [];
        if ($action !== null) {
            $rows = array_values(array_filter($rows, static fn ($row) => (string) $row->action === $action));
        }
        return $rows;
    }

    private function jobRow(int $jobId): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('jobs') . ' WHERE id = %d', $jobId)) ?: null;
    }

    private function announcementStatus(int $announcementId): string
    {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare('SELECT status FROM ' . OSH_Campaign_Announcements::table() . ' WHERE id = %d', $announcementId));
    }

    private function expectedMoney(float $amount): string
    {
        return html_entity_decode(wp_strip_all_tags(wc_price($amount)), ENT_QUOTES, 'UTF-8');
    }

    private function httpResponses(array $queue, array &$requests): callable
    {
        return static function ($preempt, $args, $url) use (&$queue, &$requests) {
            $requests[] = ['url' => (string) $url, 'body' => (array) ($args['body'] ?? [])];
            $next = array_shift($queue);
            return $next ?? [
                'response' => ['code' => 200, 'message' => 'OK'],
                'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 9999]]),
                'headers' => [],
                'cookies' => [],
            ];
        };
    }

    private static function response(int $code, array $body): array
    {
        return [
            'response' => ['code' => $code, 'message' => $code === 200 ? 'OK' : 'Error'],
            'body' => wp_json_encode($body),
            'headers' => [],
            'cookies' => [],
        ];
    }

    protected function tearDown(): void
    {
        global $wpdb;
        remove_all_filters('pre_http_request');
        remove_all_filters('query');
        $jobs = OSH_Plugin::table('jobs');
        foreach (array_unique($this->announcementIds) as $announcementId) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$jobs} WHERE dedupe_key LIKE %s OR dedupe_key LIKE %s",
                'announce:' . $announcementId . ':%',
                'announce-end:' . $announcementId . ':%'
            ));
            $wpdb->delete(OSH_Campaign_Announcements::partsTable(), ['announcement_id' => $announcementId]);
            $wpdb->delete(OSH_Campaign_Announcements::table(), ['id' => $announcementId]);
        }
        foreach (array_unique($this->campaignIds) as $campaignId) {
            $tasks = $wpdb->get_col($wpdb->prepare(
                'SELECT id FROM ' . OSH_Plugin::table('tasks') . ' WHERE payload LIKE %s',
                '%"campaign_id":' . $campaignId . ',%'
            )) ?: [];
            foreach ($tasks as $taskId) {
                $this->deleteTaskRow((string) $taskId);
            }
            $wpdb->delete(OSH_Plugin::table('price_history'), ['rule_id' => $campaignId]);
            $wpdb->delete(OSH_Plugin::table('campaign_products'), ['campaign_id' => $campaignId]);
            $wpdb->delete(OSH_Plugin::table('campaigns'), ['id' => $campaignId]);
        }
        if ($this->productIds) {
            $placeholders = implode(',', array_fill(0, count($this->productIds), '%d'));
            foreach ($this->productIds as $productId) {
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT id FROM {$jobs} WHERE payload LIKE %s OR payload LIKE %s OR payload LIKE %s",
                    '%"product_id":' . $productId . '%',
                    '%"product_id":' . $productId . ',%',
                    '%"product_id":' . $productId . '}%'
                )) ?: [];
                foreach ($rows as $row) {
                    if (function_exists('as_unschedule_action')) {
                        as_unschedule_action('osh_process_job', [(int) $row->id], 'omniseller-hub');
                    }
                    wp_clear_scheduled_hook('osh_process_job', [(int) $row->id]);
                    $wpdb->delete($jobs, ['id' => (int) $row->id]);
                }
            }
            foreach (['channel_prices', 'channel_product_state'] as $table) {
                $wpdb->query($wpdb->prepare('DELETE FROM ' . OSH_Plugin::table($table) . " WHERE product_id IN ({$placeholders})", ...$this->productIds));
            }
        }
        foreach ($this->productIds as $productId) {
            $this->deleteProduct($productId);
        }
        $this->productIds = [];
        $this->campaignIds = [];
        $this->announcementIds = [];
        parent::tearDown();
    }

    public function test_announcement_text_uses_real_campaign_prices_confirmed_links_and_all_templates(): void
    {
        $snapshot = $this->channelSnapshot('telegram');
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-ANN', '@osh_phpunit_channel');
            [$campaignId, $productIds] = $this->setupCampaign(2);
            [$first, $second] = $productIds;
            $this->assertEqualsWithDelta(180000.0, (float) OSH_Plugin::channelPrice($first, 'telegram'), 0.01);

            OSH_Channel_State::record($first, 0, 'telegram', 'published', [
                'remote_id' => '55',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($first), 'telegram'),
            ]);

            // Confirmed channel link is built only from the stored @username and message id.
            $this->assertSame('https://t.me/osh_phpunit_channel/55', OSH_Campaign_Announcements::confirmedLink($first, 'telegram'));
            $this->assertSame('', OSH_Campaign_Announcements::confirmedLink($second, 'telegram'), 'a product without a confirmed post has no link');

            // A numeric chat id has no guessed post URL; the real product link is used instead.
            $this->configureChannel('telegram', '123456:PHPUNIT-ANN', '999');
            $numericLink = OSH_Campaign_Announcements::confirmedLink($first, 'telegram');
            $this->assertStringContainsString('osh_channel=telegram', $numericLink);
            $this->assertStringContainsString('osh_product=' . $first, $numericLink);
            $this->assertStringNotContainsString('t.me/', $numericLink);
            $this->configureChannel('telegram', '123456:PHPUNIT-ANN', '@osh_phpunit_channel');

            $pricesBefore = (string) wc_get_product($first)->get_price();
            $expectedOld = $this->expectedMoney(200000);
            $expectedNew = $this->expectedMoney(180000);

            $priceOnly = $this->trackedAnnouncement(OSH_Campaign_Announcements::create($campaignId, 'price_only', ['telegram']));
            $firstPart = OSH_Campaign_Announcements::part($priceOnly, 'telegram', 1);
            $this->assertNotNull($firstPart);
            $this->assertStringContainsString('قیمت جدید', (string) $firstPart->text);
            $this->assertStringContainsString($expectedNew, (string) $firstPart->text);
            $this->assertStringNotContainsString($expectedOld, (string) $firstPart->text);
            $this->assertStringNotContainsString('قبل:', (string) $firstPart->text);
            $this->assertStringContainsString('https://t.me/osh_phpunit_channel/55', (string) $firstPart->text);
            $this->assertStringContainsString('(1/1)', (string) $firstPart->text);

            $beforeAfter = $this->trackedAnnouncement(OSH_Campaign_Announcements::create($campaignId, 'before_after', ['telegram']));
            $beforeAfterPart = OSH_Campaign_Announcements::part($beforeAfter, 'telegram', 1);
            $this->assertStringContainsString('قبل: ' . $expectedOld, (string) $beforeAfterPart->text);
            $this->assertStringContainsString('بعد: ' . $expectedNew, (string) $beforeAfterPart->text);
            $this->assertStringNotContainsString('(-10%)', (string) $beforeAfterPart->text);

            $percent = $this->trackedAnnouncement(OSH_Campaign_Announcements::create($campaignId, 'before_after_percent', ['telegram']));
            $percentPart = OSH_Campaign_Announcements::part($percent, 'telegram', 1);
            $this->assertStringContainsString('قبل: ' . $expectedOld, (string) $percentPart->text);
            $this->assertStringContainsString('بعد: ' . $expectedNew, (string) $percentPart->text);
            $this->assertStringContainsString('(' . (int) round(OSH_Pricing::deltaPercent(200000, 180000)) . '%)', (string) $percentPart->text);
            $this->assertStringContainsString('(-10%)', (string) $percentPart->text);

            // The unpublished product is omitted with a warning, never linked to a guessed post.
            $this->assertStringNotContainsString((string) wc_get_product($second)->get_name(), (string) $percentPart->text);
            $this->assertStringContainsString((string) wc_get_product($first)->get_name(), (string) $percentPart->text);

            // Announcements never mutate product prices or channel states.
            $this->assertSame($pricesBefore, (string) wc_get_product($first)->get_price());
            $this->assertSame('published', OSH_Channel_State::get($first, 0, 'telegram')->state);
            $this->assertNull(OSH_Channel_State::get($second, 0, 'telegram'));

            // Each announcement queued exactly one job through the existing queue.
            foreach ([$priceOnly, $beforeAfter, $percent] as $announcementId) {
                $jobs = $this->announcementJobs($announcementId);
                $this->assertCount(1, $jobs);
                $this->assertSame('announce_campaign', $jobs[0]->action);
                $this->assertSame('announce:' . $announcementId . ':telegram:1', $jobs[0]->dedupe_key);
                $this->assertSame($jobs[0]->dedupe_key, $jobs[0]->active_dedupe_key);
            }
        } finally {
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_announcement_job_success_failure_retry_unknown_and_reconcile(): void
    {
        $snapshot = $this->channelSnapshot('telegram');
        $requests = [];
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-ANN2', '@osh_phpunit_channel');
            [$campaignId, $productIds] = $this->setupCampaign(1);
            $productId = $productIds[0];
            OSH_Channel_State::record($productId, 0, 'telegram', 'published', [
                'remote_id' => '55',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($productId), 'telegram'),
            ]);

            // 1. Success: job done, active key released, part done, no duplicate on repeat.
            $success = $this->trackedAnnouncement(OSH_Campaign_Announcements::create($campaignId, 'before_after', ['telegram']));
            $jobs = $this->announcementJobs($success);
            $successJobId = (int) $jobs[0]->id;
            add_filter('pre_http_request', $this->httpResponses([self::response(200, ['ok' => true, 'result' => ['message_id' => 9001]])], $requests), 10, 3);
            OSH_Plugin::processJob($successJobId);
            remove_all_filters('pre_http_request');
            $job = $this->jobRow($successJobId);
            $this->assertSame('done', $job->status);
            $this->assertNull($job->active_dedupe_key);
            $this->assertSame('9001', $job->external_id);
            $part = OSH_Campaign_Announcements::part($success, 'telegram', 1);
            $this->assertSame('done', $part->status);
            $this->assertSame('9001', $part->remote_id);
            $this->assertSame('done', $this->announcementStatus($success));
            $this->assertCount(1, $requests);
            $this->assertStringContainsString('/sendMessage', $requests[0]['url']);
            $this->assertSame((string) $part->text, (string) $requests[0]['body']['text']);
            $this->assertSame('@osh_phpunit_channel', (string) $requests[0]['body']['chat_id']);

            OSH_Plugin::processJob($successJobId);
            $this->assertSame(1, (int) $this->jobRow($successJobId)->attempts, 'a done announcement job is never sent twice');
            $this->assertFalse(OSH_Campaign_Announcements::enqueuePart($success, 'telegram', 1, (string) $part->text, (int) $part->id));
            $this->assertCount(1, $this->announcementJobs($success));

            // 2. Definitive failure: part failed, retry queues one new job, then succeeds.
            $failing = $this->trackedAnnouncement(OSH_Campaign_Announcements::create($campaignId, 'price_only', ['telegram']));
            $failJobId = (int) $this->announcementJobs($failing)[0]->id;
            add_filter('pre_http_request', $this->httpResponses([self::response(400, ['ok' => false, 'description' => 'Bad Request: chat not found'])], $requests), 10, 3);
            OSH_Plugin::processJob($failJobId);
            remove_all_filters('pre_http_request');
            $this->assertSame('failed', $this->jobRow($failJobId)->status);
            $this->assertNull($this->jobRow($failJobId)->active_dedupe_key);
            $failedPart = OSH_Campaign_Announcements::part($failing, 'telegram', 1);
            $this->assertSame('failed', $failedPart->status);
            $this->assertStringContainsString('chat not found', (string) $failedPart->error);
            $this->assertSame('failed', $this->announcementStatus($failing));

            $retry = OSH_Campaign_Announcements::retryPart((int) $failedPart->id);
            $this->assertTrue($retry['ok']);
            $retryJobs = $this->announcementJobs($failing);
            $this->assertCount(2, $retryJobs);
            $retryJobId = (int) $retryJobs[1]->id;
            add_filter('pre_http_request', $this->httpResponses([self::response(200, ['ok' => true, 'result' => ['message_id' => 9002]])], $requests), 10, 3);
            OSH_Plugin::processJob($retryJobId);
            remove_all_filters('pre_http_request');
            $retriedPart = OSH_Campaign_Announcements::part($failing, 'telegram', 1);
            $this->assertSame('done', $retriedPart->status);
            $this->assertSame('9002', $retriedPart->remote_id);
            $this->assertSame('done', $this->announcementStatus($failing));

            // 3. Ambiguous transport failure: unknown without any automatic resend.
            $unknown = $this->trackedAnnouncement(OSH_Campaign_Announcements::create($campaignId, 'before_after', ['telegram']));
            $unknownJobId = (int) $this->announcementJobs($unknown)[0]->id;
            $timeout = static function () {
                return new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 20001 milliseconds');
            };
            add_filter('pre_http_request', $timeout, 10, 3);
            OSH_Plugin::processJob($unknownJobId);
            remove_all_filters('pre_http_request');
            $unknownJob = $this->jobRow($unknownJobId);
            $this->assertSame('unknown', $unknownJob->status);
            $this->assertSame('announce:' . $unknown . ':telegram:1', $unknownJob->active_dedupe_key);
            $unknownPart = OSH_Campaign_Announcements::part($unknown, 'telegram', 1);
            $this->assertSame('unknown', $unknownPart->status);
            $this->assertSame('needs_review', $this->announcementStatus($unknown));
            $this->assertFalse(OSH_Campaign_Announcements::retryPart((int) $unknownPart->id)['ok']);
            $this->assertFalse(OSH_Campaign_Announcements::enqueuePart($unknown, 'telegram', 1, 'x', (int) $unknownPart->id));
            OSH_Plugin::processJob($unknownJobId);
            $this->assertSame(1, (int) $this->jobRow($unknownJobId)->attempts, 'unknown is never resent automatically');

            // Operator confirms the first message was not sent: failed, then retry is allowed.
            $reconcile = OSH_Queue::reconcileJob($unknownJobId, 'not_sent', '', 'checked channel');
            $this->assertTrue($reconcile['ok']);
            $this->assertSame('failed', $this->jobRow($unknownJobId)->status);
            $this->assertNull($this->jobRow($unknownJobId)->active_dedupe_key);
            $this->assertSame('failed', OSH_Campaign_Announcements::part($unknown, 'telegram', 1)->status);

            // 4. Unknown resolved as sent: part gets the confirmed remote id, never a new message.
            $sent = $this->trackedAnnouncement(OSH_Campaign_Announcements::create($campaignId, 'price_only', ['telegram']));
            $sentJobId = (int) $this->announcementJobs($sent)[0]->id;
            add_filter('pre_http_request', $timeout, 10, 3);
            OSH_Plugin::processJob($sentJobId);
            remove_all_filters('pre_http_request');
            $reconciled = OSH_Queue::reconcileJob($sentJobId, 'sent', '9909', 'verified in channel');
            $this->assertTrue($reconciled['ok']);
            $this->assertSame('done', $this->jobRow($sentJobId)->status);
            $this->assertNull($this->jobRow($sentJobId)->active_dedupe_key);
            $sentPart = OSH_Campaign_Announcements::part($sent, 'telegram', 1);
            $this->assertSame('done', $sentPart->status);
            $this->assertSame('9909', $sentPart->remote_id);
        } finally {
            remove_all_filters('pre_http_request');
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_announcement_without_confirmed_posts_fails_safely_and_rejects_invalid_input(): void
    {
        $snapshot = $this->channelSnapshot('telegram');
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-ANN4', '@osh_phpunit_channel');
            [$campaignId] = $this->setupCampaign(1);
            $result = OSH_Campaign_Announcements::create($campaignId, 'before_after', ['telegram']);
            $this->assertTrue($result['ok']);
            $this->assertSame(1, $result['parts']);
            $this->assertSame(0, $result['queued']);
            $this->assertNotEmpty($result['warnings']);
            $announcementId = $this->trackedAnnouncement($result);
            $part = OSH_Campaign_Announcements::part($announcementId, 'telegram', 1);
            $this->assertSame('failed', $part->status);
            $this->assertStringContainsString('هیچ محصول منتشرشده', (string) $part->error);
            $this->assertSame('failed', $this->announcementStatus($announcementId));
            $this->assertCount(0, $this->announcementJobs($announcementId));

            $invalidTemplate = OSH_Campaign_Announcements::create($campaignId, 'nope', ['telegram']);
            $this->assertFalse($invalidTemplate['ok']);
            $invalidChannel = OSH_Campaign_Announcements::create($campaignId, 'price_only', ['unknown']);
            $this->assertFalse($invalidChannel['ok']);
            $this->assertStringContainsString('حداقل یک کانال', $invalidChannel['error']);
            // Bale is independent from the campaign channel list; without a confirmed post it fails safely.
            $baleResult = OSH_Campaign_Announcements::create($campaignId, 'price_only', ['bale']);
            $this->assertTrue($baleResult['ok']);
            $this->assertSame(0, $baleResult['queued']);
            $this->trackedAnnouncement($baleResult);
            $missingCampaign = OSH_Campaign_Announcements::create(999999999, 'price_only', ['telegram']);
            $this->assertFalse($missingCampaign['ok']);
        } finally {
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_announcement_channels_have_independent_parts_and_statuses(): void
    {
        $telegramSnapshot = $this->channelSnapshot('telegram');
        $baleSnapshot = $this->channelSnapshot('bale');
        $requests = [];
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-ANN5', '@osh_phpunit_channel');
            $this->verifyChannel('bale', '123456:PHPUNIT-ANN5B', '@osh_phpunit_bale');
            [$campaignId, $productIds] = $this->setupCampaign(1, 200000, 10, 'woocommerce,telegram,bale');
            $productId = $productIds[0];
            OSH_Channel_State::record($productId, 0, 'telegram', 'published', [
                'remote_id' => '55',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($productId), 'telegram'),
            ]);
            OSH_Channel_State::record($productId, 0, 'bale', 'published', [
                'remote_id' => '65',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($productId), 'bale'),
            ]);

            $result = OSH_Campaign_Announcements::create($campaignId, 'before_after', ['telegram', 'bale']);
            $announcementId = $this->trackedAnnouncement($result);
            $this->assertSame(2, $result['parts']);
            $this->assertSame(2, $result['queued']);
            $telegramPart = OSH_Campaign_Announcements::part($announcementId, 'telegram', 1);
            $balePart = OSH_Campaign_Announcements::part($announcementId, 'bale', 1);
            $this->assertStringContainsString('https://t.me/osh_phpunit_channel/55', (string) $telegramPart->text);
            $this->assertStringContainsString('https://ble.ir/osh_phpunit_bale/65', (string) $balePart->text);
            $this->assertSame('pending', $telegramPart->status);
            $this->assertSame('pending', $balePart->status);

            $announceJobs = $this->announcementJobs($announcementId, 'announce_campaign');
            $this->assertCount(2, $announceJobs);
            $telegramJobs = array_values(array_filter($announceJobs, static fn ($job) => (string) $job->channel_key === 'telegram'));
            $baleJobs = array_values(array_filter($announceJobs, static fn ($job) => (string) $job->channel_key === 'bale'));
            $this->assertCount(1, $telegramJobs);
            $this->assertCount(1, $baleJobs);
            $telegramJob = (int) $telegramJobs[0]->id;
            $baleJob = (int) $baleJobs[0]->id;

            add_filter('pre_http_request', $this->httpResponses([self::response(200, ['ok' => true, 'result' => ['message_id' => 9101]])], $requests), 10, 3);
            OSH_Plugin::processJob($telegramJob);
            remove_all_filters('pre_http_request');
            add_filter('pre_http_request', $this->httpResponses([self::response(400, ['ok' => false, 'description' => 'Bad Request: chat not found'])], $requests), 10, 3);
            OSH_Plugin::processJob($baleJob);
            remove_all_filters('pre_http_request');

            $this->assertSame('done', OSH_Campaign_Announcements::part($announcementId, 'telegram', 1)->status);
            $this->assertSame('9101', OSH_Campaign_Announcements::part($announcementId, 'telegram', 1)->remote_id);
            $this->assertSame('failed', OSH_Campaign_Announcements::part($announcementId, 'bale', 1)->status);
            $this->assertStringContainsString('chat not found', (string) OSH_Campaign_Announcements::part($announcementId, 'bale', 1)->error);
            $this->assertSame('failed', $this->announcementStatus($announcementId));
            $this->assertCount(2, $this->announcementJobs($announcementId, 'announce_campaign'));
        } finally {
            remove_all_filters('pre_http_request');
            $this->restoreChannel('telegram', $telegramSnapshot);
            $this->restoreChannel('bale', $baleSnapshot);
        }
    }

    public function test_announcement_requires_active_campaign_and_applied_history(): void
    {
        global $wpdb;
        $snapshot = $this->channelSnapshot('telegram');
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-ANN6', '@osh_phpunit_channel');
            [$campaignId, $productIds] = $this->setupCampaign(1);
            $productId = $productIds[0];
            OSH_Channel_State::record($productId, 0, 'telegram', 'published', [
                'remote_id' => '55',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($productId), 'telegram'),
            ]);
            $ok = OSH_Campaign_Announcements::create($campaignId, 'price_only', ['telegram']);
            $this->assertTrue($ok['ok']);
            $this->trackedAnnouncement($ok);

            // A completed campaign is rejected, never announced with stale/recomputed prices.
            $ended = OSH_Campaigns::end($campaignId, 'COMPLETED');
            $this->assertTrue((bool) ($ended['ok'] ?? false));
            $endedResult = OSH_Campaign_Announcements::create($campaignId, 'before_after', ['telegram']);
            $this->assertFalse($endedResult['ok']);
            $this->assertStringContainsString('فقط کمپین فعال', $endedResult['error']);

            // Draft campaign is rejected too.
            $now = current_time('mysql');
            $wpdb->insert(OSH_Plugin::table('campaigns'), [
                'name' => 'OSH Draft Campaign ' . wp_generate_password(4, false),
                'description' => '',
                'start_at' => wp_date('Y-m-d H:i:s', time() - 60, wp_timezone()),
                'end_at' => wp_date('Y-m-d H:i:s', time() + 3600, wp_timezone()),
                'type' => 'percent',
                'amount' => 10,
                'round_to' => 1000,
                'channels' => 'woocommerce',
                'category_id' => 0,
                'category_ids' => '',
                'show_label' => 1,
                'show_strikethrough' => 1,
                'status' => 'DRAFT',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $draftId = (int) $wpdb->insert_id;
            $this->campaignIds[] = $draftId;
            $draftResult = OSH_Campaign_Announcements::create($draftId, 'price_only', ['telegram']);
            $this->assertFalse($draftResult['ok']);
            $this->assertStringContainsString('فقط کمپین فعال', $draftResult['error']);
        } finally {
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_announcement_site_only_campaign_uses_applied_site_history_and_skips_unapplied_products(): void
    {
        global $wpdb;
        $snapshot = $this->channelSnapshot('telegram');
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-ANN7', '@osh_phpunit_channel');

            // A product that already has a non-campaign sale is skipped by apply and has no history.
            $existingSale = $this->makeProduct(['regular_price' => 200000, 'stock' => 5]);
            $skippedId = $existingSale->get_id();
            $existingSale->set_sale_price('50000');
            $existingSale->save();

            // Explicit channel price is untouched by this site-only campaign, so its site history must not be used.
            $explicit = $this->makeProduct(['regular_price' => 200000, 'stock' => 5]);
            $explicitId = $explicit->get_id();
            $this->setChannelPrice($explicitId, 'telegram', 190000);

            [$campaignId, $productIds] = $this->setupCampaign(1, 200000, 10, 'woocommerce', [$skippedId, $explicitId]);
            $applied = $productIds[0];
            foreach ([[$applied, '55'], [$skippedId, '56'], [$explicitId, '57']] as [$pid, $remoteId]) {
                OSH_Channel_State::record($pid, 0, 'telegram', 'published', [
                    'remote_id' => $remoteId,
                    'remote_kind' => 'text',
                    'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($pid), 'telegram'),
                ]);
            }

            // A pending journal row is never treated as an applied campaign price.
            $pending = $this->makeProduct(['regular_price' => 200000, 'stock' => 5]);
            $pendingId = $pending->get_id();
            $this->productIds[] = $pendingId;
            OSH_Channel_State::record($pendingId, 0, 'telegram', 'published', [
                'remote_id' => '58',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($pendingId), 'telegram'),
            ]);
            $wpdb->insert(OSH_Plugin::table('campaign_products'), ['campaign_id' => $campaignId, 'product_id' => $pendingId, 'variation_id' => 0]);
            $this->addPendingHistory($campaignId, $pendingId);
            OSH_Campaigns::flushTargetCache();

            $result = OSH_Campaign_Announcements::create($campaignId, 'before_after_percent', ['telegram']);
            $this->assertTrue($result['ok'], (string) ($result['error'] ?? ''));
            $this->assertSame(1, $result['parts']);
            $this->assertSame(1, $result['queued']);
            $this->assertNotEmpty($result['warnings']);
            $announcementId = $this->trackedAnnouncement($result);
            $part = OSH_Campaign_Announcements::part($announcementId, 'telegram', 1);
            $this->assertStringContainsString((string) wc_get_product($applied)->get_name(), (string) $part->text);
            $this->assertStringContainsString($this->expectedMoney(200000), (string) $part->text);
            $this->assertStringContainsString($this->expectedMoney(180000), (string) $part->text);
            $this->assertStringContainsString('(-10%)', (string) $part->text);
            $this->assertStringContainsString('https://t.me/osh_phpunit_channel/55', (string) $part->text);
            $this->assertStringNotContainsString((string) wc_get_product($skippedId)->get_name(), (string) $part->text);
            $this->assertStringNotContainsString($this->expectedMoney(50000), (string) $part->text);
            $this->assertStringNotContainsString($this->expectedMoney(45000), (string) $part->text);
            $this->assertStringNotContainsString((string) wc_get_product($explicitId)->get_name(), (string) $part->text);
            $this->assertStringNotContainsString($this->expectedMoney(190000), (string) $part->text);
            $this->assertStringNotContainsString((string) wc_get_product($pendingId)->get_name(), (string) $part->text);

            // Duplicate channel input is de-duplicated: one part, one job.
            $duplicate = OSH_Campaign_Announcements::create($campaignId, 'price_only', ['telegram', 'telegram']);
            $this->assertTrue($duplicate['ok']);
            $this->assertSame(1, $duplicate['parts']);
            $this->assertSame(1, $duplicate['queued']);
            $duplicateId = $this->trackedAnnouncement($duplicate);
            $this->assertCount(1, $this->announcementJobs($duplicateId));
            $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . OSH_Campaign_Announcements::partsTable() . ' WHERE announcement_id = %d', $duplicateId)));
        } finally {
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_retrying_superseded_failed_announcement_job_is_rejected(): void
    {
        global $wpdb;
        $snapshot = $this->channelSnapshot('telegram');
        $requests = [];
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-ANN8', '@osh_phpunit_channel');
            [$campaignId, $productIds] = $this->setupCampaign(1);
            $productId = $productIds[0];
            OSH_Channel_State::record($productId, 0, 'telegram', 'published', [
                'remote_id' => '55',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($productId), 'telegram'),
            ]);
            $announcementId = $this->trackedAnnouncement(OSH_Campaign_Announcements::create($campaignId, 'before_after', ['telegram']));
            $oldJob = $this->announcementJobs($announcementId)[0];
            $oldJobId = (int) $oldJob->id;
            add_filter('pre_http_request', $this->httpResponses([self::response(400, ['ok' => false, 'description' => 'Bad Request: chat not found'])], $requests), 10, 3);
            OSH_Plugin::processJob($oldJobId);
            remove_all_filters('pre_http_request');
            $this->assertSame('failed', $this->jobRow($oldJobId)->status);

            $part = OSH_Campaign_Announcements::part($announcementId, 'telegram', 1);
            $retry = OSH_Campaign_Announcements::retryPart((int) $part->id);
            $this->assertTrue($retry['ok']);
            $jobs = $this->announcementJobs($announcementId);
            $this->assertCount(2, $jobs);
            $newJobId = (int) $jobs[1]->id;
            add_filter('pre_http_request', $this->httpResponses([self::response(200, ['ok' => true, 'result' => ['message_id' => 9002]])], $requests), 10, 3);
            OSH_Plugin::processJob($newJobId);
            remove_all_filters('pre_http_request');
            $this->assertSame('done', $this->announcementStatus($announcementId));
            $this->assertSame('9002', OSH_Campaign_Announcements::part($announcementId, 'telegram', 1)->remote_id);

            $requestsBefore = count($requests);
            $oldRetry = OSH_Queue::retryJob($oldJobId);
            $this->assertFalse($oldRetry['ok']);
            $this->assertStringContainsString('جایگزین', (string) $oldRetry['error']);
            $this->assertSame('failed', $this->jobRow($oldJobId)->status);
            $this->assertSame(0, OSH_Admin_Operations::syncRetryJobs(50));
            $this->assertSame('failed', $this->jobRow($oldJobId)->status);
            $this->assertSame($requestsBefore, count($requests));

            // A superseded failed publish job is rejected too and cannot duplicate the post.
            $second = $this->makeProduct(['regular_price' => 100000, 'stock' => 5]);
            $secondId = $second->get_id();
            $this->productIds[] = $secondId;
            $failedPublish = (int) OSH_Queue::enqueue('telegram', 'publish_product', ['product_id' => $secondId], 'publish:telegram:' . $secondId);
            add_filter('pre_http_request', $this->httpResponses([self::response(400, ['ok' => false, 'description' => 'Bad Request: chat not found'])], $requests), 10, 3);
            OSH_Plugin::processJob($failedPublish);
            remove_all_filters('pre_http_request');
            $this->assertSame('failed', $this->jobRow($failedPublish)->status);
            $successPublish = (int) OSH_Queue::enqueue('telegram', 'publish_product', ['product_id' => $secondId], 'publish:telegram:' . $secondId);
            add_filter('pre_http_request', $this->httpResponses([self::response(200, ['ok' => true, 'result' => ['message_id' => 9100]])], $requests), 10, 3);
            OSH_Plugin::processJob($successPublish);
            remove_all_filters('pre_http_request');
            $this->assertSame('published', OSH_Channel_State::get($secondId, 0, 'telegram')->state);
            $publishRetry = OSH_Queue::retryJob($failedPublish);
            $this->assertFalse($publishRetry['ok']);
            $this->assertSame('failed', $this->jobRow($failedPublish)->status);
        } finally {
            remove_all_filters('pre_http_request');
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_announcement_for_variable_product_uses_variation_targets_without_parent_warning(): void
    {
        $snapshot = $this->channelSnapshot('telegram');
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-ANN10', '@osh_phpunit_channel');
            $parent = $this->makeVariableProduct([5, 7]);
            $parentId = $parent->get_id();
            $variationIds = array_map('intval', $parent->get_children());
            sort($variationIds);
            foreach ($variationIds as $variationId) {
                $this->setChannelPrice($parentId, 'telegram', 200000, $variationId);
            }
            OSH_Channel_State::record($parentId, 0, 'telegram', 'published', [
                'remote_id' => '55',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($parentId), 'telegram'),
            ]);
            $variationNames = [];
            foreach ($variationIds as $variationId) {
                $variationNames[] = (string) wc_get_product($variationId)->get_name();
            }
            [$campaignId] = $this->setupCampaign(0, 200000, 10, 'woocommerce,telegram', [$parentId]);
            $result = OSH_Campaign_Announcements::create($campaignId, 'before_after_percent', ['telegram']);
            $this->assertTrue($result['ok'], (string) ($result['error'] ?? ''));
            $this->assertSame([], $result['warnings'], 'the variable parent placeholder must not create a warning');
            $announcementId = $this->trackedAnnouncement($result);
            $text = (string) OSH_Campaign_Announcements::part($announcementId, 'telegram', 1)->text;
            foreach ($variationNames as $name) {
                $this->assertStringContainsString($name, $text);
            }
            $this->assertSame(2, substr_count($text, 'https://t.me/osh_phpunit_channel/55'));
            $this->assertStringContainsString($this->expectedMoney(200000), $text);
            $this->assertStringContainsString($this->expectedMoney(180000), $text);
        } finally {
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_refresh_status_derives_header_from_current_parts(): void
    {
        global $wpdb;
        $now = current_time('mysql');
        $wpdb->insert(OSH_Campaign_Announcements::table(), [
            'campaign_id' => 0,
            'template' => 'before_after',
            'channels' => 'telegram,bale',
            'status' => 'pending',
            'created_by' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $announcementId = (int) $wpdb->insert_id;
        $this->announcementIds[] = $announcementId;
        $insertPart = static function (string $channel, string $status) use ($wpdb, $announcementId, $now): void {
            $wpdb->insert(OSH_Campaign_Announcements::partsTable(), [
                'announcement_id' => $announcementId,
                'channel_key' => $channel,
                'part_no' => 1,
                'parts_total' => 1,
                'text' => 'text',
                'status' => $status,
                'remote_id' => $status === 'done' ? '55' : '',
                'job_id' => 0,
                'error' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        };
        $insertPart('telegram', 'pending');
        $insertPart('bale', 'done');
        OSH_Campaign_Announcements::refreshStatus($announcementId);
        $this->assertSame('pending', $this->announcementStatus($announcementId));
        $wpdb->update(OSH_Campaign_Announcements::partsTable(), ['status' => 'done', 'remote_id' => '66'], ['announcement_id' => $announcementId, 'channel_key' => 'telegram']);
        OSH_Campaign_Announcements::refreshStatus($announcementId);
        $this->assertSame('done', $this->announcementStatus($announcementId));
        $wpdb->update(OSH_Campaign_Announcements::partsTable(), ['status' => 'unknown'], ['announcement_id' => $announcementId, 'channel_key' => 'telegram']);
        OSH_Campaign_Announcements::refreshStatus($announcementId);
        $this->assertSame('needs_review', $this->announcementStatus($announcementId));
        $wpdb->update(OSH_Campaign_Announcements::partsTable(), ['status' => 'failed'], ['announcement_id' => $announcementId, 'channel_key' => 'telegram']);
        OSH_Campaign_Announcements::refreshStatus($announcementId);
        $this->assertSame('failed', $this->announcementStatus($announcementId));
        $wpdb->delete(OSH_Campaign_Announcements::partsTable(), ['announcement_id' => $announcementId]);
        OSH_Campaign_Announcements::refreshStatus($announcementId);
        $this->assertSame('failed', $this->announcementStatus($announcementId), 'no parts is reported as failed, never stuck pending');
    }

    public function test_end_notice_on_near_limit_message_stays_under_api_limit_and_long_edit_is_rejected(): void
    {
        global $wpdb;
        $snapshot = $this->channelSnapshot('telegram');
        $requests = [];
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-ANN9', '@osh_phpunit_channel');
            $chunks = OSH_Campaign_Announcements::splitMessage('کمپین طولانی', [str_repeat('متن ', 1200), str_repeat('دیگر ', 1200)]);
            $this->assertNotEmpty($chunks);
            $longest = '';
            foreach ($chunks as $chunk) {
                $this->assertLessThanOrEqual(OSH_Templates::TEXT_LIMIT, mb_strlen($chunk) + 2 + mb_strlen('⏹ پایان کمپین'));
                if (mb_strlen($chunk) > mb_strlen($longest)) {
                    $longest = $chunk;
                }
            }
            [$campaignId, $productIds] = $this->setupCampaign(1);
            $productId = $productIds[0];
            OSH_Channel_State::record($productId, 0, 'telegram', 'published', [
                'remote_id' => '55',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($productId), 'telegram'),
            ]);
            $announcementId = $this->trackedAnnouncement(OSH_Campaign_Announcements::create($campaignId, 'price_only', ['telegram']));
            $sendJob = $this->announcementJobs($announcementId)[0];
            add_filter('pre_http_request', $this->httpResponses([self::response(200, ['ok' => true, 'result' => ['message_id' => 9005]])], $requests), 10, 3);
            OSH_Plugin::processJob((int) $sendJob->id);
            remove_all_filters('pre_http_request');
            $this->assertSame('done', OSH_Campaign_Announcements::part($announcementId, 'telegram', 1)->status);

            // Simulate the longest split chunk stored on the part before ending.
            $wpdb->update(OSH_Campaign_Announcements::partsTable(), ['text' => $longest], ['announcement_id' => $announcementId, 'channel_key' => 'telegram']);
            update_option('osh_campaign_announcement_policy', 'notice', false);
            OSH_Campaign_Announcements::onCampaignEnd($campaignId);
            $editJobs = $this->announcementJobs($announcementId, 'announce_campaign_edit');
            $this->assertCount(1, $editJobs);
            $editPayload = json_decode((string) $editJobs[0]->payload, true);
            $this->assertLessThanOrEqual(OSH_Templates::TEXT_LIMIT, mb_strlen((string) $editPayload['text']));
            $this->assertStringContainsString('پایان کمپین', (string) $editPayload['text']);
            delete_option('osh_campaign_announcement_policy');

            // The connector refuses an over-limit edit before any HTTP request.
            $overLimit = str_repeat('x', OSH_Templates::TEXT_LIMIT + 1);
            $editJobId = (int) OSH_Queue::enqueue('telegram', 'announce_campaign_edit', [
                'announcement_id' => 0,
                'part_no' => 0,
                'channel' => 'telegram',
                'text' => $overLimit,
                'remote_id' => '55',
            ], 'qa:overlimit:' . wp_generate_password(6, false));
            $requestsBefore = count($requests);
            OSH_Plugin::processJob($editJobId);
            $this->assertSame('failed', $this->jobRow($editJobId)->status);
            $this->assertStringContainsString('محدودیت مجاز', (string) $this->jobRow($editJobId)->error);
            $this->assertSame($requestsBefore, count($requests));
            $this->deleteJobRow($editJobId);
        } finally {
            remove_all_filters('pre_http_request');
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_end_policy_keeps_message_or_edits_same_message_once_without_new_post(): void
    {
        global $wpdb;
        $snapshot = $this->channelSnapshot('telegram');
        $oldPolicy = get_option('osh_campaign_announcement_policy', '__missing__');
        $requests = [];
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-ANN3', '@osh_phpunit_channel');
            [$campaignId, $productIds] = $this->setupCampaign(1);
            $productId = $productIds[0];
            OSH_Channel_State::record($productId, 0, 'telegram', 'published', [
                'remote_id' => '55',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($productId), 'telegram'),
            ]);

            $announcementId = $this->trackedAnnouncement(OSH_Campaign_Announcements::create($campaignId, 'before_after_percent', ['telegram']));
            $sendJobId = (int) $this->announcementJobs($announcementId)[0]->id;
            add_filter('pre_http_request', $this->httpResponses([self::response(200, ['ok' => true, 'result' => ['message_id' => 9001]])], $requests), 10, 3);
            OSH_Plugin::processJob($sendJobId);
            remove_all_filters('pre_http_request');
            $this->assertSame('done', OSH_Campaign_Announcements::part($announcementId, 'telegram', 1)->status);

            // Default policy is "keep": no edit and no new message.
            delete_option('osh_campaign_announcement_policy');
            $this->assertSame('keep', OSH_Campaign_Announcements::policy());
            OSH_Campaign_Announcements::onCampaignEnd($campaignId);
            $this->assertCount(0, $this->announcementJobs($announcementId, 'announce_campaign_edit'));
            $this->assertCount(1, $this->announcementJobs($announcementId, 'announce_campaign'));

            // Policy "notice": one edit of the existing message, never a new announcement.
            update_option('osh_campaign_announcement_policy', 'notice', false);
            $this->assertSame('notice', OSH_Campaign_Announcements::policy());
            OSH_Campaign_Announcements::onCampaignEnd($campaignId);
            $editJobs = $this->announcementJobs($announcementId, 'announce_campaign_edit');
            $this->assertCount(1, $editJobs);
            $this->assertSame('announce-end:' . $announcementId . ':telegram:1', $editJobs[0]->dedupe_key);
            $this->assertCount(1, $this->announcementJobs($announcementId, 'announce_campaign'));
            $editedPart = OSH_Campaign_Announcements::part($announcementId, 'telegram', 1);
            $this->assertSame('pending', $editedPart->status);
            $this->assertStringContainsString('پایان کمپین', (string) $editedPart->text);
            $this->assertSame('9001', $editedPart->remote_id);

            add_filter('pre_http_request', $this->httpResponses([self::response(200, ['ok' => true, 'result' => ['message_id' => 9001]])], $requests), 10, 3);
            OSH_Plugin::processJob((int) $editJobs[0]->id);
            remove_all_filters('pre_http_request');
            $this->assertSame('done', $this->jobRow((int) $editJobs[0]->id)->status);
            $finalPart = OSH_Campaign_Announcements::part($announcementId, 'telegram', 1);
            $this->assertSame('done', $finalPart->status);
            $this->assertSame('9001', $finalPart->remote_id);
            $editRequests = array_values(array_filter($requests, static fn ($r) => str_contains($r['url'], '/editMessageText')));
            $this->assertCount(1, $editRequests);
            $this->assertSame('9001', (string) $editRequests[0]['body']['message_id']);
            $this->assertStringContainsString('پایان کمپین', (string) $editRequests[0]['body']['text']);

            // Repeating the end hook never edits or posts again.
            OSH_Campaign_Announcements::onCampaignEnd($campaignId);
            $this->assertCount(1, $this->announcementJobs($announcementId, 'announce_campaign_edit'));
            $this->assertCount(1, $this->announcementJobs($announcementId, 'announce_campaign'));

            // Real campaign end invokes the announcement policy independently.
            [$secondCampaign, $secondProducts] = $this->setupCampaign(1);
            OSH_Channel_State::record($secondProducts[0], 0, 'telegram', 'published', [
                'remote_id' => '77',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($secondProducts[0]), 'telegram'),
            ]);
            $secondAnnouncement = $this->trackedAnnouncement(OSH_Campaign_Announcements::create($secondCampaign, 'before_after', ['telegram']));
            $secondSendJob = (int) $this->announcementJobs($secondAnnouncement)[0]->id;
            add_filter('pre_http_request', $this->httpResponses([self::response(200, ['ok' => true, 'result' => ['message_id' => 9002]])], $requests), 10, 3);
            OSH_Plugin::processJob($secondSendJob);
            remove_all_filters('pre_http_request');
            $endResult = OSH_Campaigns::end($secondCampaign, 'COMPLETED');
            $this->assertTrue((bool) ($endResult['ok'] ?? false), (string) ($endResult['error'] ?? ''));
            $secondEdits = $this->announcementJobs($secondAnnouncement, 'announce_campaign_edit');
            $this->assertCount(1, $secondEdits);
            $this->assertCount(1, $this->announcementJobs($secondAnnouncement, 'announce_campaign'));

            // An exception inside the announcement policy never reverts the finished campaign.
            [$thirdCampaign, $thirdProducts] = $this->setupCampaign(1);
            OSH_Channel_State::record($thirdProducts[0], 0, 'telegram', 'published', [
                'remote_id' => '88',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($thirdProducts[0]), 'telegram'),
            ]);
            $thirdAnnouncement = $this->trackedAnnouncement(OSH_Campaign_Announcements::create($thirdCampaign, 'price_only', ['telegram']));
            $thirdSendJob = (int) $this->announcementJobs($thirdAnnouncement)[0]->id;
            add_filter('pre_http_request', $this->httpResponses([self::response(200, ['ok' => true, 'result' => ['message_id' => 9003]])], $requests), 10, 3);
            OSH_Plugin::processJob($thirdSendJob);
            remove_all_filters('pre_http_request');
            $partsTable = OSH_Campaign_Announcements::partsTable();
            $throwOnAnnouncements = static function (string $query) use ($partsTable): string {
                if (stripos($query, $partsTable) !== false) {
                    throw new \RuntimeException('announcement storage failure');
                }
                return $query;
            };
            add_filter('query', $throwOnAnnouncements, 999);
            try {
                $thirdEnd = OSH_Campaigns::end($thirdCampaign, 'COMPLETED');
            } finally {
                remove_filter('query', $throwOnAnnouncements, 999);
            }
            $this->assertTrue((bool) ($thirdEnd['ok'] ?? false), 'announcement failure must not roll back the campaign end');
            $this->assertSame('COMPLETED', (string) $wpdb->get_var($wpdb->prepare('SELECT status FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $thirdCampaign)));
            $this->assertEqualsWithDelta(200000.0, (float) OSH_Plugin::channelPrice($thirdProducts[0], 'telegram'), 0.01);
        } finally {
            remove_all_filters('pre_http_request');
            remove_all_filters('query');
            if ($oldPolicy === '__missing__') {
                delete_option('osh_campaign_announcement_policy');
            } else {
                update_option('osh_campaign_announcement_policy', $oldPolicy, false);
            }
            $this->restoreChannel('telegram', $snapshot);
        }
    }
}
