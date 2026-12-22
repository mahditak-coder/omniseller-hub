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

        $this->setChannelPrice($productId, 'telegram', 140000, 0, 'rule', 7);
        $info = OSH_Admin_Products::effectivePriceInfo($product, 'telegram');
        $this->assertSame('rule', $info['source']);
        $this->assertSame(7, $info['owner_id']);

        $this->setChannelPrice($productId, 'telegram', 120000, 0, 'campaign', 9);
        $info = OSH_Admin_Products::effectivePriceInfo($product, 'telegram');
        $this->assertSame('campaign', $info['source']);
        $this->assertEqualsWithDelta(120000.0, $info['price'], 0.01);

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
            $mock = static function ($preempt, $args, $url) use (&$requests) {
                $request = ['url' => (string) $url, 'body' => (array) ($args['body'] ?? [])];
                $requests[] = $request;
                if (isset($request['body']['reply_markup'])) {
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

    public function test_announcement_migration_is_versioned_idempotent_and_rollback_safe(): void
    {
        global $wpdb;
        $this->assertSame('1.15.0', OSH_Upgrades::VERSION);
        $this->assertTrue(OSH_Upgrades::ensure(true), 'ensure must be idempotent on the current schema');
        $this->assertSame('1.15.0', get_option('osh_db_version'));

        $parts = OSH_Campaign_Announcements::partsTable();
        $head = OSH_Campaign_Announcements::table();
        $this->assertSame($parts, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $parts)));
        $this->assertSame($head, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $head)));
        $columns = $wpdb->get_col('SHOW COLUMNS FROM ' . $parts, 0);
        foreach (['announcement_id', 'channel_key', 'part_no', 'parts_total', 'text', 'status', 'remote_id', 'job_id'] as $column) {
            $this->assertContains($column, $columns);
        }

        // Run the 1.14.0 -> 1.15.0 step against an isolated table prefix to
        // prove the step creates the new tables/index without touching old ones.
        $oldPrefix = $wpdb->prefix;
        $oldVersion = (string) get_option('osh_db_version', '1.15.0');
        $testPrefix = 'oshmig_';
        $prefixTables = static function (string $prefix): array {
            global $wpdb;
            $like = $wpdb->esc_like($prefix . 'osh_') . '%';
            return array_map('strval', $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like)));
        };
        try {
            foreach ($prefixTables($testPrefix) as $table) {
                $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
            }
            $wpdb->prefix = $testPrefix;
            update_option('osh_db_version', '1.14.0', false);
            $this->assertTrue(OSH_Upgrades::ensure(true), '1.14.0 must upgrade to 1.15.0');
            $this->assertSame('1.15.0', get_option('osh_db_version'));
            $this->assertSame(OSH_Plugin::table('campaign_announcements'), $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', OSH_Plugin::table('campaign_announcements'))));
            $this->assertSame(OSH_Plugin::table('campaign_announcement_parts'), $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', OSH_Plugin::table('campaign_announcement_parts'))));
            $indexes = $wpdb->get_results('SHOW INDEX FROM ' . OSH_Plugin::table('campaign_announcement_parts')) ?: [];
            $unique = array_filter($indexes, static fn ($index) => (string) $index->Key_name === 'announcement_part' && (int) $index->Non_unique === 0);
            $this->assertNotEmpty($unique);
            $preExisting = $prefixTables($testPrefix);
            $this->assertContains(OSH_Plugin::table('campaigns'), $preExisting);
            $this->assertContains(OSH_Plugin::table('channel_prices'), $preExisting);

            // Rollback = dropping only the two new tables; existing tables stay intact.
            $wpdb->query('DROP TABLE IF EXISTS `' . OSH_Plugin::table('campaign_announcement_parts') . '`');
            $wpdb->query('DROP TABLE IF EXISTS `' . OSH_Plugin::table('campaign_announcements') . '`');
            $this->assertContains(OSH_Plugin::table('campaigns'), $prefixTables($testPrefix));
            $this->assertNotContains(OSH_Plugin::table('campaign_announcements'), $prefixTables($testPrefix));

            update_option('osh_db_version', '1.14.0', false);
            $this->assertTrue(OSH_Upgrades::ensure(true), 'the migration must be repeatable after rollback');
            $this->assertSame(OSH_Plugin::table('campaign_announcement_parts'), $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', OSH_Plugin::table('campaign_announcement_parts'))));
        } finally {
            $wpdb->prefix = $oldPrefix;
            update_option('osh_db_version', $oldVersion, false);
            foreach ($prefixTables($testPrefix) as $table) {
                $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
            }
        }
        $this->assertSame('1.15.0', get_option('osh_db_version'));
    }
}
