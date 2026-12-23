<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use OSH_Admin_Products;
use OSH_Channel_State;
use OSH_Campaigns;
use OSH_Plugin;
use OSH_Pricing;
use OSH_Tasks;
use OSH_Utils;

/**
 * Section 5: the real effective price path (OSH_Admin_Products::effectivePriceInfo)
 * for simple/variable products, sale price, scheduled campaigns, manual changes,
 * restoration and multiple simultaneous channel rules.
 */
final class EffectivePriceCampaignTest extends OshIntegrationTestCase
{
    /** @var int[] */
    private array $productIds = [];
    /** @var int[] */
    private array $campaignIds = [];
    /** @var int[] */
    private array $ruleIds = [];
    /** @var string[] */
    private array $taskIds = [];

    protected function tearDown(): void
    {
        global $wpdb;
        foreach ($this->productIds as $productId) {
            $wpdb->delete(OSH_Plugin::table('channel_prices'), ['product_id' => $productId]);
            $wpdb->delete(OSH_Plugin::table('channel_product_state'), ['product_id' => $productId]);
        }
        foreach (array_unique($this->campaignIds) as $campaignId) {
            $wpdb->delete(OSH_Plugin::table('price_history'), ['rule_id' => $campaignId]);
            $wpdb->delete(OSH_Plugin::table('campaign_products'), ['campaign_id' => $campaignId]);
            $wpdb->delete(OSH_Plugin::table('campaigns'), ['id' => $campaignId]);
        }
        foreach (array_unique($this->ruleIds) as $ruleId) {
            $wpdb->delete(OSH_Plugin::table('price_rules'), ['id' => $ruleId]);
        }
        foreach (array_unique($this->taskIds) as $taskId) {
            $this->deleteTaskRow($taskId);
        }
        if ($this->productIds) {
            $placeholders = implode(',', array_fill(0, count($this->productIds), '%d'));
            $wpdb->query($wpdb->prepare('DELETE FROM ' . OSH_Plugin::table('price_history') . " WHERE product_id IN ({$placeholders})", ...$this->productIds));
        }
        foreach ($this->productIds as $productId) {
            $this->deleteProduct($productId);
        }
        $this->productIds = [];
        $this->campaignIds = [];
        $this->ruleIds = [];
        $this->taskIds = [];
        OSH_Campaigns::flushTargetCache();
        parent::tearDown();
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

    private function channelRow(int $productId, string $channel, int $variationId = 0): ?object
    {
        return OSH_Plugin::channelPriceRow($productId, $channel, $variationId);
    }

    private function insertCampaign(array $overrides): int
    {
        global $wpdb;
        $now = current_time('mysql');
        $data = array_merge([
            'name' => 'OSH Effective Price Campaign ' . wp_generate_password(4, false),
            'description' => 'fixture',
            'start_at' => wp_date('Y-m-d H:i:s', time() - 60, wp_timezone()),
            'end_at' => wp_date('Y-m-d H:i:s', time() + 3600, wp_timezone()),
            'type' => 'percent',
            'amount' => 10,
            'round_to' => 1000,
            'channels' => 'woocommerce,telegram',
            'category_id' => 0,
            'category_ids' => '',
            'show_label' => 1,
            'show_strikethrough' => 1,
            'status' => 'SCHEDULED',
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);
        $wpdb->insert(OSH_Plugin::table('campaigns'), $data);
        $id = (int) $wpdb->insert_id;
        $this->campaignIds[] = $id;
        return $id;
    }

    public function test_effective_price_path_simple_sale_scheduled_campaign_manual_change_and_restore(): void
    {
        global $wpdb;
        $oldOwnership = get_option('osh_campaign_ownership_policies', '__missing__');
        $oldTimezone = (string) get_option('timezone_string', '');
        $oldOffset = get_option('gmt_offset', '');
        try {
            update_option('timezone_string', 'Asia/Tehran');
            update_option('gmt_offset', '3.5');
            $product = $this->makeProduct(['regular_price' => 200000, 'stock' => 5]);
            $productId = $product->get_id();
            $this->productIds[] = $productId;

            // 1. Simple product follows the WooCommerce effective (sale) price by default.
            $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($productId), 'telegram');
            $this->assertTrue($info['ok']);
            $this->assertSame('site', $info['source']);
            $this->assertEqualsWithDelta(200000.0, $info['min'], 0.01);
            $this->assertNull($info['regular']);
            $product = wc_get_product($productId);
            $product->set_sale_price('180000');
            $product->save();
            $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($productId), 'telegram');
            $this->assertSame('site', $info['source']);
            $this->assertEqualsWithDelta(180000.0, $info['min'], 0.01);
            $this->assertEqualsWithDelta(200000.0, $info['regular'], 0.01);
            $this->assertSame('180000', (string) wc_get_product($productId)->get_price());
            $this->assertSame('180000', (string) $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_price'", $productId)));

            // 2. An explicit channel price overrides the site price; no discount is invented.
            $this->setChannelPrice($productId, 'telegram', 200000);
            $product = wc_get_product($productId);
            $product->set_sale_price('');
            $product->save();
            $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($productId), 'telegram');
            $this->assertSame('channel', $info['source']);
            $this->assertEqualsWithDelta(200000.0, $info['min'], 0.01);
            $this->assertNull($info['regular']);

            // 3. A scheduled campaign is not applied before its Jalali start time.
            $futureTs = time() + 3600;
            $jalali = OSH_Utils::mysqlToJalaliParts(wp_date('Y-m-d H:i:s', $futureTs, wp_timezone()));
            $this->assertNotNull($jalali);
            $futureStart = OSH_Utils::jalaliToMysql($jalali['jy'], $jalali['jm'], $jalali['jd'], $jalali['hour'], $jalali['minute'], wp_timezone());
            $this->assertSame(wp_date('Y-m-d H:i', $futureTs, wp_timezone()) . ':00', $futureStart, 'Jalali round trip must not shift date/hour in the site timezone');
            $campaignId = $this->insertCampaign([
                'start_at' => $futureStart,
                'end_at' => wp_date('Y-m-d H:i:s', $futureTs + 3600, wp_timezone()),
                'status' => 'SCHEDULED',
            ]);
            $wpdb->insert(OSH_Plugin::table('campaign_products'), ['campaign_id' => $campaignId, 'product_id' => $productId, 'variation_id' => 0]);
            OSH_Campaigns::setOwnershipPolicy($campaignId, 'overwrite');
            $notStarted = OSH_Campaigns::apply($campaignId);
            $this->assertFalse((bool) ($notStarted['ok'] ?? false));
            $this->assertTrue((bool) ($notStarted['not_started'] ?? false));
            $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($productId), 'telegram');
            $this->assertEqualsWithDelta(200000.0, $info['min'], 0.01);
            $this->assertSame('channel', $info['source']);

            // 4. Reaching the start time applies 20%? No: 10% on the explicit channel base 200000 -> 180000.
            $pastJalali = OSH_Utils::mysqlToJalaliParts(wp_date('Y-m-d H:i:s', time() - 60, wp_timezone()));
            $pastStart = OSH_Utils::jalaliToMysql($pastJalali['jy'], $pastJalali['jm'], $pastJalali['jd'], $pastJalali['hour'], $pastJalali['minute'], wp_timezone());
            $wpdb->update(OSH_Plugin::table('campaigns'), [
                'start_at' => $pastStart,
                'end_at' => wp_date('Y-m-d H:i:s', time() + 3600, wp_timezone()),
            ], ['id' => $campaignId]);
            OSH_Campaigns::flushTargetCache();
            \OSH_Plugin::campaignStart($campaignId);
            $this->assertSame('ACTIVE', (string) $wpdb->get_var($wpdb->prepare('SELECT status FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $campaignId)));
            $this->assertEqualsWithDelta(180000.0, (float) $this->channelRow($productId, 'telegram')->price, 0.01);
            $this->assertSame('campaign', $this->channelRow($productId, 'telegram')->owner_type);
            $this->assertSame('180000', (string) wc_get_product($productId)->get_sale_price());
            $this->assertSame('180000', (string) wc_get_product($productId)->get_price());
            $this->assertSame('180000', (string) $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_price'", $productId)));
            $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($productId), 'telegram');
            $this->assertSame('campaign', $info['source']);
            $this->assertEqualsWithDelta(180000.0, $info['min'], 0.01);
            $this->assertEqualsWithDelta(200000.0, $info['regular'], 0.01);
            $this->assertSame(OSH_Pricing::sourceLabel('campaign'), $info['label']);

            // 5. Re-applying the active campaign is idempotent and never compounds the discount.
            $repeat = OSH_Campaigns::apply($campaignId);
            $this->assertTrue((bool) ($repeat['ok'] ?? false));
            $this->assertTrue((bool) ($repeat['already_applied'] ?? false));
            $this->assertEqualsWithDelta(180000.0, (float) $this->channelRow($productId, 'telegram')->price, 0.01);
            $this->assertSame('180000', (string) wc_get_product($productId)->get_price());
            $this->assertEqualsWithDelta(180000.0, (float) OSH_Admin_Products::effectivePriceInfo(wc_get_product($productId), 'telegram')['min'], 0.01);

            // 6. A manual channel price change during the campaign wins and is preserved on end.
            $this->setChannelPrice($productId, 'telegram', 175000, 0, 'manual');
            $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($productId), 'telegram');
            $this->assertSame('channel', $info['source']);
            $this->assertEqualsWithDelta(175000.0, $info['min'], 0.01);
            $ended = OSH_Campaigns::end($campaignId, 'COMPLETED');
            $this->assertTrue((bool) ($ended['ok'] ?? false), (string) ($ended['error'] ?? ''));
            $this->assertSame('COMPLETED', (string) $wpdb->get_var($wpdb->prepare('SELECT status FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $campaignId)));
            $afterEnd = $this->channelRow($productId, 'telegram');
            $this->assertNotNull($afterEnd);
            $this->assertEqualsWithDelta(175000.0, (float) $afterEnd->price, 0.01);
            $this->assertSame('manual', $afterEnd->owner_type);
            $this->assertSame(0, (int) $afterEnd->owner_id);
            $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($productId), 'telegram');
            $this->assertSame('channel', $info['source']);
            $this->assertEqualsWithDelta(175000.0, $info['min'], 0.01);
            // WooCommerce sale price is restored by the campaign end.
            $this->assertSame('', (string) wc_get_product($productId)->get_sale_price());
            $this->assertSame('200000', (string) wc_get_product($productId)->get_price());
            $this->assertSame('200000', (string) $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_price'", $productId)));
        } finally {
            if ($oldOwnership === '__missing__') {
                delete_option('osh_campaign_ownership_policies');
            } else {
                update_option('osh_campaign_ownership_policies', $oldOwnership, false);
            }
            update_option('timezone_string', $oldTimezone);
            update_option('gmt_offset', $oldOffset);
            OSH_Campaigns::flushTargetCache();
        }
    }

    public function test_multiple_simultaneous_channel_rules_use_specificity_and_never_stack(): void
    {
        global $wpdb;
        try {
            $product = $this->makeProduct(['regular_price' => 200000, 'stock' => 5]);
            $productId = $product->get_id();
            $this->productIds[] = $productId;
            $now = current_time('mysql');
            $insertRule = static function (array $rule) use ($wpdb, $now): int {
                $wpdb->insert(OSH_Plugin::table('price_rules'), array_merge([
                    'channel_key' => 'telegram',
                    'category_id' => 0,
                    'product_id' => 0,
                    'priority' => 10,
                    'mode' => 'percent',
                    'amount' => -10,
                    'round_to' => 1000,
                    'active' => 1,
                    'created_at' => $now,
                ], $rule));
                return (int) $wpdb->insert_id;
            };
            $generalRule = $insertRule(['priority' => 100, 'amount' => -50]);
            $productRule = $insertRule(['product_id' => $productId, 'priority' => 1, 'amount' => -15]);
            $this->ruleIds[] = $generalRule;
            $this->ruleIds[] = $productRule;

            $result = OSH_Admin_Products::applyChannelRules(false, 0);
            $this->assertSame(1, (int) ($result['updated'] ?? 0), wp_json_encode($result));
            $row = $this->channelRow($productId, 'telegram');
            $this->assertEqualsWithDelta(170000.0, (float) $row->price, 0.01);
            $this->assertSame('rule', $row->owner_type);
            $this->assertSame($productRule, (int) $row->owner_id);
            $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($productId), 'telegram');
            $this->assertSame('rule', $info['source']);
            $this->assertEqualsWithDelta(170000.0, $info['min'], 0.01);
            $this->assertSame(OSH_Pricing::sourceLabel('rule'), $info['label']);

            // Re-applying rules updates from the new regular price without compounding the old discount.
            $product = wc_get_product($productId);
            $product->set_regular_price('250000');
            $product->save();
            $result = OSH_Admin_Products::applyChannelRules(false, 0);
            $this->assertSame(1, (int) ($result['updated'] ?? 0), wp_json_encode($result));
            $row = $this->channelRow($productId, 'telegram');
            $this->assertEqualsWithDelta(213000.0, (float) $row->price, 0.01);
            $this->assertSame($productRule, (int) $row->owner_id);

            // Deactivating the product rule lets the general rule win on the same base price.
            $wpdb->update(OSH_Plugin::table('price_rules'), ['active' => 0], ['id' => $productRule], ['%d'], ['%d']);
            $result = OSH_Admin_Products::applyChannelRules(false, 0);
            $this->assertSame(1, (int) ($result['updated'] ?? 0), wp_json_encode($result));
            $row = $this->channelRow($productId, 'telegram');
            $this->assertEqualsWithDelta(125000.0, (float) $row->price, 0.01);
            $this->assertSame($generalRule, (int) $row->owner_id);
            $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($productId), 'telegram');
            $this->assertEqualsWithDelta(125000.0, $info['min'], 0.01);
        } finally {
            $taskIds = $wpdb->get_col("SELECT id FROM " . OSH_Plugin::table('tasks') . " WHERE type = 'channel_rules'") ?: [];
            foreach ($taskIds as $taskId) {
                $this->taskIds[] = (string) $taskId;
            }
        }
    }

    private function jalaliFields(string $prefix, int $timestamp): array
    {
        $parts = OSH_Utils::mysqlToJalaliParts(wp_date('Y-m-d H:i:s', $timestamp, wp_timezone()));
        $this->assertNotNull($parts);
        return [
            $prefix . '_jdate' => sprintf('%04d/%02d/%02d', $parts['jy'], $parts['jm'], $parts['jd']),
            $prefix . '_hour' => (string) $parts['hour'],
            $prefix . '_minute' => (string) $parts['minute'],
        ];
    }

    public function test_preview_is_read_only_and_apply_from_preview_persists_once(): void
    {
        global $wpdb;
        $oldOwnership = get_option('osh_campaign_ownership_policies', '__missing__');
        try {
            $product = $this->makeProduct(['regular_price' => 200000, 'stock' => 5]);
            $productId = $product->get_id();
            $this->productIds[] = $productId;
            $this->setChannelPrice($productId, 'telegram', 200000);
            $campaignsTable = OSH_Plugin::table('campaigns');
            $productsTable = OSH_Plugin::table('campaign_products');
            $beforeCampaigns = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaignsTable}");
            $beforeSelections = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$productsTable}");
            $beforeStarts = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE hook = 'osh_campaign_start'");
            $start = time() - 60;
            $end = time() + 3600;
            $payload = array_merge([
                'osh_nonce' => wp_create_nonce('osh_save_campaign'),
                'action' => 'osh_save_campaign',
                'campaign_id' => '0',
                'name' => 'OSH Preview Only ' . wp_generate_password(5, false),
                'description' => 'preview fixture',
                'type' => 'percent',
                'amount' => '10',
                'round_to' => '1000',
                'channels' => ['woocommerce', 'telegram'],
                'products' => [$productId],
                'show_label' => '1',
                'show_strikethrough' => '1',
                'overwrite_owned' => '1',
                'categories_provided' => '1',
                'phase' => 'preview',
            ], $this->jalaliFields('start', $start), $this->jalaliFields('end', $end));
            $response = $this->post([OSH_Plugin::class, 'saveCampaign'], $payload);
            $this->assertSame('success', $response['type'], $response['notice']);
            $this->assertStringContainsString('ذخیره یا زمان‌بندی نشده', $response['notice']);
            $this->assertSame($beforeCampaigns, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaignsTable}"), 'preview must not create a campaign row');
            $this->assertSame($beforeSelections, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$productsTable}"), 'preview must not create selection rows');
            $this->assertSame($beforeStarts, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE hook = 'osh_campaign_start'"), 'preview must not schedule the campaign');
            $this->assertSame('', (string) wc_get_product($productId)->get_sale_price());
            $this->assertEqualsWithDelta(200000.0, (float) OSH_Plugin::channelPrice($productId, 'telegram'), 0.01);

            $stored = get_transient('osh_campaign_preview_' . get_current_user_id());
            $this->assertIsArray($stored);
            $this->assertTrue((bool) ($stored['in_memory'] ?? false));
            $this->assertSame(0, (int) $stored['campaign']->id);
            $this->assertNotEmpty($stored['rows']);

            // Confirming the preview is the first moment the campaign is persisted and applied.
            $confirm = $this->post([OSH_Plugin::class, 'applyCampaignHandler'], [
                'osh_nonce' => wp_create_nonce('osh_apply_campaign'),
                'action' => 'osh_apply_campaign',
                'campaign_id' => '0',
                'from_preview' => '1',
                'preview_token' => (string) $stored['token'],
            ]);
            $this->assertSame('success', $confirm['type'], $confirm['notice']);
            $this->assertSame($beforeCampaigns + 1, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaignsTable}"));
            $newCampaignId = (int) $wpdb->get_var("SELECT id FROM {$campaignsTable} ORDER BY id DESC LIMIT 1");
            $this->campaignIds[] = $newCampaignId;
            $this->assertSame('ACTIVE', (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$campaignsTable} WHERE id = %d", $newCampaignId)));
            $this->assertSame('180000', (string) wc_get_product($productId)->get_price());
            $this->assertEqualsWithDelta(180000.0, (float) OSH_Plugin::channelPrice($productId, 'telegram'), 0.01);
            $this->assertFalse(get_transient('osh_campaign_preview_' . get_current_user_id()));
        } finally {
            if ($oldOwnership === '__missing__') {
                delete_option('osh_campaign_ownership_policies');
            } else {
                update_option('osh_campaign_ownership_policies', $oldOwnership, false);
            }
        }
    }

    public function test_stale_rule_prices_are_released_but_campaign_owned_prices_are_never_overwritten(): void
    {
        global $wpdb;
        try {
            $product = $this->makeProduct(['regular_price' => 200000, 'stock' => 5]);
            $productId = $product->get_id();
            $this->productIds[] = $productId;
            $now = current_time('mysql');
            $wpdb->insert(OSH_Plugin::table('price_rules'), [
                'channel_key' => 'telegram',
                'category_id' => 0,
                'product_id' => $productId,
                'priority' => 10,
                'mode' => 'percent',
                'amount' => -10,
                'round_to' => 1000,
                'active' => 1,
                'created_at' => $now,
            ]);
            $ruleId = (int) $wpdb->insert_id;
            $this->ruleIds[] = $ruleId;
            $applied = OSH_Admin_Products::applyChannelRules(false, 0);
            $this->assertSame(1, (int) ($applied['updated'] ?? 0), wp_json_encode($applied));
            $this->assertEqualsWithDelta(180000.0, (float) $this->channelRow($productId, 'telegram')->price, 0.01);
            $this->assertSame('rule', $this->channelRow($productId, 'telegram')->owner_type);

            // Deleting the rule and re-applying releases the stale rule-owned row.
            $wpdb->update(OSH_Plugin::table('price_rules'), ['active' => 0], ['id' => $ruleId], ['%d'], ['%d']);
            $released = OSH_Admin_Products::applyChannelRules(false, 0);
            $this->assertSame(1, (int) ($released['released'] ?? 0), wp_json_encode($released));
            $this->assertNull($this->channelRow($productId, 'telegram'));
            $info = OSH_Admin_Products::effectivePriceInfo(wc_get_product($productId), 'telegram');
            $this->assertSame('site', $info['source']);
            $this->assertEqualsWithDelta(200000.0, $info['min'], 0.01);

            // A campaign-owned row is protected even while a rule matches the product.
            $campaignId = $this->insertCampaign(['status' => 'ACTIVE', 'channels' => 'telegram']);
            $this->setChannelPrice($productId, 'telegram', 150000, 0, 'campaign', $campaignId);
            $wpdb->insert(OSH_Plugin::table('price_rules'), [
                'channel_key' => 'telegram',
                'category_id' => 0,
                'product_id' => $productId,
                'priority' => 10,
                'mode' => 'percent',
                'amount' => -10,
                'round_to' => 1000,
                'active' => 1,
                'created_at' => $now,
            ]);
            $this->ruleIds[] = (int) $wpdb->insert_id;
            $protected = OSH_Admin_Products::applyChannelRules(false, 0);
            $this->assertSame(0, (int) ($protected['updated'] ?? 0), wp_json_encode($protected));
            $row = $this->channelRow($productId, 'telegram');
            $this->assertEqualsWithDelta(150000.0, (float) $row->price, 0.01);
            $this->assertSame('campaign', $row->owner_type);
            $this->assertSame($campaignId, (int) $row->owner_id);
        } finally {
            $taskIds = $wpdb->get_col("SELECT id FROM " . OSH_Plugin::table('tasks') . " WHERE type = 'channel_rules'") ?: [];
            foreach ($taskIds as $taskId) {
                $this->taskIds[] = (string) $taskId;
            }
        }
    }

    public function test_conflict_map_never_reports_a_campaign_as_conflicting_with_itself(): void
    {
        global $wpdb;
        $product = $this->makeProduct(['regular_price' => 200000, 'stock' => 5]);
        $productId = $product->get_id();
        $this->productIds[] = $productId;
        $a = $this->insertCampaign(['status' => 'ACTIVE', 'channels' => 'woocommerce']);
        $b = $this->insertCampaign(['status' => 'ACTIVE', 'channels' => 'woocommerce']);
        foreach ([$a, $b] as $campaignId) {
            $wpdb->insert(OSH_Plugin::table('campaign_products'), ['campaign_id' => $campaignId, 'product_id' => $productId, 'variation_id' => 0]);
        }
        OSH_Campaigns::flushTargetCache();
        $rowA = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $a));
        $rowB = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $b));
        $map = OSH_Campaigns::conflictMap([$rowA, $rowA, $rowB]);
        $this->assertArrayNotHasKey($a, array_filter((array) ($map[$a] ?? []), static fn ($item) => (int) $item['id'] === $a));
        $this->assertArrayNotHasKey($b, array_filter((array) ($map[$b] ?? []), static fn ($item) => (int) $item['id'] === $b));
        $this->assertSame(1, count(array_filter((array) ($map[$a] ?? []), static fn ($item) => (int) $item['id'] === $b)));
        $this->assertSame(1, count(array_filter((array) ($map[$b] ?? []), static fn ($item) => (int) $item['id'] === $a)));
    }
}
