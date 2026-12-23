<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use OSH_Admin_Channels;
use OSH_Admin_Operations;
use OSH_Admin_Products;
use OSH_Campaign_Announcements;
use OSH_Channel_State;
use OSH_Plugin;
use OSH_Pricing;
use OSH_Publication;
use OSH_Queue;
use OSH_Templates;
use OSH_Tasks;
use OSH_Tracking;
use OSH_Upgrades;
use WP_Error;

/** Phases 2-7: public links, effective price source, inline buttons, bulk publication, auto publish, dashboards and migration. */
final class PublishingWorkflowTest extends OshIntegrationTestCase
{
    /** @var int[] */
    private array $productIds = [];
    /** @var int[] */
    private array $jobIds = [];
    /** @var string[] */
    private array $taskIds = [];
    /** @var int[] */
    private array $templateIds = [];

    private function makeTestProduct(array $args = []): int
    {
        $product = $this->makeProduct($args);
        $this->productIds[] = $product->get_id();
        return $product->get_id();
    }

    private function makeVariable(): array
    {
        $parent = $this->makeVariableProduct([5, 7]);
        $this->productIds[] = $parent->get_id();
        $variationIds = array_map('intval', $parent->get_children());
        sort($variationIds);
        return [$parent->get_id(), $variationIds];
    }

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

    private function addHistory(int $productId, string $channel, float $oldPrice, float $newPrice, int $variationId = 0, int $ruleId = 0, string $batch = 'batch_test', string $status = 'applied'): void
    {
        global $wpdb;
        $wpdb->insert(OSH_Plugin::table('price_history'), [
            'batch_id' => $batch,
            'created_at' => current_time('mysql'),
            'user_id' => 1,
            'channel_key' => $channel,
            'rule_id' => $ruleId,
            'product_id' => $productId,
            'variation_id' => $variationId,
            'old_price' => $oldPrice,
            'new_price' => $newPrice,
            'status' => $status,
        ], ['%s', '%s', '%d', '%s', '%d', '%d', '%d', '%f', '%f', '%s']);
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

    private function enqueueTestJob(string $channel, string $action, array $payload, string $dedupe = ''): int
    {
        $jobId = (int) OSH_Queue::enqueue($channel, $action, $payload, $dedupe);
        if ($jobId > 0) {
            $this->jobIds[] = $jobId;
        }
        return $jobId;
    }

    private function jobRow(int $jobId): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('jobs') . ' WHERE id = %d', $jobId)) ?: null;
    }

    /** @param array<int, array{url:string, body:array}> $requests */
    private function httpMock(int $code, array $body, array &$requests, ?\Closure $responder = null): callable
    {
        return static function ($preempt, $args, $url) use ($code, $body, &$requests, $responder) {
            $request = ['url' => (string) $url, 'body' => (array) ($args['body'] ?? [])];
            $requests[] = $request;
            if ($responder) {
                $custom = $responder($request, count($requests));
                if ($custom !== null) {
                    return $custom;
                }
            }
            return [
                'response' => ['code' => $code, 'message' => $code === 200 ? 'OK' : 'Error'],
                'body' => wp_json_encode($body),
                'headers' => [],
                'cookies' => [],
            ];
        };
    }

    private function expectedMoney(float $amount): string
    {
        return html_entity_decode(wp_strip_all_tags(wc_price($amount)), ENT_QUOTES, 'UTF-8');
    }

    protected function tearDown(): void
    {
        global $wpdb;
        if ($this->productIds) {
            $placeholders = implode(',', array_fill(0, count($this->productIds), '%d'));
            foreach (['channel_prices', 'channel_product_state'] as $table) {
                $wpdb->query($wpdb->prepare('DELETE FROM ' . OSH_Plugin::table($table) . " WHERE product_id IN ({$placeholders})", ...$this->productIds));
            }
        }
        foreach (array_unique($this->jobIds) as $jobId) {
            $this->deleteJobRow($jobId);
        }
        foreach (array_unique($this->taskIds) as $taskId) {
            $this->deleteTaskRow($taskId);
        }
        foreach ($this->templateIds as $templateId) {
            $wpdb->delete(OSH_Plugin::table('templates'), ['id' => $templateId], ['%d']);
        }
        foreach ($this->productIds as $productId) {
            $this->deleteProduct($productId);
        }
        $this->productIds = [];
        $this->jobIds = [];
        $this->taskIds = [];
        $this->templateIds = [];
        parent::tearDown();
    }

    public function test_effective_price_source_for_simple_variable_and_direct_variation(): void
    {
        $productId = $this->makeTestProduct(['regular_price' => 200000, 'stock' => 5]);
        $product = wc_get_product($productId);
        $product->set_sale_price('180000');
        $product->save();
        $product = wc_get_product($productId);

        $info = OSH_Admin_Products::effectivePriceInfo($product, 'telegram');
        $this->assertTrue($info['ok']);
        $this->assertSame('site', $info['source']);
        $this->assertEqualsWithDelta(180000.0, $info['min'], 0.01);
        $this->assertEqualsWithDelta(180000.0, $info['max'], 0.01);
        $this->assertEqualsWithDelta(200000.0, $info['regular'], 0.01);
        $this->assertSame(OSH_Pricing::sourceLabel('site'), $info['label']);

        $this->setChannelPrice($productId, 'telegram', 150000, 0, 'manual');
        $info = OSH_Admin_Products::effectivePriceInfo($product, 'telegram');
        $this->assertSame('channel', $info['source']);
        $this->assertEqualsWithDelta(150000.0, $info['min'], 0.01);
        $this->assertNull($info['regular'], 'a channel override must not be compared with the site regular price');

        $this->setChannelPrice($productId, 'telegram', 140000, 0, 'rule', 7);
        $info = OSH_Admin_Products::effectivePriceInfo($product, 'telegram');
        $this->assertSame('rule', $info['source']);
        $this->assertSame(7, $info['owner_id']);

        $this->setChannelPrice($productId, 'telegram', 120000, 0, 'campaign', 9);
        $info = OSH_Admin_Products::effectivePriceInfo($product, 'telegram');
        $this->assertSame('campaign', $info['source']);
        $this->assertEqualsWithDelta(120000.0, $info['price'], 0.01);
        $this->assertNull($info['regular']);
        // Campaign history supplies the channel's own previous price.
        $this->addHistory($productId, 'telegram', 150000, 120000, 0, 9, 'cmp_9_test');
        $info = OSH_Admin_Products::effectivePriceInfo($product, 'telegram');
        $this->assertEqualsWithDelta(150000.0, $info['regular'], 0.01);

        // A zero channel price row is ignored and the effective site price is kept.
        $this->setChannelPrice($productId, 'telegram', 0, 0, 'manual');
        $info = OSH_Admin_Products::effectivePriceInfo($product, 'telegram');
        $this->assertSame('site', $info['source']);
        $this->assertEqualsWithDelta(180000.0, $info['min'], 0.01);

        [$variableId, $variationIds] = $this->makeVariable();
        $variable = wc_get_product($variableId);
        $info = OSH_Admin_Products::effectivePriceInfo($variable, 'telegram');
        $this->assertTrue($info['ok']);
        $this->assertSame('site', $info['source']);
        $this->assertEqualsWithDelta(100000.0, $info['min'], 0.01);
        $this->assertEqualsWithDelta(101000.0, $info['max'], 0.01);

        // A partial channel price set is rejected instead of mixing sources.
        $this->setChannelPrice($variableId, 'telegram', 90000, $variationIds[0], 'manual');
        $info = OSH_Admin_Products::effectivePriceInfo($variable, 'telegram');
        $this->assertFalse($info['ok']);
        $this->assertStringContainsString('همه تنوع‌ها', $info['reason']);
        $variation = wc_get_product($variationIds[0]);
        $direct = OSH_Admin_Products::effectivePriceInfo($variation, 'telegram');
        $this->assertTrue($direct['ok']);
        $this->assertSame('channel', $direct['source']);
        $this->assertEqualsWithDelta(90000.0, $direct['min'], 0.01);

        $this->setChannelPrice($variableId, 'telegram', 95000, $variationIds[1], 'manual');
        $info = OSH_Admin_Products::effectivePriceInfo($variable, 'telegram');
        $this->assertTrue($info['ok']);
        $this->assertSame('channel', $info['source']);
        $this->assertEqualsWithDelta(90000.0, $info['min'], 0.01);
        $this->assertEqualsWithDelta(95000.0, $info['max'], 0.01);
    }

    public function test_public_link_gate_blocks_local_urls_and_explicit_qa_switch_allows_demo(): void
    {
        $snapshot = $this->channelSnapshot('telegram');
        $oldPrivate = get_option('osh_allow_private_links', '__missing__');
        $localHome = static fn () => 'http://127.0.0.1:8098';
        $requests = [];
        $mock = $this->httpMock(200, ['ok' => true, 'result' => ['message_id' => 700]], $requests);
        add_filter('home_url', $localHome, 10, 1);
        add_filter('pre_http_request', $mock, 10, 3);
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-LINK', '999');
            $productId = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $product = wc_get_product($productId);

            $this->assertSame('http://127.0.0.1:8098', home_url());
            $this->assertSame('', OSH_Tracking::publicLink($product, 'telegram'));
            $this->assertFalse(OSH_Tracking::isPublicUrl('http://127.0.0.1:8098/product/1'));
            $check = OSH_Admin_Channels::canPublish($productId, 'telegram');
            $this->assertFalse($check['ok']);
            $this->assertStringContainsString('نشانی عمومی', $check['reason']);
            $readiness = array_column(OSH_Admin_Channels::readiness($productId, 'telegram'), null, 'key');
            $this->assertFalse($readiness['link']['ok']);

            update_option('osh_allow_private_links', 'yes', false);
            $this->assertTrue(OSH_Tracking::allowPrivateLinks());
            $this->assertStringContainsString('http://127.0.0.1:8098', OSH_Tracking::publicLink($product, 'telegram'));
            $check = OSH_Admin_Channels::canPublish($productId, 'telegram');
            $this->assertTrue($check['ok'], $check['reason']);
            $this->assertSame('site', $check['source']);

            // Sync of an already published message must stop in a real environment without a public URL.
            update_option('osh_allow_private_links', 'no', false);
            OSH_Channel_State::record($productId, 0, 'telegram', 'published', [
                'remote_id' => '700',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint($product, 'telegram'),
            ]);
            $jobId = $this->enqueueTestJob('telegram', 'sync_product', ['product_id' => $productId], 'sync:telegram:' . $productId);
            OSH_Plugin::processJob($jobId);
            $job = $this->jobRow($jobId);
            $this->assertSame('failed', $job->status);
            $this->assertStringContainsString('نشانی عمومی', (string) $job->error);
            $this->assertSame([], $requests, 'no request may be sent without a public product link');

            // Explicit QA switch allows the local demo only when intentionally enabled.
            update_option('osh_allow_private_links', 'yes', false);
            $jobId2 = $this->enqueueTestJob('telegram', 'sync_product', ['product_id' => $productId], 'sync:telegram:' . $productId);
            OSH_Plugin::processJob($jobId2);
            $this->assertSame('done', $this->jobRow($jobId2)->status);
            $this->assertCount(1, $requests);
            $this->assertStringContainsString('/editMessageText', $requests[0]['url']);
            $markup = json_decode((string) ($requests[0]['body']['reply_markup'] ?? ''), true);
            $this->assertStringContainsString('http://127.0.0.1:8098', (string) ($markup['inline_keyboard'][0][0]['url'] ?? ''));
        } finally {
            remove_filter('home_url', $localHome, 10);
            remove_filter('pre_http_request', $mock, 10);
            if ($oldPrivate === '__missing__') {
                delete_option('osh_allow_private_links');
            } else {
                update_option('osh_allow_private_links', $oldPrivate, false);
            }
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_templates_render_site_price_and_inline_button_falls_back_for_telegram_and_bale(): void
    {
        foreach (['telegram', 'bale'] as $channel) {
            $snapshot = $this->channelSnapshot($channel);
            $requests = [];
            $token = '123456:PHPUNIT-' . strtoupper($channel);
            $chat = $channel === 'telegram' ? '999' : '@bale_phpunit_channel';
            $mock = static function ($preempt, $args, $url) use (&$requests, $channel) {
                $request = ['url' => (string) $url, 'body' => (array) ($args['body'] ?? [])];
                $requests[] = $request;
                if (isset($request['body']['reply_markup'])) {
                    // Telegram rejects with HTTP 400; Bale is tested with a definitive
                    // HTTP 200 {ok:false,error_code:400} envelope as well.
                    if ($channel === 'bale') {
                        return [
                            'response' => ['code' => 200, 'message' => 'OK'],
                            'body' => wp_json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: inline keyboard is not supported']),
                            'headers' => [],
                            'cookies' => [],
                        ];
                    }
                    return [
                        'response' => ['code' => 400, 'message' => 'Bad Request'],
                        'body' => wp_json_encode(['ok' => false, 'description' => "Bad Request: can't parse inline keyboard button: reply_markup unsupported"]),
                        'headers' => [],
                        'cookies' => [],
                    ];
                }
                return [
                    'response' => ['code' => 200, 'message' => 'OK'],
                    'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 8800]]),
                    'headers' => [],
                    'cookies' => [],
                ];
            };
            add_filter('pre_http_request', $mock, 10, 3);
            try {
                $this->verifyChannel($channel, $token, $chat);
                $productId = $this->makeTestProduct(['regular_price' => 200000, 'stock' => 5]);
                $product = wc_get_product($productId);
                $product->set_sale_price('180000');
                $product->save();
                $product = wc_get_product($productId);

                $saved = OSH_Templates::save([
                    'name' => 'OSH PHPUnit Template',
                    'channel_key' => '',
                    'body' => "{title}\nقیمت: {price}\nمنبع: {price_source}\n{link}",
                    'is_active' => 1,
                ]);
                $this->assertTrue($saved['ok']);
                $templateId = (int) $saved['id'];
                $this->templateIds[] = $templateId;

                $render = OSH_Templates::renderForProduct($product, $channel, $templateId);
                $this->assertTrue($render['ok'], (string) ($render['error'] ?? ''));
                $this->assertStringContainsString($this->expectedMoney(180000), $render['text']);
                $this->assertStringContainsString(OSH_Pricing::sourceLabel('site'), $render['text']);
                $this->assertStringContainsString('utm_source=' . $channel, $render['text']);
                $this->assertSame(OSH_Pricing::sourceLabel('site'), $render['price_source']);
                $this->assertStringContainsString('http://', $render['link']);

                $jobId = $this->enqueueTestJob($channel, 'publish_product', ['product_id' => $productId], 'publish:' . $channel . ':' . $productId);
                OSH_Plugin::processJob($jobId);
                $job = $this->jobRow($jobId);
                $this->assertSame('done', $job->status, (string) $job->error);
                $this->assertCount(2, $requests, 'button rejection must be retried once without the button');
                $firstMarkup = json_decode((string) ($requests[0]['body']['reply_markup'] ?? ''), true);
                $this->assertSame('مشاهده محصول و ثبت سفارش', (string) ($firstMarkup['inline_keyboard'][0][0]['text'] ?? ''));
                $this->assertStringContainsString('utm_source=' . $channel, (string) ($firstMarkup['inline_keyboard'][0][0]['url'] ?? ''));
                $this->assertArrayNotHasKey('reply_markup', $requests[1]['body']);
                $this->assertStringContainsString('/sendMessage', $requests[1]['url']);
                $state = OSH_Channel_State::get($productId, 0, $channel);
                $this->assertSame('published', $state->state);
                $this->assertSame('8800', $state->remote_id);
            } finally {
                remove_filter('pre_http_request', $mock, 10);
                $this->restoreChannel($channel, $snapshot);
            }
        }
    }

    public function test_publication_status_preview_bulk_task_pause_resume_and_auto_publish(): void
    {
        $snapshot = $this->channelSnapshot('telegram');
        $oldAuto = get_option('osh_auto_publish_new_telegram', '__missing__');
        $requests = [];
        $mock = $this->httpMock(200, ['ok' => true, 'result' => ['message_id' => 9050]], $requests);
        add_filter('pre_http_request', $mock, 10, 3);
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-PUB', '999');
            $p1 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $p2 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $p3 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $p4 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $p1Product = wc_get_product($p1);
            OSH_Channel_State::record($p1, 0, 'telegram', 'published', [
                'remote_id' => '101',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint($p1Product, 'telegram'),
            ]);
            OSH_Channel_State::record($p2, 0, 'telegram', 'failed', ['error' => 'boom']);

            $this->assertSame('published', OSH_Publication::statusFor($p1, 'telegram')['status']);
            $this->assertSame('هماهنگ', OSH_Publication::statusFor($p1, 'telegram')['coordination']);
            $this->assertSame('failed', OSH_Publication::statusFor($p2, 'telegram')['status']);
            $this->assertSame('boom', OSH_Publication::statusFor($p2, 'telegram')['error']);
            $this->assertSame('unpublished', OSH_Publication::statusFor($p3, 'telegram')['status']);

            // Site drift is visible before the channel post is updated.
            OSH_Channel_State::record($p1, 0, 'telegram', 'published', [
                'remote_id' => '101',
                'remote_kind' => 'text',
                'fingerprint' => 'stale-fingerprint',
            ]);
            $drift = OSH_Publication::statusFor($p1, 'telegram');
            $this->assertSame('needs_review', $drift['status']);
            $this->assertTrue($drift['drift']);
            $this->assertStringContainsString('تغییر', $drift['error']);
            OSH_Channel_State::record($p1, 0, 'telegram', 'published', [
                'remote_id' => '101',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($p1), 'telegram'),
            ]);

            // Status/channel filters and pagination.
            $published = OSH_Publication::statuses(['channel' => 'telegram', 'status' => 'published', 'per_page' => 1]);
            $this->assertSame(1, $published['total']);
            $this->assertCount(1, $published['rows']);
            $this->assertSame($p1, (int) $published['rows'][0]['product_id']);
            $failed = OSH_Publication::statuses(['channel' => 'telegram', 'status' => 'failed']);
            $this->assertSame([$p2], array_map(static fn ($row) => (int) $row['product_id'], $failed['rows']));
            $bale = OSH_Publication::statuses(['channel' => 'bale']);
            $this->assertNotEmpty($bale['rows']);
            $this->assertSame(['bale'], array_values(array_unique(array_column($bale['rows'], 'channel'))));
            $balePublished = OSH_Publication::statuses(['channel' => 'bale', 'status' => 'published']);
            $this->assertSame([], $balePublished['rows']);
            $unpublishedPage1 = OSH_Publication::statuses(['channel' => 'telegram', 'status' => 'unpublished', 'per_page' => 1, 'page' => 1]);
            $unpublishedPage2 = OSH_Publication::statuses(['channel' => 'telegram', 'status' => 'unpublished', 'per_page' => 1, 'page' => 2]);
            $this->assertSame(2, $unpublishedPage1['total']);
            $this->assertSame(2, $unpublishedPage1['pages']);
            $this->assertCount(1, $unpublishedPage1['rows']);
            $this->assertCount(1, $unpublishedPage2['rows']);
            $this->assertNotSame((int) $unpublishedPage1['rows'][0]['product_id'], (int) $unpublishedPage2['rows'][0]['product_id']);

            // Preview is server-side and distinguishes edit/new/blocked.
            $preview = OSH_Publication::preview([$p1 . ':telegram', $p3 . ':telegram', '999999:telegram', 'bad', $p1 . ':unknown']);
            $byPair = array_column($preview['items'], null, 'pair');
            $this->assertCount(3, $preview['items']);
            $this->assertSame('edit', $byPair[$p1 . ':telegram']['action']);
            $this->assertSame('new', $byPair[$p3 . ':telegram']['action']);
            $this->assertSame('blocked', $byPair['999999:telegram']['action']);
            $this->assertSame(['new' => 1, 'edit' => 1, 'blocked' => 1], $preview['counts']);
            $this->assertSame([[$p1, 'telegram'], [$p3, 'telegram'], [999999, 'telegram']], OSH_Publication::normalizePairs([$p1 . ':telegram', $p3 . ':telegram', '999999:telegram', 'bad', $p1 . ':unknown', $p1 . ':telegram']));

            // Bulk publication task uses the existing task queue and the single publish path.
            $start = OSH_Publication::start([$p1 . ':telegram', $p3 . ':telegram']);
            $this->assertTrue($start['ok']);
            $taskId = (string) $start['task'];
            $this->taskIds[] = $taskId;
            $task = OSH_Tasks::get($taskId);
            $this->assertSame('bulk_publish', $task->type);
            $this->assertSame('pending', $task->status);

            $firstChunk = OSH_Tasks::process($taskId, 1);
            $this->assertTrue($firstChunk['ok']);
            $this->assertFalse($firstChunk['done']);
            $this->assertSame(1, $firstChunk['success']);
            $task = OSH_Tasks::get($taskId);
            $this->assertSame(1, (int) $task->cursor_pos);
            $jobsTable = OSH_Plugin::table('jobs');
            $this->assertSame(1, (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT COUNT(*) FROM {$jobsTable} WHERE dedupe_key IN (%s, %s)", 'sync:telegram:' . $p1, 'publish:telegram:' . $p3)));

            $paused = OSH_Publication::pauseTask($taskId);
            $this->assertTrue($paused['ok']);
            $this->assertSame('paused', OSH_Tasks::get($taskId)->status);
            $blocked = OSH_Tasks::process($taskId, 1);
            $this->assertFalse($blocked['ok'], 'a paused task must not process chunks');
            $this->assertSame(1, (int) OSH_Tasks::get($taskId)->cursor_pos);

            $resumed = OSH_Publication::resumeTask($taskId);
            $this->assertTrue($resumed['ok']);
            $secondChunk = OSH_Tasks::process($taskId, 1);
            $this->assertTrue($secondChunk['done']);
            $task = OSH_Tasks::get($taskId);
            $this->assertSame('done', $task->status);
            $this->assertSame(2, (int) $task->cursor_pos);
            $syncJobId = (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT id FROM {$jobsTable} WHERE dedupe_key = %s ORDER BY id DESC LIMIT 1", 'sync:telegram:' . $p1));
            $publishJobId = (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT id FROM {$jobsTable} WHERE dedupe_key = %s ORDER BY id DESC LIMIT 1", 'publish:telegram:' . $p3));
            $this->jobIds[] = $syncJobId;
            $this->jobIds[] = $publishJobId;
            $this->assertGreaterThan(0, $syncJobId);
            $this->assertGreaterThan(0, $publishJobId);
            OSH_Plugin::processJob($syncJobId);
            OSH_Plugin::processJob($publishJobId);
            $this->assertSame('done', $this->jobRow($syncJobId)->status);
            $this->assertSame('done', $this->jobRow($publishJobId)->status);
            $this->assertSame('published', OSH_Channel_State::get($p3, 0, 'telegram')->state);

            // Auto publication of a new product is off by default and per-channel opt-in.
            update_option('osh_auto_publish_new_telegram', 'no', false);
            $autoOff = OSH_Publication::autoPublishNewProduct($p4);
            $this->assertSame([], $autoOff);
            $this->assertSame(0, (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT COUNT(*) FROM {$jobsTable} WHERE dedupe_key = %s", 'publish:telegram:' . $p4)));

            update_option('osh_auto_publish_new_telegram', 'yes', false);
            $draft = new \WC_Product_Simple();
            $draft->set_name('OSH PHPUnit Auto Draft');
            $draft->set_regular_price('50000');
            $draft->set_status('draft');
            $draft->save();
            $draftId = $draft->get_id();
            $this->productIds[] = $draftId;
            wp_update_post(['ID' => $draftId, 'post_status' => 'publish']);
            $autoJobId = (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT id FROM {$jobsTable} WHERE dedupe_key = %s ORDER BY id DESC LIMIT 1", 'publish:telegram:' . $draftId));
            $this->jobIds[] = $autoJobId;
            $this->assertGreaterThan(0, $autoJobId, 'a newly published product is auto-queued only when the channel option is explicitly on');
            $this->assertSame(0, OSH_Publication::autoPublishNewProduct($draftId)['telegram'] ?? 0);
            // A product created directly with publish status goes through woocommerce_new_product.
            $direct = new \WC_Product_Simple();
            $direct->set_name('OSH PHPUnit Auto Direct');
            $direct->set_regular_price('50000');
            $direct->set_status('publish');
            $direct->save();
            $directId = $direct->get_id();
            $this->productIds[] = $directId;
            $directJobId = (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT id FROM {$jobsTable} WHERE dedupe_key = %s ORDER BY id DESC LIMIT 1", 'publish:telegram:' . $directId));
            $this->jobIds[] = $directJobId;
            $this->assertGreaterThan(0, $directJobId, 'woocommerce_new_product auto-queues a directly-created published product when enabled');
            $this->assertSame(1, (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT COUNT(*) FROM {$jobsTable} WHERE dedupe_key = %s", 'publish:telegram:' . $directId)));
        } finally {
            remove_filter('pre_http_request', $mock, 10);
            if ($oldAuto === '__missing__') {
                delete_option('osh_auto_publish_new_telegram');
            } else {
                update_option('osh_auto_publish_new_telegram', $oldAuto, false);
            }
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_coordination_summary_and_new_admin_pages_render(): void
    {
        $snapshot = $this->channelSnapshot('telegram');
        try {
            $p1 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $p2 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $p3 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $p1Product = wc_get_product($p1);
            OSH_Channel_State::record($p1, 0, 'telegram', 'published', [
                'remote_id' => '111',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint($p1Product, 'telegram'),
            ]);
            OSH_Channel_State::record($p2, 0, 'telegram', 'failed', ['error' => 'boom']);
            OSH_Channel_State::record($p3, 0, 'telegram', 'published', [
                'remote_id' => '333',
                'remote_kind' => 'text',
                'fingerprint' => 'stale-fingerprint',
            ]);

            $coord = OSH_Channel_State::coordination('telegram');
            $this->assertSame('needs_review', $coord['status']);
            $this->assertSame(1, $coord['drift']);
            $this->assertSame(1, $coord['counts']['published']);
            $this->assertSame(1, $coord['counts']['failed']);
            $this->assertSame(1, $coord['counts']['needs_review']);
            $this->assertStringContainsString('تغییر', $coord['reason']);
            $this->assertNotSame('', $coord['last_success']);

            // Removing drift leaves the failed item as the next status.
            OSH_Channel_State::record($p3, 0, 'telegram', 'published', [
                'remote_id' => '333',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($p3), 'telegram'),
            ]);
            $coord = OSH_Channel_State::coordination('telegram');
            $this->assertSame('failed', $coord['status']);
            $this->assertSame('boom', $coord['reason']);

            OSH_Channel_State::record($p2, 0, 'telegram', 'published', [
                'remote_id' => '222',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($p2), 'telegram'),
                'error' => null,
            ]);
            $coord = OSH_Channel_State::coordination('telegram');
            $this->assertSame('coordinated', $coord['status']);
            $this->assertSame('هماهنگ', $coord['label']);
            $this->assertSame('none', $coord['next_action']['key']);
            $this->assertSame('', $coord['reason']);

            // A published state without a stored remote id needs review, matching statusFor.
            OSH_Channel_State::record($p3, 0, 'telegram', 'published', [
                'remote_id' => '',
                'remote_kind' => '',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($p3), 'telegram'),
            ]);
            $missingRemote = OSH_Publication::statusFor($p3, 'telegram');
            $this->assertSame('needs_review', $missingRemote['status']);
            $this->assertStringContainsString('شناسهٔ پیام', $missingRemote['error']);
            $coord = OSH_Channel_State::coordination('telegram');
            $this->assertSame('needs_review', $coord['status']);
            $this->assertStringContainsString('شناسهٔ پیام', $coord['reason']);
            OSH_Channel_State::record($p3, 0, 'telegram', 'published', [
                'remote_id' => '333',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($p3), 'telegram'),
            ]);

            // A stale failed job error older than the last success is not shown as current.
            $staleJobId = $this->enqueueTestJob('telegram', 'sync_product', ['product_id' => $p1], 'sync:telegram:' . $p1);
            $GLOBALS['wpdb']->update(OSH_Plugin::table('jobs'), [
                'status' => 'failed',
                'error' => 'stale old failure',
                'updated_at' => '2020-01-01 00:00:00',
                'active_dedupe_key' => null,
            ], ['id' => $staleJobId]);
            $coord = OSH_Channel_State::coordination('telegram');
            $this->assertSame('coordinated', $coord['status']);
            $this->assertSame('', $coord['reason']);
            $GLOBALS['wpdb']->delete(OSH_Plugin::table('jobs'), ['id' => $staleJobId]);

            $oldGet = $_GET;
            $_GET = ['page' => 'osh-publication'];
            try {
                ob_start();
                OSH_Publication::page();
                $html = (string) ob_get_clean();
            } finally {
                $_GET = $oldGet;
            }
            $this->assertStringContainsString('dir="rtl" lang="fa"', $html);
            $this->assertStringContainsString('وضعیت محصولات در کانال‌ها', $html);
            $this->assertStringContainsString('انتشار خودکار محصول جدید', $html);
            $this->assertStringContainsString('وضعیت مستقل سه عملیات هماهنگ', $html);
            $this->assertStringContainsString('data-osh-check-all="osh-publication-items"', $html);
            $this->assertStringContainsString('پیش‌نمایش موارد انتخاب‌شده', $html);
            $this->assertDoesNotMatchRegularExpression('/\son(click|submit|change)\s*=/i', $html);
            $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);

            ob_start();
            OSH_Admin_Operations::pageSync();
            $syncHtml = (string) ob_get_clean();
            $this->assertStringContainsString('هماهنگی آگهی‌ها در کانال‌ها', $syncHtml);
            $this->assertStringContainsString('وضعیت هماهنگی', $syncHtml);

            ob_start();
            OSH_Campaign_Announcements::page();
            $announceHtml = (string) ob_get_clean();
            $this->assertStringContainsString('ساخت و انتشار اطلاعیه', $announceHtml);
            $this->assertStringContainsString('سیاست پایان کمپین', $announceHtml);
            $this->assertStringContainsString('dir="rtl" lang="fa"', $announceHtml);
        } finally {
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_price_change_only_syncs_affected_published_products_and_channel_failures_stay_independent(): void
    {
        global $wpdb;
        $telegramSnapshot = $this->channelSnapshot('telegram');
        $baleSnapshot = $this->channelSnapshot('bale');
        $requests = [];
        $mock = static function ($preempt, $args, $url) use (&$requests) {
            $request = ['url' => (string) $url, 'body' => (array) ($args['body'] ?? [])];
            $requests[] = $request;
            if (str_contains($request['url'], 'api.telegram.org')) {
                return [
                    'response' => ['code' => 400, 'message' => 'Bad Request'],
                    'body' => wp_json_encode(['ok' => false, 'description' => 'Bad Request: message to edit not found']),
                    'headers' => [],
                    'cookies' => [],
                ];
            }
            return [
                'response' => ['code' => 200, 'message' => 'OK'],
                'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 201]]),
                'headers' => [],
                'cookies' => [],
            ];
        };
        add_filter('pre_http_request', $mock, 10, 3);
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-TG', '111');
            $this->verifyChannel('bale', '123456:PHPUNIT-BL', '222');
            $p1 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $p2 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            foreach (['telegram' => '101', 'bale' => '201'] as $channel => $remoteId) {
                OSH_Channel_State::record($p1, 0, $channel, 'published', [
                    'remote_id' => $remoteId,
                    'remote_kind' => 'text',
                    'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($p1), $channel),
                ]);
            }

            $product = wc_get_product($p1);
            $product->set_regular_price('120000');
            $product->save();
            // A second quick change while the first sync is still queued coalesces via the active dedupe key.
            $product = wc_get_product($p1);
            $product->set_regular_price('130000');
            $product->save();

            $jobsTable = OSH_Plugin::table('jobs');
            $syncJobs = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$jobsTable} WHERE action = 'sync_product' AND payload LIKE %s ORDER BY id ASC",
                '%"product_id":' . $p1 . '%'
            )) ?: [];
            $this->assertCount(2, $syncJobs, 'one pending sync per affected channel, no duplicate for rapid changes');
            $byChannel = array_column($syncJobs, null, 'channel_key');
            $this->assertArrayHasKey('telegram', $byChannel);
            $this->assertArrayHasKey('bale', $byChannel);
            $this->assertSame('sync:telegram:' . $p1, $byChannel['telegram']->dedupe_key);
            $this->assertSame('sync:bale:' . $p1, $byChannel['bale']->dedupe_key);
            $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$jobsTable} WHERE payload LIKE %s AND action = 'publish_product'",
                '%"product_id":' . $p2 . '%'
            )), 'an unpublished, unaffected product must never be queued');
            $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$jobsTable} WHERE payload LIKE %s AND action = 'publish_product'",
                '%"product_id":' . $p1 . '%'
            )), 'a normal price change must edit the existing message, never create a new one');

            foreach ($syncJobs as $job) {
                $this->jobIds[] = (int) $job->id;
                OSH_Plugin::processJob((int) $job->id);
            }
            $telegramJob = $this->jobRow((int) $byChannel['telegram']->id);
            $baleJob = $this->jobRow((int) $byChannel['bale']->id);
            $this->assertSame('failed', $telegramJob->status);
            $this->assertStringContainsString('message to edit not found', (string) $telegramJob->error);
            $this->assertSame('done', $baleJob->status);
            $this->assertCount(2, $requests);
            foreach ($requests as $request) {
                $this->assertStringContainsString('/editMessageText', $request['url']);
                $this->assertNotSame('', (string) ($request['body']['message_id'] ?? ''));
            }
            $this->assertSame('101', OSH_Channel_State::get($p1, 0, 'telegram')->remote_id);
            $this->assertSame('published', OSH_Channel_State::get($p1, 0, 'telegram')->state);
            $this->assertNotSame('', (string) OSH_Channel_State::get($p1, 0, 'telegram')->error);
            $baleState = OSH_Channel_State::get($p1, 0, 'bale');
            $this->assertSame('published', $baleState->state);
            $this->assertSame(OSH_Channel_State::fingerprint(wc_get_product($p1), 'bale'), $baleState->fingerprint);
            $this->assertSame('130000', (string) wc_get_product($p1)->get_regular_price(), 'site/WooCommerce price is the source of truth and unaffected by a failed messenger');
            $this->assertSame('needs_review', OSH_Publication::statusFor($p1, 'telegram')['status']);
            $this->assertSame('published', OSH_Publication::statusFor($p1, 'bale')['status']);

            // Stock change follows the exact same affected-product sync path.
            $maxBeforeStock = (int) $wpdb->get_var("SELECT COALESCE(MAX(id),0) FROM {$jobsTable}");
            $stockProduct = wc_get_product($p1);
            $stockProduct->set_stock_quantity(3);
            $stockProduct->save();
            $stockJobs = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$jobsTable} WHERE id > %d AND action = 'sync_product' ORDER BY id ASC",
                $maxBeforeStock
            )) ?: [];
            $this->assertCount(2, $stockJobs);
            foreach ($stockJobs as $job) {
                $this->assertStringContainsString(':' . $p1, (string) $job->dedupe_key);
                $this->jobIds[] = (int) $job->id;
                OSH_Plugin::processJob((int) $job->id);
            }
            $this->assertCount(4, $requests, 'stock sync edits the existing message, never sends a new one');
            $this->assertSame(3, (int) wc_get_product($p1)->get_stock_quantity());
        } finally {
            remove_filter('pre_http_request', $mock, 10);
            $this->restoreChannel('telegram', $telegramSnapshot);
            $this->restoreChannel('bale', $baleSnapshot);
        }
    }

    public function test_variable_variation_and_channel_price_changes_are_detected_as_drift(): void
    {
        [$variableId, $variationIds] = $this->makeVariable();
        $parent = wc_get_product($variableId);
        $initial = OSH_Channel_State::fingerprint($parent, 'telegram');

        $variation = wc_get_product($variationIds[0]);
        $variation->set_regular_price('200000');
        $variation->save();
        $afterVariation = OSH_Channel_State::fingerprint(wc_get_product($variableId), 'telegram');
        $this->assertNotSame($initial, $afterVariation, 'a variation price change must make the parent post stale');

        $this->setChannelPrice($variableId, 'telegram', 150000, $variationIds[0], 'manual');
        $afterChannelPrice = OSH_Channel_State::fingerprint(wc_get_product($variableId), 'telegram');
        $this->assertNotSame($afterVariation, $afterChannelPrice, 'an explicit channel price change must make the parent post stale');

        OSH_Channel_State::record($variableId, 0, 'telegram', 'published', [
            'remote_id' => '4040',
            'remote_kind' => 'text',
            'fingerprint' => $afterVariation,
        ]);
        $status = OSH_Publication::statusFor($variableId, 'telegram');
        $this->assertSame('needs_review', $status['status']);
        $this->assertTrue($status['drift']);

        $this->setChannelPrice($variableId, 'telegram', 160000, $variationIds[1], 'manual');
        $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($variableId), 'telegram');
        $this->assertTrue($info['ok']);
        $this->assertStringContainsString('تا', $info['formatted']);
        $this->assertStringContainsString(OSH_Pricing::sourceLabel('channel'), $info['label']);
    }

    public function test_bulk_task_retry_failed_items_and_paused_task_is_not_auto_recovered(): void
    {
        global $wpdb;
        $snapshot = $this->channelSnapshot('telegram');
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-RETRY', '999');
            $productId = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $taskId = OSH_Tasks::enqueue('bulk_publish', [
                'items' => [],
                'total_items' => 0,
                'queued' => 0,
                'failed' => 1,
                'skipped' => [],
                'failed_items' => [['pair' => $productId . ':telegram', 'reason' => 'fixture']],
            ], 0);
            $this->assertNotSame('', $taskId);
            $this->taskIds[] = $taskId;

            $paused = OSH_Publication::pauseTask($taskId);
            $this->assertTrue($paused['ok']);
            $recover = OSH_Tasks::recover();
            $this->assertSame('paused', OSH_Tasks::get($taskId)->status, 'recover must never auto-resume a paused task');
            $this->assertNotContains($taskId, $recover['rescheduled']);
            $this->assertNotContains($taskId, $recover['recovered']);

            $retry = OSH_Publication::retryFailed($taskId);
            $this->assertTrue($retry['ok']);
            $newTaskId = (string) $retry['task'];
            $this->taskIds[] = $newTaskId;
            $newTask = OSH_Tasks::get($newTaskId);
            $payload = json_decode((string) $newTask->payload, true);
            $this->assertCount(1, $payload['items']);
            $this->assertSame($productId . ':telegram', $payload['items'][0]['pair']);

            $resumed = OSH_Publication::resumeTask($taskId);
            $this->assertTrue($resumed['ok']);
            $done = OSH_Tasks::process($taskId, 5);
            $this->assertTrue($done['ok']);
            $this->assertSame('done', OSH_Tasks::get($taskId)->status);
            $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM ' . OSH_Plugin::table('jobs') . ' WHERE dedupe_key = %s',
                'publish:telegram:' . $productId
            )), 'the original paused task has no items; nothing is sent by resuming it');

            $newDone = OSH_Tasks::process($newTaskId, 5);
            $this->assertTrue($newDone['ok']);
            $this->assertSame('done', OSH_Tasks::get($newTaskId)->status);
            $jobId = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT id FROM ' . OSH_Plugin::table('jobs') . ' WHERE dedupe_key = %s ORDER BY id DESC LIMIT 1',
                'publish:telegram:' . $productId
            ));
            if ($jobId > 0) {
                $this->jobIds[] = $jobId;
            }
            $this->assertGreaterThan(0, $jobId, 'a retried task uses the same queue to enqueue the item');
        } finally {
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_variable_price_range_and_mixed_sale_regular_are_not_fabricated(): void
    {
        [$parentId, $variationIds] = $this->makeVariable();
        // A stale positive row for a deleted variation is ignored, not treated as a partial set.
        $this->setChannelPrice($parentId, 'telegram', 50000, 999999, 'manual');
        $orphanInfo = OSH_Admin_Products::effectivePriceInfo(wc_get_product($parentId), 'telegram');
        $this->assertTrue($orphanInfo['ok'], (string) $orphanInfo['reason']);
        $this->assertSame('site', $orphanInfo['source']);
        $this->assertEqualsWithDelta(100000.0, $orphanInfo['min'], 0.01);
        $v1 = wc_get_product($variationIds[0]);
        $v1->set_regular_price('100000');
        $v1->set_sale_price('');
        $v1->save();
        $v2 = wc_get_product($variationIds[1]);
        $v2->set_regular_price('300000');
        $v2->set_sale_price('250000');
        $v2->save();
        \WC_Product_Variable::sync($parentId);
        $parent = wc_get_product($parentId);

        $info = OSH_Admin_Products::effectivePriceInfo($parent, 'telegram');
        $this->assertTrue($info['ok']);
        $this->assertSame('site', $info['source']);
        $this->assertEqualsWithDelta(100000.0, $info['min'], 0.01);
        $this->assertEqualsWithDelta(250000.0, $info['max'], 0.01);
        $this->assertNull($info['regular'], 'a mixed variable range must not pair min price with another variation regular price');

        $template = OSH_Templates::save([
            'name' => 'OSH PHPUnit Range',
            'channel_key' => '',
            'body' => "{price}\nقیمت قبلی: {regular_price}\nتخفیف: {discount_percent}",
            'is_active' => 1,
        ]);
        $this->assertTrue($template['ok']);
        $this->templateIds[] = (int) $template['id'];
        $render = OSH_Templates::renderForProduct($parent, 'telegram', (int) $template['id']);
        $this->assertTrue($render['ok'], (string) ($render['error'] ?? ''));
        $this->assertStringContainsString($this->expectedMoney(100000), $render['text']);
        $this->assertStringContainsString($this->expectedMoney(250000), $render['text']);
        $this->assertStringNotContainsString($this->expectedMoney(300000), $render['text']);
        $this->assertStringNotContainsString('قیمت قبلی:', $render['text']);
        $this->assertStringNotContainsString('تخفیف:', $render['text']);

        // Uniform channel campaign across all variations yields a single correct regular/discount.
        foreach ($variationIds as $variationId) {
            $this->setChannelPrice($parentId, 'telegram', 90000, $variationId, 'manual');
            $this->addHistory($parentId, 'telegram', 100000, 90000, $variationId, 0, 'batch_uniform');
        }
        $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($parentId), 'telegram');
        $this->assertTrue($info['ok']);
        $this->assertSame('channel', $info['source']);
        $this->assertEqualsWithDelta(90000.0, $info['min'], 0.01);
        $this->assertEqualsWithDelta(90000.0, $info['max'], 0.01);
        $this->assertEqualsWithDelta(100000.0, $info['regular'], 0.01);
        $render = OSH_Templates::renderForProduct(wc_get_product($parentId), 'telegram', (int) $template['id']);
        $this->assertStringContainsString('10', $render['text']);

        // Zero/negative variation rows are ignored rather than disabling the product.
        $this->setChannelPrice($parentId, 'telegram', 0, $variationIds[0], 'manual');
        $this->setChannelPrice($parentId, 'telegram', -5, $variationIds[1], 'manual');
        $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($parentId), 'telegram');
        $this->assertTrue($info['ok'], (string) $info['reason']);
        $this->assertSame('site', $info['source']);
        $this->assertEqualsWithDelta(100000.0, $info['min'], 0.01);
        $this->assertEqualsWithDelta(250000.0, $info['max'], 0.01);

        // One valid row without the other variations is a partial set, not an invalid price.
        $this->setChannelPrice($parentId, 'telegram', 90000, $variationIds[0], 'manual');
        $this->setChannelPrice($parentId, 'telegram', 0, $variationIds[1], 'manual');
        $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($parentId), 'telegram');
        $this->assertFalse($info['ok']);
        $this->assertStringContainsString('همه تنوع‌ها', $info['reason']);
    }

    public function test_preview_only_approves_allowed_items_and_start_rejects_unapproved_pairs(): void
    {
        global $wpdb;
        $snapshot = $this->channelSnapshot('telegram');
        delete_transient('osh_pub_preview_' . get_current_user_id());
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-H3', '999');
            $allowed = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $blocked = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $activeJob = $this->enqueueTestJob('telegram', 'sync_product', ['product_id' => $blocked], 'sync:telegram:' . $blocked);
            $this->assertGreaterThan(0, $activeJob);

            $previewResponse = $this->post([OSH_Publication::class, 'previewHandler'], [
                'osh_nonce' => wp_create_nonce('osh_publication_preview'),
                'pairs' => [$allowed . ':telegram', $blocked . ':telegram'],
            ]);
            $this->assertSame('success', $previewResponse['type'], $previewResponse['notice']);
            $stored = get_transient('osh_pub_preview_' . get_current_user_id());
            $this->assertIsArray($stored);
            $this->assertSame([$allowed . ':telegram'], array_values($stored['pairs']), 'blocked items are never stored as approved pairs');
            $this->assertCount(2, $stored['items']);
            $blockedItem = array_column($stored['items'], null, 'pair')[$blocked . ':telegram'];
            $this->assertSame('blocked', $blockedItem['action']);

            // The blocked item becomes allowed before the admin confirms; it still must not start.
            $this->deleteJobRow($activeJob);
            $rejected = $this->post([OSH_Publication::class, 'startHandler'], [
                'osh_nonce' => wp_create_nonce('osh_publication_start'),
                'preview_token' => $stored['token'],
                'pairs' => [$allowed . ':telegram', $blocked . ':telegram'],
            ]);
            $this->assertSame('error', $rejected['type']);
            $this->assertStringContainsString('پیش‌نمایش منقضی', $rejected['notice']);
            $this->assertSame(0, (int) $wpdb->get_var("SELECT COUNT(*) FROM " . OSH_Plugin::table('tasks') . " WHERE type = 'bulk_publish'"));

            $accepted = $this->post([OSH_Publication::class, 'startHandler'], [
                'osh_nonce' => wp_create_nonce('osh_publication_start'),
                'preview_token' => $stored['token'],
                'pairs' => [$allowed . ':telegram'],
            ]);
            $this->assertSame('success', $accepted['type'], $accepted['notice']);
            $taskId = (string) $wpdb->get_var("SELECT id FROM " . OSH_Plugin::table('tasks') . " WHERE type = 'bulk_publish' ORDER BY created_at DESC, id DESC LIMIT 1");
            $this->assertNotSame('', $taskId);
            $this->taskIds[] = $taskId;
            $taskPayload = json_decode((string) OSH_Tasks::get($taskId)->payload, true);
            $this->assertCount(1, $taskPayload['items']);
            $this->assertSame($allowed . ':telegram', $taskPayload['items'][0]['pair']);
        } finally {
            delete_transient('osh_pub_preview_' . get_current_user_id());
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_status_filter_finds_oldest_match_beyond_scan_window(): void
    {
        $snapshot = $this->channelSnapshot('telegram');
        try {
            $ids = [];
            for ($i = 0; $i < 12; $i++) {
                $ids[] = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            }
            $oldest = $ids[0];
            OSH_Channel_State::record($oldest, 0, 'telegram', 'published', [
                'remote_id' => '777',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($oldest), 'telegram'),
            ]);
            // per_page=1 previously scanned only 10 products, hiding the oldest match.
            $result = OSH_Publication::statuses(['channel' => 'telegram', 'status' => 'published', 'per_page' => 1, 'page' => 1]);
            $this->assertSame(1, $result['total']);
            $this->assertSame(1, $result['pages']);
            $this->assertCount(1, $result['rows']);
            $this->assertSame($oldest, (int) $result['rows'][0]['product_id']);

            $unpublished = OSH_Publication::statuses(['channel' => 'telegram', 'status' => 'unpublished', 'per_page' => 1, 'page' => 11]);
            $this->assertSame(11, $unpublished['total']);
            $this->assertSame(11, $unpublished['pages']);
            $this->assertCount(1, $unpublished['rows']);
        } finally {
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_cancelling_pending_publish_clears_stale_queued_state(): void
    {
        global $wpdb;
        $snapshot = $this->channelSnapshot('telegram');
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-L2', '999');
            $productId = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $product = wc_get_product($productId);
            OSH_Channel_State::record($productId, 0, 'telegram', 'queued', ['fingerprint' => OSH_Channel_State::fingerprint($product, 'telegram')]);
            $jobId = $this->enqueueTestJob('telegram', 'publish_product', ['product_id' => $productId], 'publish:telegram:' . $productId);
            $this->assertTrue(OSH_Queue::cancelJob($jobId));
            $state = OSH_Channel_State::get($productId, 0, 'telegram');
            $this->assertSame('failed', $state->state);
            $this->assertSame('', (string) $state->remote_id);
            $this->assertStringContainsString('لغو شد', (string) $state->error);
            $this->assertSame('failed', OSH_Publication::statusFor($productId, 'telegram')['status']);
            $this->assertTrue(OSH_Admin_Channels::publishGate('telegram', $productId)['ok']);

            // Cancelling a queued update of an existing post keeps it published with the remote id.
            $fresh = wc_get_product($productId);
            OSH_Channel_State::record($productId, 0, 'telegram', 'queued', [
                'remote_id' => '555',
                'remote_kind' => 'text',
                'fingerprint' => OSH_Channel_State::fingerprint($fresh, 'telegram'),
            ]);
            $syncId = $this->enqueueTestJob('telegram', 'sync_product', ['product_id' => $productId], 'sync:telegram:' . $productId);
            $this->assertTrue(OSH_Queue::cancelJob($syncId));
            $state = OSH_Channel_State::get($productId, 0, 'telegram');
            $this->assertSame('published', $state->state);
            $this->assertSame('555', $state->remote_id);
            $this->assertStringContainsString('لغو شد', (string) $state->error);
            $this->assertFalse(OSH_Admin_Channels::publishGate('telegram', $productId)['ok'], 'a surviving remote id still blocks duplicate publish');

            // A stale queued state without any active job is reported for review and does not block forever.
            $staleProduct = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            OSH_Channel_State::record($staleProduct, 0, 'telegram', 'queued', ['fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($staleProduct), 'telegram')]);
            $staleStatus = OSH_Publication::statusFor($staleProduct, 'telegram');
            $this->assertSame('needs_review', $staleStatus['status']);
            $this->assertStringContainsString('کار صف', $staleStatus['error']);
            $this->assertTrue(OSH_Admin_Channels::publishGate('telegram', $staleProduct)['ok'], 'an orphan queued state must not block publishing forever');
        } finally {
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_task_pause_and_cancel_during_inflight_chunk_are_preserved(): void
    {
        global $wpdb;
        $snapshot = $this->channelSnapshot('telegram');
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-M5', '999');
            $p1 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $p2 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $p3 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $p4 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $jobIdsTable = OSH_Plugin::table('jobs');

            $items = static fn (int $a, int $b): array => [
                'items' => [
                    ['pair' => $a . ':telegram', 'product_id' => $a, 'channel' => 'telegram', 'action' => 'new'],
                    ['pair' => $b . ':telegram', 'product_id' => $b, 'channel' => 'telegram', 'action' => 'new'],
                ],
                'total_items' => 2,
                'queued' => 0,
                'failed' => 0,
                'skipped' => [],
                'failed_items' => [],
            ];

            $pausedTask = OSH_Tasks::enqueue('bulk_publish', $items($p1, $p2), 0);
            $this->assertNotSame('', $pausedTask);
            $this->taskIds[] = $pausedTask;
            $pauseHook = static function (string $id) use ($pausedTask): void {
                if ($id === $pausedTask) {
                    OSH_Tasks::pause($pausedTask);
                }
            };
            add_action('osh_task_chunk_completed', $pauseHook, 10, 1);
            $first = OSH_Tasks::process($pausedTask, 1);
            remove_action('osh_task_chunk_completed', $pauseHook, 10);
            $this->assertTrue($first['ok']);
            $row = OSH_Tasks::get($pausedTask);
            $this->assertSame('paused', $row->status, 'a pause requested while a chunk is in flight must be preserved');
            $this->assertSame(1, (int) $row->cursor_pos);
            $this->assertFalse(OSH_Tasks::process($pausedTask, 1)['ok']);
            $this->assertTrue(OSH_Tasks::resume($pausedTask)['ok']);
            $second = OSH_Tasks::process($pausedTask, 1);
            $this->assertTrue($second['ok']);
            $this->assertSame('done', OSH_Tasks::get($pausedTask)->status);
            $this->assertSame(2, (int) OSH_Tasks::get($pausedTask)->cursor_pos);

            $cancelledTask = OSH_Tasks::enqueue('bulk_publish', $items($p3, $p4), 0);
            $this->assertNotSame('', $cancelledTask);
            $this->taskIds[] = $cancelledTask;
            $cancelHook = static function (string $id) use ($cancelledTask): void {
                if ($id === $cancelledTask) {
                    OSH_Tasks::cancel($cancelledTask);
                }
            };
            add_action('osh_task_chunk_completed', $cancelHook, 10, 1);
            $cancelledResult = OSH_Tasks::process($cancelledTask, 1);
            remove_action('osh_task_chunk_completed', $cancelHook, 10);
            $this->assertTrue($cancelledResult['ok']);
            $row = OSH_Tasks::get($cancelledTask);
            $this->assertSame('cancelled', $row->status, 'a cancel requested while a chunk is in flight must be preserved');
            $this->assertSame(1, (int) $row->cursor_pos);
            $this->assertFalse(OSH_Tasks::resume($cancelledTask)['ok']);
            $this->assertFalse(OSH_Tasks::process($cancelledTask, 1)['ok']);

            // Pausing during the final chunk must not leave a completed task stuck as paused.
            $p5 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $p6 = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $finalTask = OSH_Tasks::enqueue('bulk_publish', $items($p5, $p6), 0);
            $this->assertNotSame('', $finalTask);
            $this->taskIds[] = $finalTask;
            $pauseFinal = static function (string $id) use ($finalTask): void {
                if ($id === $finalTask) {
                    OSH_Tasks::pause($finalTask);
                }
            };
            add_action('osh_task_chunk_completed', $pauseFinal, 10, 1);
            $finalResult = OSH_Tasks::process($finalTask, 10);
            remove_action('osh_task_chunk_completed', $pauseFinal, 10);
            $this->assertTrue($finalResult['done']);
            $this->assertSame('done', OSH_Tasks::get($finalTask)->status, 'a pause during the final chunk must not leave a completed task paused');

            $queuedJobs = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM {$jobIdsTable} WHERE action = 'publish_product' AND (payload LIKE %s OR payload LIKE %s OR payload LIKE %s OR payload LIKE %s OR payload LIKE %s OR payload LIKE %s)",
                '%"product_id":' . $p1 . '%',
                '%"product_id":' . $p2 . '%',
                '%"product_id":' . $p3 . '%',
                '%"product_id":' . $p4 . '%',
                '%"product_id":' . $p5 . '%',
                '%"product_id":' . $p6 . '%'
            )) ?: [];
            foreach ($queuedJobs as $jobId) {
                $this->jobIds[] = (int) $jobId;
            }
            $this->assertCount(5, $queuedJobs, 'one job from paused first chunk + one after resume + one from the cancelled chunk + two from the final chunk');
        } finally {
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_pending_job_is_rescheduled_after_plugin_reactivation(): void
    {
        $snapshot = $this->channelSnapshot('telegram');
        $requests = [];
        $mock = $this->httpMock(200, ['ok' => true, 'result' => ['message_id' => 9700]], $requests);
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-RESCHED', '999');
            $productId = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $jobId = $this->enqueueTestJob('telegram', 'publish_product', ['product_id' => $productId], 'publish:telegram:' . $productId);
            $this->assertGreaterThan(0, $jobId);
            $this->assertTrue(as_has_scheduled_action('osh_process_job', [$jobId], 'omniseller-hub'));
            OSH_Plugin::deactivate();
            $this->assertFalse(as_has_scheduled_action('osh_process_job', [$jobId], 'omniseller-hub'), 'deactivation intentionally clears plugin schedules');
            OSH_Plugin::activate();
            $this->assertTrue(as_has_scheduled_action('osh_process_job', [$jobId], 'omniseller-hub'), 'activation must re-arm pending jobs');
            add_filter('pre_http_request', $mock, 10, 3);
            OSH_Plugin::processJob($jobId);
            remove_filter('pre_http_request', $mock, 10);
            $this->assertSame('done', $this->jobRow($jobId)->status);
            $this->assertSame('published', OSH_Channel_State::get($productId, 0, 'telegram')->state);
            $this->assertCount(1, $requests);
        } finally {
            remove_filter('pre_http_request', $mock, 10);
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_english_locale_rendering_strips_trailing_separators_without_pcre_warning(): void
    {
        $oldLocale = get_option('osh_locale', '__missing__');
        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;
            return true;
        });
        try {
            update_option('osh_locale', 'en_US', false);
            OSH_Plugin::loadTranslations();
            $productId = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            $template = (object) ['id' => 0, 'name' => 'en', 'body' => "{title} ·\n{price}،", 'channel_key' => ''];
            $render = OSH_Templates::render($template, wc_get_product($productId), 'telegram', ['has_image' => false]);
            $this->assertSame([], $warnings, 'English locale must not produce PCRE warnings in template rendering');
            $this->assertTrue($render['ok'], (string) ($render['error'] ?? ''));
            $this->assertStringContainsString((string) wc_get_product($productId)->get_name(), $render['text']);
            $this->assertStringNotContainsString('·', $render['text']);
            $this->assertStringNotContainsString('،', $render['text']);
        } finally {
            restore_error_handler();
            if ($oldLocale === '__missing__') {
                delete_option('osh_locale');
            } else {
                update_option('osh_locale', $oldLocale, false);
            }
            OSH_Plugin::loadTranslations();
        }
    }

    public function test_legacy_plaintext_channel_token_is_scrubbed_and_deactivated(): void
    {
        $snapshot = $this->channelSnapshot('telegram');
        $oldVerification = get_option('osh_telegram_verification', '__missing__');
        $oldCleaned = get_option('osh_legacy_secrets_cleaned', '__missing__');
        $oldAuditMax = (int) $GLOBALS['wpdb']->get_var('SELECT COALESCE(MAX(id),0) FROM ' . OSH_Plugin::table('audit'));
        try {
            OSH_Plugin::updateChannel('telegram', ['token' => 'plain:LEGACY_PLAINTEXT', 'chat_id' => '999'], 'active');
            update_option('osh_telegram_verification', ['fingerprint' => 'legacy'], false);
            delete_option('osh_legacy_secrets_cleaned');
            $cleaned = OSH_Plugin::scrubLegacyChannelSecrets();
            $row = OSH_Plugin::channel('telegram');
            $settings = $row ? (json_decode((string) $row->settings, true) ?: []) : [];
            $this->assertSame(['telegram'], $cleaned);
            $this->assertArrayNotHasKey('token', $settings);
            $this->assertSame('inactive', $row->status);
            $this->assertFalse(get_option('osh_telegram_verification'));
            $this->assertSame('1', get_option('osh_legacy_secrets_cleaned'));
            $this->assertSame(0, (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT COUNT(*) FROM " . OSH_Plugin::table('channels') . " WHERE channel_key = 'telegram' AND settings LIKE %s", '%plain:%')));
        } finally {
            $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('DELETE FROM ' . OSH_Plugin::table('audit') . ' WHERE id > %d', $oldAuditMax));
            if ($oldCleaned === '__missing__') {
                delete_option('osh_legacy_secrets_cleaned');
            } else {
                update_option('osh_legacy_secrets_cleaned', $oldCleaned, false);
            }
            if ($oldVerification === '__missing__') {
                delete_option('osh_telegram_verification');
            } else {
                update_option('osh_telegram_verification', $oldVerification, false);
            }
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_retry_job_for_publish_uses_full_publish_gate(): void
    {
        global $wpdb;
        $snapshot = $this->channelSnapshot('telegram');
        try {
            $this->verifyChannel('telegram', '123456:PHPUNIT-RETRYGATE', '999');
            $productId = $this->makeTestProduct(['regular_price' => 100000, 'stock' => 5]);
            OSH_Channel_State::record($productId, 0, 'telegram', 'failed', [
                'remote_id' => '444',
                'remote_kind' => 'text',
                'error' => 'old unpublish failure',
            ]);
            $jobId = $this->enqueueTestJob('telegram', 'publish_product', ['product_id' => $productId], 'publish:telegram:' . $productId);
            $wpdb->update(OSH_Plugin::table('jobs'), [
                'status' => 'failed',
                'attempts' => 1,
                'error' => 'old failure',
                'active_dedupe_key' => null,
            ], ['id' => $jobId]);
            $gate = OSH_Admin_Channels::publishGate('telegram', $productId);
            $this->assertFalse($gate['ok']);
            $retry = OSH_Queue::retryJob($jobId);
            $this->assertFalse($retry['ok']);
            $this->assertSame('failed', $this->jobRow($jobId)->status);
            $this->assertSame('444', OSH_Channel_State::get($productId, 0, 'telegram')->remote_id);
        } finally {
            $this->restoreChannel('telegram', $snapshot);
        }
    }

    public function test_announcement_migration_is_versioned_idempotent_and_rollback_safe(): void
    {
        global $wpdb;
        $schema = OSH_Upgrades::SCHEMA_VERSION;
        $this->assertSame('1.16.0', $schema);
        $this->assertSame($schema, OSH_Upgrades::VERSION);
        $this->assertTrue(OSH_Upgrades::ensure(true), 'ensure must be idempotent on the current schema');
        $this->assertSame($schema, get_option('osh_db_version'));

        $parts = OSH_Campaign_Announcements::partsTable();
        $head = OSH_Campaign_Announcements::table();
        $this->assertSame($parts, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $parts)));
        $this->assertSame($head, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $head)));
        $columns = $wpdb->get_col('SHOW COLUMNS FROM ' . $parts, 0);
        foreach (['announcement_id', 'channel_key', 'part_no', 'parts_total', 'text', 'buttons', 'status', 'remote_id', 'job_id'] as $column) {
            $this->assertContains($column, $columns);
        }
        $headColumns = $wpdb->get_col('SHOW COLUMNS FROM ' . $head, 0);
        $this->assertContains('link_mode', $headColumns);

        // Run the 1.14.0 -> 1.16.0 steps against an isolated table prefix to
        // prove new tables/columns/index are created without touching old ones.
        $oldPrefix = $wpdb->prefix;
        $oldVersion = (string) get_option('osh_db_version', $schema);
        $testPrefix = 'oshmig_';
        $prefixTables = static function (string $prefix): array {
            global $wpdb;
            $all = array_map('strval', (array) $wpdb->get_col('SHOW TABLES'));
            $match = $prefix . 'osh_';
            return array_values(array_filter($all, static fn (string $table): bool => str_starts_with($table, $match)));
        };
        try {
            foreach ($prefixTables($testPrefix) as $table) {
                $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
            }
            $wpdb->prefix = $testPrefix;
            update_option('osh_db_version', '1.14.0', false);
            $this->assertSame('1.14.0', (string) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'osh_db_version'"), 'db option after update_option');
            $this->assertTrue(OSH_Upgrades::ensure(true), '1.14.0 must upgrade to 1.16.0');
            $this->assertSame($schema, get_option('osh_db_version'));
            $migratedTables = $prefixTables($testPrefix);
            $diag = 'tables=' . implode(',', $migratedTables) . ' prefix=' . $wpdb->prefix . ' options=' . $wpdb->options . ' all_oshmig=' . implode(',', array_filter(array_map('strval', (array) $wpdb->get_col('SHOW TABLES')), static fn ($t) => str_contains($t, 'oshmig'))) . ' debug=' . wp_json_encode($GLOBALS['osh_upgrade_debug'] ?? []);
            if (!$migratedTables) {
                try {
                    $m = new \ReflectionMethod(OSH_Upgrades::class, 'campaignAnnouncements');
                    $m->setAccessible(true);
                    $m->invoke(null);
                    $diag .= ' reflection=ok';
                } catch (\Throwable $e) {
                    $diag .= ' reflection_err=' . $e->getMessage();
                }
                $diag .= ' after_reflection=' . implode(',', $prefixTables($testPrefix));
            }
            $this->assertContains(OSH_Plugin::table('campaign_announcements'), $migratedTables, $diag);
            $this->assertContains(OSH_Plugin::table('campaign_announcement_parts'), $migratedTables);
            $this->assertContains('link_mode', $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('campaign_announcements'), 0));
            $this->assertContains('buttons', $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('campaign_announcement_parts'), 0));
            $indexes = $wpdb->get_results('SHOW INDEX FROM ' . OSH_Plugin::table('campaign_announcement_parts')) ?: [];
            $unique = array_filter($indexes, static fn ($index) => (string) $index->Key_name === 'announcement_part' && (int) $index->Non_unique === 0);
            $this->assertNotEmpty($unique);
            $preExisting = $prefixTables($testPrefix);
            $this->assertContains(OSH_Plugin::table('campaigns'), $preExisting);
            $this->assertContains(OSH_Plugin::table('channel_prices'), $preExisting);

            // Rollback refuses to run without explicit confirmation.
            $unconfirmed = OSH_Upgrades::rollbackSchema('1.14.0', false);
            $this->assertFalse($unconfirmed['ok']);
            $this->assertTrue((bool) ($unconfirmed['needs_confirmation'] ?? false));
            $this->assertSame($schema, get_option('osh_db_version'));
            $this->assertContains(OSH_Plugin::table('campaign_announcements'), $prefixTables($testPrefix));

            // Partial rollback to 1.15.0 removes only the link columns and updates the schema version.
            $to115 = OSH_Upgrades::rollbackSchema('1.15.0', true);
            $this->assertTrue($to115['ok'], (string) ($to115['error'] ?? ''));
            $this->assertSame('1.15.0', get_option('osh_db_version'));
            $this->assertNotContains('link_mode', $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('campaign_announcements'), 0));
            $this->assertNotContains('buttons', $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('campaign_announcement_parts'), 0));
            $this->assertTrue(OSH_Upgrades::ensure(true), '1.15.0 must upgrade back to 1.16.0');
            $this->assertSame($schema, get_option('osh_db_version'));
            $this->assertContains('link_mode', $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('campaign_announcements'), 0));

            // Full rollback to 1.14.0 drops only the new tables and leaves the DB version consistent.
            $to114 = OSH_Upgrades::rollbackSchema('1.14.0', true);
            $this->assertTrue($to114['ok'], (string) ($to114['error'] ?? ''));
            $this->assertSame('1.14.0', get_option('osh_db_version'));
            $this->assertNotContains(OSH_Plugin::table('campaign_announcements'), $prefixTables($testPrefix));
            $this->assertNotContains(OSH_Plugin::table('campaign_announcement_parts'), $prefixTables($testPrefix));
            $this->assertContains(OSH_Plugin::table('campaigns'), $prefixTables($testPrefix));
            $this->assertContains(OSH_Plugin::table('channel_prices'), $prefixTables($testPrefix));
            $this->assertContains(OSH_Plugin::table('templates'), $prefixTables($testPrefix));

            // Re-upgrade after rollback is repeatable.
            $this->assertTrue(OSH_Upgrades::ensure(true), 'the migration must be repeatable after rollback');
            $this->assertSame($schema, get_option('osh_db_version'));
            $this->assertContains(OSH_Plugin::table('campaign_announcement_parts'), $prefixTables($testPrefix));
        } finally {
            $wpdb->prefix = $oldPrefix;
            update_option('osh_db_version', $oldVersion, false);
            foreach ($prefixTables($testPrefix) as $table) {
                $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
            }
        }
        $this->assertSame($schema, get_option('osh_db_version'));
    }
}
