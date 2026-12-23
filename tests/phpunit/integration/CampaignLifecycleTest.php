<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use OSH_Campaigns;
use OSH_Plugin;
use OSH_Tasks;
use OSH_Utils;
use RuntimeException;

/** Campaign lifecycle, Jalali scheduling, overlap policy, restoration and idempotency. */
final class CampaignLifecycleTest extends OshIntegrationTestCase
{
    /** @var int[] */
    private array $campaignIds = [];
    /** @var int[] */
    private array $productIds = [];
    /** @var int[] */
    private array $termIds = [];
    private bool $hadOwnershipOption = false;
    private $oldOwnershipOption = null;
    private string $oldTimezone = '';
    private $oldGmtOffset = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->hadOwnershipOption = get_option('osh_campaign_ownership_policies', '__osh_missing__') !== '__osh_missing__';
        $this->oldOwnershipOption = get_option('osh_campaign_ownership_policies', null);
        $this->oldTimezone = (string) get_option('timezone_string', '');
        $this->oldGmtOffset = get_option('gmt_offset', '');
        delete_transient('osh_campaign_preview_' . get_current_user_id());
        delete_transient('osh_campaign_admin_catchup');
        delete_transient('osh_blocked_campaign_retry');
        OSH_Campaigns::flushTargetCache();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        delete_transient('osh_campaign_preview_' . get_current_user_id());
        delete_transient('osh_campaign_admin_catchup');
        delete_transient('osh_blocked_campaign_retry');
        OSH_Campaigns::flushTargetCache();
        $tasks = OSH_Plugin::table('tasks');
        $history = OSH_Plugin::table('price_history');
        $prices = OSH_Plugin::table('channel_prices');
        foreach ($this->campaignIds as $campaignId) {
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions('osh_campaign_start', [$campaignId], 'omniseller-hub');
                as_unschedule_all_actions('osh_campaign_end', [$campaignId], 'omniseller-hub');
            }
            wp_clear_scheduled_hook('osh_campaign_start', [$campaignId]);
            wp_clear_scheduled_hook('osh_campaign_end', [$campaignId]);
            $taskIds = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM {$tasks} WHERE payload LIKE %s",
                '%' . $wpdb->esc_like('"campaign_id":' . $campaignId . ',') . '%'
            ));
            foreach ($taskIds as $taskId) {
                if (function_exists('as_unschedule_action')) {
                    as_unschedule_action('osh_process_task', [(string) $taskId], 'omniseller-hub');
                }
                wp_clear_scheduled_hook('osh_process_task', [(string) $taskId]);
                $wpdb->delete($tasks, ['id' => (string) $taskId]);
            }
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$history} WHERE rule_id = %d AND batch_id LIKE %s",
                $campaignId,
                $wpdb->esc_like('cmp_') . '%'
            ));
            $wpdb->delete($prices, ['owner_type' => 'campaign', 'owner_id' => $campaignId]);
            $wpdb->delete(OSH_Plugin::table('campaign_products'), ['campaign_id' => $campaignId]);
            $wpdb->delete(OSH_Plugin::table('campaigns'), ['id' => $campaignId]);
        }
        if ($this->productIds) {
            $placeholders = implode(',', array_fill(0, count($this->productIds), '%d'));
            $wpdb->query($wpdb->prepare("DELETE FROM {$prices} WHERE product_id IN ({$placeholders})", ...$this->productIds));
        }
        foreach ($this->productIds as $productId) {
            $this->deleteProduct($productId);
        }
        foreach ($this->termIds as $termId) {
            wp_delete_term($termId, 'product_cat');
        }
        if ($this->hadOwnershipOption) {
            update_option('osh_campaign_ownership_policies', $this->oldOwnershipOption, false);
        } else {
            delete_option('osh_campaign_ownership_policies');
        }
        update_option('timezone_string', $this->oldTimezone);
        update_option('gmt_offset', $this->oldGmtOffset);
        OSH_Campaigns::flushTargetCache();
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

    private function makeProductWithPrice(float $price, ?int $termId = null, array $args = []): int
    {
        $product = $this->makeProduct(array_merge(['regular_price' => $price, 'stock' => 5], $args));
        $productId = $product->get_id();
        $this->productIds[] = $productId;
        if ($termId) {
            wp_set_object_terms($productId, [$termId], 'product_cat');
        }
        return $productId;
    }

    private function makeVariableWithVariations(): array
    {
        $parent = $this->makeVariableProduct([5, 7]);
        $parentId = $parent->get_id();
        $this->productIds[] = $parentId;
        $variationIds = array_map('intval', $parent->get_children());
        sort($variationIds);
        return [$parentId, $variationIds];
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

    private function jalaliFields(string $prefix, int $timestamp): array
    {
        $local = wp_date('Y-m-d H:i:s', $timestamp, wp_timezone());
        $parts = OSH_Utils::mysqlToJalaliParts($local);
        $this->assertNotNull($parts, 'fixture timestamp must convert to Jalali');
        return [
            $prefix . '_jdate' => sprintf('%04d/%02d/%02d', $parts['jy'], $parts['jm'], $parts['jd']),
            $prefix . '_hour' => (string) $parts['hour'],
            $prefix . '_minute' => (string) $parts['minute'],
        ];
    }

    private function campaignPayload(int $startTs, int $endTs, array $extra = [], int $id = 0): array
    {
        return array_merge([
            'osh_nonce' => wp_create_nonce('osh_save_campaign'),
            'action' => 'osh_save_campaign',
            'campaign_id' => (string) $id,
            'name' => 'OSH PHPUnit Campaign ' . wp_generate_password(5, false),
            'description' => 'fixture',
            'type' => 'percent',
            'amount' => '10',
            'round_to' => '1000',
            'channels' => ['woocommerce', 'telegram'],
            'show_label' => '1',
            'show_strikethrough' => '1',
            'categories_provided' => '1',
            'phase' => 'save',
        ], $this->jalaliFields('start', $startTs), $this->jalaliFields('end', $endTs), $extra);
    }

    private function saveCampaign(array $payload): array
    {
        return $this->post([OSH_Plugin::class, 'saveCampaign'], $payload);
    }

    private function rememberCampaign(int $id): int
    {
        if ($id > 0) {
            $this->campaignIds[] = $id;
        }
        return $id;
    }

    private function campaignRow(int $id): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $id)) ?: null;
    }

    private function latestCampaignId(string $name): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . OSH_Plugin::table('campaigns') . ' WHERE name = %s ORDER BY id DESC LIMIT 1', $name));
    }

    private function storedSalePrice(int $itemId): string
    {
        wp_cache_delete($itemId, 'post_meta');
        wp_cache_delete($itemId, 'posts');
        $sale = wc_get_product($itemId)->get_sale_price();
        return $sale === null ? '' : (string) $sale;
    }

    private function channelRow(int $productId, string $channel, int $variationId = 0): ?object
    {
        return OSH_Plugin::channelPriceRow($productId, $channel, $variationId);
    }

    public function test_future_save_preview_apply_idempotency_and_restore_with_actual_prices(): void
    {
        $catA = $this->makeTerm('OSH Campaign Cat A');
        $catB = $this->makeTerm('OSH Campaign Cat B');
        $p1 = $this->makeProductWithPrice(200000, $catA);
        $p2 = $this->makeProductWithPrice(300000, $catB);
        $this->setChannelPrice($p1, 'telegram', 180000, 0, 'manual', 0);

        $start = time() + 3600;
        $end = time() + 7200;
        $name = 'OSH Future Preview ' . wp_generate_password(5, false);
        $payload = $this->campaignPayload($start, $end, [
            'name' => $name,
            'categories' => [$catA],
            'overwrite_owned' => '1',
            'phase' => 'preview',
        ]);
        $previewResponse = $this->saveCampaign($payload);
        $this->assertSame('success', $previewResponse['type'], $previewResponse['notice']);
        $this->assertSame(0, $this->latestCampaignId($name), 'preview must not create a campaign row');
        $preview = get_transient('osh_campaign_preview_' . get_current_user_id());
        $this->assertIsArray($preview);
        $this->assertTrue(!empty($preview['in_memory']));
        $this->assertSame(0, (int) $preview['campaign']->id);
        $this->assertCount(2, $preview['rows']);
        $rowsByChannel = array_column($preview['rows'], null, 'channel');
        $this->assertArrayHasKey('woocommerce', $rowsByChannel);
        $this->assertArrayHasKey('telegram', $rowsByChannel);
        $this->assertEqualsWithDelta(200000.0, (float) $rowsByChannel['woocommerce']['base'], 0.01);
        $this->assertEqualsWithDelta(180000.0, (float) $rowsByChannel['woocommerce']['new'], 0.01);
        $this->assertEqualsWithDelta(-10.0, (float) $rowsByChannel['woocommerce']['delta'], 0.01);
        $this->assertEqualsWithDelta(180000.0, (float) $rowsByChannel['telegram']['base'], 0.01);
        $this->assertEqualsWithDelta(162000.0, (float) $rowsByChannel['telegram']['new'], 0.01);
        $this->assertEqualsWithDelta(-10.0, (float) $rowsByChannel['telegram']['delta'], 0.01);
        $this->assertSame('', $rowsByChannel['woocommerce']['skip']);
        $this->assertSame('', $rowsByChannel['telegram']['skip']);
        // Preview changed neither WooCommerce nor channel prices.
        $this->assertSame('', $this->storedSalePrice($p1));
        $this->assertEqualsWithDelta(180000.0, (float) $this->channelRow($p1, 'telegram')->price, 0.01);
        $this->assertSame('manual', $this->channelRow($p1, 'telegram')->owner_type);

        // Confirming the preview is the first write: it persists the future campaign as SCHEDULED.
        $confirm = $this->post([OSH_Plugin::class, 'applyCampaignHandler'], [
            'osh_nonce' => wp_create_nonce('osh_apply_campaign'),
            'action' => 'osh_apply_campaign',
            'campaign_id' => '0',
            'from_preview' => '1',
            'preview_token' => (string) $preview['token'],
        ]);
        $this->assertSame('success', $confirm['type'], $confirm['notice']);
        $campaignId = $this->rememberCampaign($this->latestCampaignId($name));
        $this->assertGreaterThan(0, $campaignId);
        $row = $this->campaignRow($campaignId);
        $this->assertNotNull($row);
        $this->assertSame('SCHEDULED', $row->status, 'future save must be SCHEDULED, never COMPLETED/ACTIVE');
        $this->assertSame((string) $catA, (string) $row->category_ids);
        $this->assertSame('', $this->storedSalePrice($p1));
        $this->assertEqualsWithDelta(180000.0, (float) $this->channelRow($p1, 'telegram')->price, 0.01);
        $this->assertSame('manual', $this->channelRow($p1, 'telegram')->owner_type);

        // Simulate reaching the start time, then deliver the scheduled start callback.
        global $wpdb;
        $wpdb->update(OSH_Plugin::table('campaigns'), [
            'start_at' => wp_date('Y-m-d H:i:s', time() - 60, wp_timezone()),
            'end_at' => wp_date('Y-m-d H:i:s', time() + 3600, wp_timezone()),
        ], ['id' => $campaignId]);
        OSH_Campaigns::flushTargetCache();
        OSH_Plugin::campaignStart($campaignId);
        $row = $this->campaignRow($campaignId);
        $this->assertSame('ACTIVE', $row->status);
        $this->assertSame('180000', $this->storedSalePrice($p1));
        $this->assertEqualsWithDelta(162000.0, (float) $this->channelRow($p1, 'telegram')->price, 0.01);
        $this->assertSame('campaign', $this->channelRow($p1, 'telegram')->owner_type);
        $this->assertSame($campaignId, (int) $this->channelRow($p1, 'telegram')->owner_id);
        $this->assertSame('', $this->storedSalePrice($p2));
        $this->assertNull($this->channelRow($p2, 'telegram'));
        $wpProduct = wc_get_product($p1);
        $this->assertSame((string) $campaignId, (string) $wpProduct->get_meta('_osh_campaign_id'));

        // Repeated cron/start/apply calls must not compound the discount or add journal rows.
        OSH_Plugin::campaignStart($campaignId);
        $repeat = OSH_Campaigns::apply($campaignId);
        $this->assertTrue((bool) ($repeat['ok'] ?? false));
        $this->assertArrayHasKey('already_applied', $repeat);
        $this->assertTrue((bool) $repeat['already_applied']);
        $this->assertSame('180000', $this->storedSalePrice($p1));
        $this->assertEqualsWithDelta(162000.0, (float) $this->channelRow($p1, 'telegram')->price, 0.01);
        $journalCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . OSH_Plugin::table('price_history') . " WHERE rule_id = %d AND batch_id LIKE %s",
            $campaignId,
            $wpdb->esc_like('cmp_') . '%'
        ));
        $this->assertSame(2, $journalCount, 'one journal row per channel/item, no duplicate apply');

        // End via the admin handler: sale price and channel ownership/price are restored.
        $endResponse = $this->post([OSH_Plugin::class, 'endCampaignHandler'], [
            'osh_nonce' => wp_create_nonce('osh_end_campaign'),
            'action' => 'osh_end_campaign',
            'campaign_id' => (string) $campaignId,
            'mode' => 'COMPLETED',
        ]);
        $this->assertSame('success', $endResponse['type'], $endResponse['notice']);
        $this->assertSame('COMPLETED', $this->campaignRow($campaignId)->status);
        $this->assertSame('', $this->storedSalePrice($p1));
        $channelRow = $this->channelRow($p1, 'telegram');
        $this->assertNotNull($channelRow);
        $this->assertEqualsWithDelta(180000.0, (float) $channelRow->price, 0.01);
        $this->assertSame('manual', $channelRow->owner_type);
        $this->assertSame(0, (int) $channelRow->owner_id);
        $this->assertSame('', (string) wc_get_product($p1)->get_meta('_osh_campaign_id'));
        $this->assertSame('', $this->storedSalePrice($p2));
    }

    public function test_overlapping_category_and_product_campaign_fails_without_completing(): void
    {
        global $wpdb;
        $cat = $this->makeTerm('OSH Overlap Cat');
        $productId = $this->makeProductWithPrice(100000, $cat);
        $start = time() + 3600;
        $end = time() + 7200;

        $nameOne = 'OSH Overlap One ' . wp_generate_password(4, false);
        $first = $this->saveCampaign($this->campaignPayload($start, $end, [
            'name' => $nameOne,
            'categories' => [$cat],
        ]));
        $this->assertSame('success', $first['type'], $first['notice']);
        $idOne = $this->rememberCampaign($this->latestCampaignId($nameOne));

        $nameTwo = 'OSH Overlap Two ' . wp_generate_password(4, false);
        $second = $this->saveCampaign($this->campaignPayload($start, $end, [
            'name' => $nameTwo,
            'products' => [$productId],
            'channels' => ['woocommerce'],
        ]));
        $this->assertSame('success', $second['type'], $second['notice']);
        $idTwo = $this->rememberCampaign($this->latestCampaignId($nameTwo));
        $this->assertSame('SCHEDULED', $this->campaignRow($idOne)->status);
        $this->assertSame('SCHEDULED', $this->campaignRow($idTwo)->status);

        OSH_Campaigns::flushTargetCache();
        $campaignTwo = $this->campaignRow($idTwo);
        $this->assertNotNull(OSH_Campaigns::conflict($campaignTwo), 'category-based conflict must be detected');

        // Move campaign two into its active window without moving campaign one out of overlap.
        $wpdb->update(OSH_Plugin::table('campaigns'), [
            'start_at' => wp_date('Y-m-d H:i:s', time() - 60, wp_timezone()),
            'end_at' => wp_date('Y-m-d H:i:s', time() + 3600, wp_timezone()),
        ], ['id' => $idTwo]);
        OSH_Campaigns::flushTargetCache();
        $result = OSH_Campaigns::apply($idTwo);
        $this->assertFalse((bool) ($result['ok'] ?? true));
        $this->assertStringContainsString('تداخل', (string) ($result['error'] ?? ''));
        $this->assertSame('FAILED', $this->campaignRow($idTwo)->status);
        $this->assertNotContains($this->campaignRow($idTwo)->status, ['ACTIVE', 'COMPLETED']);
        $this->assertSame('', $this->storedSalePrice($productId));
        $failedAudit = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . OSH_Plugin::table('audit') . " WHERE action = 'campaign_failed' AND object_id = %d",
            $idTwo
        ));
        $this->assertGreaterThanOrEqual(1, $failedAudit);
    }

    public function test_invalid_jalali_dates_and_dst_skipped_local_times_are_rejected(): void
    {
        global $wpdb;
        $productId = $this->makeProductWithPrice(100000);
        $campaigns = OSH_Plugin::table('campaigns');
        $before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaigns}");
        $start = time() + 3600;
        $end = time() + 7200;
        $base = $this->campaignPayload($start, $end, [
            'products' => [$productId],
            'channels' => ['woocommerce'],
        ]);

        $invalidCases = [
            'month 13' => ['start_jdate' => '1405/13/01'],
            'non-leap Esfand 30' => ['start_jdate' => '1404/12/30'],
            'month 7 day 31' => ['start_jdate' => '1405/07/31'],
            'day zero' => ['start_jdate' => '1405/01/00'],
            'hour 24' => ['start_hour' => '24'],
            'minute 60' => ['start_minute' => '60'],
            'end before start' => ['end_jdate' => '1405/01/01', 'end_hour' => '0', 'end_minute' => '0'],
            'percent over 95' => ['amount' => '96'],
            'zero amount' => ['amount' => '0'],
        ];
        foreach ($invalidCases as $label => $patch) {
            $response = $this->saveCampaign(array_merge($base, $patch));
            $this->assertSame('error', $response['type'], "{$label} should be rejected: " . $response['notice']);
            $this->assertSame($before, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaigns}"), "{$label} must not insert a campaign");
        }

        // Persian digits are accepted, and the stored date matches the strict Jalali conversion.
        $targetStart = (int) (floor(time() / 60) * 60) + 2 * DAY_IN_SECONDS;
        $targetEnd = $targetStart + 3600;
        $fields = $this->jalaliFields('start', $targetStart);
        $validName = 'OSH Persian Digits ' . wp_generate_password(4, false);
        $valid = $this->saveCampaign(array_merge(
            $base,
            $fields,
            $this->jalaliFields('end', $targetEnd),
            ['name' => $validName]
        ));
        $this->assertSame('success', $valid['type'], $valid['notice']);
        $validId = $this->rememberCampaign($this->latestCampaignId($validName));
        $validRow = $this->campaignRow($validId);
        $this->assertNotNull($validRow);
        $this->assertSame('SCHEDULED', $validRow->status);
        $this->assertSame(wp_date('Y-m-d H:i:s', $targetStart, wp_timezone()), $validRow->start_at);
        $this->assertSame(wp_date('Y-m-d H:i:s', $targetEnd, wp_timezone()), $validRow->end_at);
        $persianFields = [
            'start_jdate' => OSH_Utils::faDigits(str_replace('/', '/', $fields['start_jdate'])),
            'start_hour' => OSH_Utils::faDigits($fields['start_hour']),
            'start_minute' => OSH_Utils::faDigits($fields['start_minute']),
        ];
        $persianName = 'OSH Persian Valid ' . wp_generate_password(4, false);
        $persian = $this->saveCampaign(array_merge(
            $base,
            $persianFields,
            $this->jalaliFields('end', $targetEnd),
            ['name' => $persianName]
        ));
        $this->assertSame('success', $persian['type'], $persian['notice']);
        $persianId = $this->rememberCampaign($this->latestCampaignId($persianName));
        $this->assertSame(wp_date('Y-m-d H:i:s', $targetStart, wp_timezone()), $this->campaignRow($persianId)->start_at);

        // DST spring-forward in America/New_York 2027-03-14 02:30 does not exist.
        update_option('timezone_string', 'America/New_York');
        [$jy, $jm, $jd] = OSH_Utils::toJalali(2027, 3, 14);
        $dstDate = sprintf('%04d/%02d/%02d', $jy, $jm, $jd);
        $beforeDst = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaigns}");
        $dstRejected = $this->saveCampaign(array_merge($base, [
            'name' => 'OSH DST Rejected ' . wp_generate_password(4, false),
            'start_jdate' => $dstDate,
            'start_hour' => '2',
            'start_minute' => '30',
            'end_jdate' => sprintf('%04d/%02d/%02d', $jy, $jm, $jd + 1),
            'end_hour' => '5',
            'end_minute' => '0',
        ]));
        $this->assertSame('error', $dstRejected['type']);
        $this->assertStringContainsString('معتبر نیست', $dstRejected['notice']);
        $this->assertSame($beforeDst, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaigns}"));

        // Valid local time in the same timezone stores the site-local wall time (no UTC shift).
        $tz = wp_timezone();
        $nyStart = (new \DateTimeImmutable('2027-06-15 10:30:00', $tz))->getTimestamp();
        $nyEnd = (new \DateTimeImmutable('2027-06-15 12:45:00', $tz))->getTimestamp();
        $nyName = 'OSH NY Valid ' . wp_generate_password(4, false);
        $nySaved = $this->saveCampaign($this->campaignPayload($nyStart, $nyEnd, [
            'name' => $nyName,
            'products' => [$productId],
            'channels' => ['woocommerce'],
        ]));
        $this->assertSame('success', $nySaved['type'], $nySaved['notice']);
        $nyId = $this->rememberCampaign($this->latestCampaignId($nyName));
        $nyRow = $this->campaignRow($nyId);
        $this->assertSame('2027-06-15 10:30:00', $nyRow->start_at);
        $this->assertSame('2027-06-15 12:45:00', $nyRow->end_at);
        $parts = OSH_Utils::mysqlToJalaliParts($nyRow->start_at);
        $this->assertSame(OSH_Utils::mysqlToJalaliParts('2027-06-15 10:30:00'), $parts);
        $this->assertSame(10, $parts['hour']);
        $this->assertSame(30, $parts['minute']);
    }

    public function test_manual_price_changes_during_campaign_are_preserved_on_end(): void
    {
        global $wpdb;
        $productId = $this->makeProductWithPrice(100000);
        $this->setChannelPrice($productId, 'telegram', 80000, 0, 'manual', 0);
        $name = 'OSH Manual Change ' . wp_generate_password(4, false);
        $response = $this->saveCampaign($this->campaignPayload(time() - 60, time() + 3600, [
            'name' => $name,
            'products' => [$productId],
            'channels' => ['woocommerce', 'telegram'],
            'overwrite_owned' => '1',
        ]));
        $this->assertSame('success', $response['type'], $response['notice']);
        $campaignId = $this->rememberCampaign($this->latestCampaignId($name));
        $apply = OSH_Campaigns::apply($campaignId);
        $this->assertTrue((bool) ($apply['ok'] ?? false), (string) ($apply['error'] ?? ''));
        $this->assertSame('ACTIVE', $this->campaignRow($campaignId)->status);
        $this->assertSame('90000', $this->storedSalePrice($productId));
        $this->assertEqualsWithDelta(72000.0, (float) $this->channelRow($productId, 'telegram')->price, 0.01);

        // Admin changes WooCommerce sale price and takes over the channel price manually.
        $fresh = wc_get_product($productId);
        $fresh->set_sale_price('85000');
        $fresh->save();
        $this->setChannelPrice($productId, 'telegram', 70000, 0, 'manual', 0);

        $end = OSH_Campaigns::end($campaignId, 'COMPLETED');
        $this->assertTrue((bool) ($end['ok'] ?? false), (string) ($end['error'] ?? ''));
        $this->assertSame(0, (int) ($end['restored'] ?? -1));
        $this->assertGreaterThanOrEqual(2, (int) ($end['skipped'] ?? 0));
        $this->assertSame('COMPLETED', $this->campaignRow($campaignId)->status);
        $this->assertSame('85000', $this->storedSalePrice($productId), 'later WooCommerce manual sale price must not be overwritten');
        $channelRow = $this->channelRow($productId, 'telegram');
        $this->assertEqualsWithDelta(70000.0, (float) $channelRow->price, 0.01);
        $this->assertSame('manual', $channelRow->owner_type);
        $this->assertSame(0, (int) $channelRow->owner_id);
        $skippedJournal = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . OSH_Plugin::table('price_history') . " WHERE rule_id = %d AND batch_id LIKE %s AND status = 'skipped'",
            $campaignId,
            $wpdb->esc_like('cmp_') . '%'
        ));
        $this->assertSame(2, $skippedJournal);
    }

    public function test_cancel_restores_prices_and_expired_scheduled_campaign_closes_as_completed(): void
    {
        global $wpdb;
        $productId = $this->makeProductWithPrice(100000);
        $this->setChannelPrice($productId, 'telegram', 90000, 0, 'manual', 0);
        $name = 'OSH Cancel Active ' . wp_generate_password(4, false);
        $save = $this->saveCampaign($this->campaignPayload(time() - 60, time() + 3600, [
            'name' => $name,
            'products' => [$productId],
            'channels' => ['woocommerce', 'telegram'],
            'overwrite_owned' => '1',
        ]));
        $this->assertSame('success', $save['type'], $save['notice']);
        $campaignId = $this->rememberCampaign($this->latestCampaignId($name));
        $apply = OSH_Campaigns::apply($campaignId);
        $this->assertTrue((bool) ($apply['ok'] ?? false), (string) ($apply['error'] ?? ''));
        $this->assertSame('90000', $this->storedSalePrice($productId));
        $this->assertEqualsWithDelta(81000.0, (float) $this->channelRow($productId, 'telegram')->price, 0.01);

        $cancel = OSH_Campaigns::end($campaignId, 'CANCELLED');
        $this->assertTrue((bool) ($cancel['ok'] ?? false), (string) ($cancel['error'] ?? ''));
        $this->assertSame('CANCELLED', $this->campaignRow($campaignId)->status);
        $this->assertSame('', $this->storedSalePrice($productId));
        $this->assertEqualsWithDelta(90000.0, (float) $this->channelRow($productId, 'telegram')->price, 0.01);
        $this->assertSame('manual', $this->channelRow($productId, 'telegram')->owner_type);

        // A scheduled campaign that expires before its start closes truthfully as COMPLETED.
        $nameExpired = 'OSH Expired Scheduled ' . wp_generate_password(4, false);
        $expiredSave = $this->saveCampaign($this->campaignPayload(time() + 3600, time() + 7200, [
            'name' => $nameExpired,
            'products' => [$productId],
            'channels' => ['woocommerce'],
        ]));
        $this->assertSame('success', $expiredSave['type'], $expiredSave['notice']);
        $expiredId = $this->rememberCampaign($this->latestCampaignId($nameExpired));
        $this->assertSame('SCHEDULED', $this->campaignRow($expiredId)->status);
        $wpdb->update(OSH_Plugin::table('campaigns'), [
            'start_at' => wp_date('Y-m-d H:i:s', time() - 7200, wp_timezone()),
            'end_at' => wp_date('Y-m-d H:i:s', time() - 3600, wp_timezone()),
        ], ['id' => $expiredId]);
        OSH_Campaigns::flushTargetCache();
        OSH_Plugin::campaignStart($expiredId);
        $this->assertSame('COMPLETED', $this->campaignRow($expiredId)->status);
        $this->assertSame('', $this->storedSalePrice($productId));
        $appliedRows = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . OSH_Plugin::table('price_history') . " WHERE rule_id = %d AND batch_id LIKE %s AND status = 'applied'",
            $expiredId,
            $wpdb->esc_like('cmp_') . '%'
        ));
        $this->assertSame(0, $appliedRows);
    }

    public function test_failed_apply_is_resumable_without_duplicate_discount(): void
    {
        global $wpdb;
        $productId = $this->makeProductWithPrice(100000);
        $name = 'OSH Resume Apply ' . wp_generate_password(4, false);
        $save = $this->saveCampaign($this->campaignPayload(time() - 60, time() + 3600, [
            'name' => $name,
            'products' => [$productId],
            'channels' => ['woocommerce'],
        ]));
        $this->assertSame('success', $save['type'], $save['notice']);
        $campaignId = $this->rememberCampaign($this->latestCampaignId($name));

        $throwOnce = static function () {
            throw new RuntimeException('simulated mid-apply failure');
        };
        add_action('osh_campaign_apply_item', $throwOnce, 10, 0);
        try {
            $first = OSH_Campaigns::apply($campaignId);
        } finally {
            remove_action('osh_campaign_apply_item', $throwOnce, 10);
        }
        $this->assertFalse((bool) ($first['ok'] ?? true));
        $this->assertTrue((bool) ($first['resumable'] ?? false));
        $this->assertSame('FAILED', $this->campaignRow($campaignId)->status);
        $this->assertNotSame('COMPLETED', $this->campaignRow($campaignId)->status);
        $this->assertSame('', $this->storedSalePrice($productId));
        $pending = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . OSH_Plugin::table('price_history') . " WHERE rule_id = %d AND batch_id LIKE %s AND status = 'pending'",
            $campaignId,
            $wpdb->esc_like('cmp_') . '%'
        ));
        $this->assertSame(1, $pending);

        $retry = OSH_Campaigns::apply($campaignId);
        $this->assertTrue((bool) ($retry['ok'] ?? false), (string) ($retry['error'] ?? ''));
        $this->assertSame('ACTIVE', $this->campaignRow($campaignId)->status);
        $this->assertSame('90000', $this->storedSalePrice($productId));
        $applied = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . OSH_Plugin::table('price_history') . " WHERE rule_id = %d AND batch_id LIKE %s AND status = 'applied'",
            $campaignId,
            $wpdb->esc_like('cmp_') . '%'
        ));
        $this->assertSame(1, $applied);
        $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . OSH_Plugin::table('price_history') . " WHERE rule_id = %d AND batch_id LIKE %s",
            $campaignId,
            $wpdb->esc_like('cmp_') . '%'
        )));

        $again = OSH_Campaigns::apply($campaignId);
        $this->assertTrue((bool) ($again['ok'] ?? false));
        $this->assertTrue((bool) ($again['already_applied'] ?? false));
        $this->assertSame('90000', $this->storedSalePrice($productId));
        $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . OSH_Plugin::table('price_history') . " WHERE rule_id = %d AND batch_id LIKE %s",
            $campaignId,
            $wpdb->esc_like('cmp_') . '%'
        )));

        $end = OSH_Campaigns::end($campaignId, 'COMPLETED');
        $this->assertTrue((bool) ($end['ok'] ?? false), (string) ($end['error'] ?? ''));
        $this->assertSame('', $this->storedSalePrice($productId));
        $this->assertSame('COMPLETED', $this->campaignRow($campaignId)->status);
    }

    public function test_variable_product_campaign_applies_and_restores_variation_sale_prices(): void
    {
        [$parentId, $variationIds] = $this->makeVariableWithVariations();
        $this->assertCount(2, $variationIds);
        $name = 'OSH Variation Campaign ' . wp_generate_password(4, false);
        $save = $this->saveCampaign($this->campaignPayload(time() - 60, time() + 3600, [
            'name' => $name,
            'products' => [$parentId],
            'channels' => ['woocommerce'],
            'type' => 'percent',
            'amount' => '10',
        ]));
        $this->assertSame('success', $save['type'], $save['notice']);
        $campaignId = $this->rememberCampaign($this->latestCampaignId($name));
        $preview = OSH_Campaigns::preview($this->campaignRow($campaignId), 20);
        $previewKeys = array_column($preview, 'label');
        $this->assertCount(2, $previewKeys, 'variable product preview lists variations');

        $apply = OSH_Campaigns::apply($campaignId);
        $this->assertTrue((bool) ($apply['ok'] ?? false), (string) ($apply['error'] ?? ''));
        $this->assertSame('ACTIVE', $this->campaignRow($campaignId)->status);
        foreach ($variationIds as $variationId) {
            $variation = wc_get_product($variationId);
            $expected = OSH_Campaigns::price((float) $variation->get_regular_price(), 'percent', 10, 1000);
            $this->assertEqualsWithDelta($expected, (float) $variation->get_sale_price(), 0.01);
            $this->assertEqualsWithDelta($expected, (float) $this->storedSalePrice($variationId), 0.01);
        }

        $end = OSH_Campaigns::end($campaignId, 'COMPLETED');
        $this->assertTrue((bool) ($end['ok'] ?? false), (string) ($end['error'] ?? ''));
        foreach ($variationIds as $variationId) {
            $this->assertSame('', $this->storedSalePrice($variationId));
            $this->assertSame('', (string) wc_get_product($variationId)->get_meta('_osh_campaign_id'));
        }
    }

    public function test_fixed_discount_preview_token_freshness_and_stale_campaign_preview_is_rejected(): void
    {
        global $wpdb;
        $cat = $this->makeTerm('OSH Fixed Cat');
        $productId = $this->makeProductWithPrice(200000, $cat);
        $name = 'OSH Fixed Campaign ' . wp_generate_password(4, false);
        $save = $this->saveCampaign($this->campaignPayload(time() + 3600, time() + 7200, [
            'name' => $name,
            'categories' => [$cat],
            'channels' => ['woocommerce'],
            'type' => 'fixed',
            'amount' => '25000',
            'round_to' => '1',
            'phase' => 'preview',
        ]));
        $this->assertSame('success', $save['type'], $save['notice']);
        $this->assertSame(0, $this->latestCampaignId($name), 'preview must not create a campaign row');
        $preview = get_transient('osh_campaign_preview_' . get_current_user_id());
        $this->assertIsArray($preview);
        $this->assertNotEmpty($preview['token'] ?? '');
        $this->assertTrue(!empty($preview['in_memory']));
        $this->assertCount(1, $preview['rows']);
        $row = $preview['rows'][0];
        $this->assertEqualsWithDelta(200000.0, (float) $row['base'], 0.01);
        $this->assertEqualsWithDelta(175000.0, (float) $row['new'], 0.01);
        $this->assertEqualsWithDelta(-12.5, (float) $row['delta'], 0.01);
        $this->assertSame('', $row['skip']);

        // Changing the stored preview data without a matching fingerprint is rejected on confirm.
        $tampered = $preview;
        $tampered['data']['amount'] = '30000';
        set_transient('osh_campaign_preview_' . get_current_user_id(), $tampered, 10 * MINUTE_IN_SECONDS);
        $stale = $this->post([OSH_Plugin::class, 'applyCampaignHandler'], [
            'osh_nonce' => wp_create_nonce('osh_apply_campaign'),
            'action' => 'osh_apply_campaign',
            'campaign_id' => '0',
            'from_preview' => '1',
            'preview_token' => (string) $preview['token'],
        ]);
        $this->assertSame('error', $stale['type']);
        $this->assertStringContainsString('کهنه', $stale['notice']);
        $this->assertSame(0, $this->latestCampaignId($name));
        $this->assertSame('', $this->storedSalePrice($productId));

        // A fresh preview with the new amount persists the campaign as SCHEDULED (future start).
        $fresh = $this->saveCampaign($this->campaignPayload(time() + 3600, time() + 7200, [
            'name' => $name,
            'categories' => [$cat],
            'channels' => ['woocommerce'],
            'type' => 'fixed',
            'amount' => '30000',
            'round_to' => '1',
            'phase' => 'preview',
        ]));
        $this->assertSame('success', $fresh['type'], $fresh['notice']);
        $freshPreview = get_transient('osh_campaign_preview_' . get_current_user_id());
        $this->assertEqualsWithDelta(170000.0, (float) $freshPreview['rows'][0]['new'], 0.01);
        $applied = $this->post([OSH_Plugin::class, 'applyCampaignHandler'], [
            'osh_nonce' => wp_create_nonce('osh_apply_campaign'),
            'action' => 'osh_apply_campaign',
            'campaign_id' => '0',
            'from_preview' => '1',
            'preview_token' => (string) $freshPreview['token'],
        ]);
        $this->assertSame('success', $applied['type'], $applied['notice']);
        $campaignId = $this->rememberCampaign($this->latestCampaignId($name));
        $this->assertGreaterThan(0, $campaignId);
        $this->assertSame('SCHEDULED', $this->campaignRow($campaignId)->status);
        $this->assertSame('', $this->storedSalePrice($productId));
        $this->assertFalse(get_transient('osh_campaign_preview_' . get_current_user_id()));
    }

    public function test_duplicate_catchup_cron_does_not_double_discount_and_page_renders_jalali_controls(): void
    {
        global $wpdb;
        $cat = $this->makeTerm('OSH Cron Cat');
        $productId = $this->makeProductWithPrice(100000, $cat);
        $name = 'OSH Cron Campaign ' . wp_generate_password(4, false);
        $save = $this->saveCampaign($this->campaignPayload(time() - 60, time() + 3600, [
            'name' => $name,
            'products' => [$productId],
            'channels' => ['woocommerce'],
        ]));
        $this->assertSame('success', $save['type'], $save['notice']);
        $campaignId = $this->rememberCampaign($this->latestCampaignId($name));
        $this->assertSame('SCHEDULED', $this->campaignRow($campaignId)->status);
        OSH_Campaigns::flushTargetCache();
        OSH_Plugin::catchUpCampaigns();
        $this->assertSame('ACTIVE', $this->campaignRow($campaignId)->status);
        $this->assertSame('90000', $this->storedSalePrice($productId));
        // Second cron pass and direct re-apply must be idempotent.
        OSH_Plugin::catchUpCampaigns();
        $again = OSH_Campaigns::apply($campaignId);
        $this->assertTrue((bool) ($again['already_applied'] ?? false));
        $this->assertSame('90000', $this->storedSalePrice($productId));
        $journal = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . OSH_Plugin::table('price_history') . " WHERE rule_id = %d AND batch_id LIKE %s",
            $campaignId,
            $wpdb->esc_like('cmp_') . '%'
        ));
        $this->assertSame(1, $journal);

        // Campaign page shows Jalali date/time inputs preselected from the stored wall time.
        $row = $this->campaignRow($campaignId);
        $row = clone $row;
        $row->status = 'FAILED';
        $wpdb->update(OSH_Plugin::table('campaigns'), ['status' => 'FAILED'], ['id' => $campaignId]);
        $row = $this->campaignRow($campaignId);
        $parts = OSH_Utils::mysqlToJalaliParts((string) $row->start_at);
        $expectedDate = sprintf('%04d/%02d/%02d', $parts['jy'], $parts['jm'], $parts['jd']);
        $oldGet = $_GET;
        $_GET = ['page' => 'osh-campaigns', 'campaign_id' => (string) $campaignId];
        try {
            ob_start();
            OSH_Plugin::pageCampaigns();
            $html = (string) ob_get_clean();
        } finally {
            $_GET = $oldGet;
        }
        $this->assertStringContainsString('name="start_jdate"', $html);
        $this->assertStringContainsString('name="end_jdate"', $html);
        $this->assertStringContainsString('name="start_hour"', $html);
        $this->assertStringContainsString('name="start_minute"', $html);
        $this->assertStringContainsString('name="end_hour"', $html);
        $this->assertStringContainsString('name="end_minute"', $html);
        $this->assertStringContainsString('value="' . $expectedDate . '"', $html);
        $this->assertStringContainsString('name="categories[]" multiple', $html);
        $this->assertStringContainsString('name="categories_provided" value="1"', $html);
        $this->assertStringContainsString('ناموفق (قابل تلاش مجدد)', $html);
        $this->assertStringNotContainsString('Fatal error', $html);
    }

    public function test_normal_save_clears_preview_and_changed_campaign_hides_stale_preview(): void
    {
        global $wpdb;
        $cat = $this->makeTerm('OSH Preview Hide Cat');
        $productId = $this->makeProductWithPrice(100000, $cat);
        $name = 'OSH Preview Hide ' . wp_generate_password(4, false);
        $payload = $this->campaignPayload(time() + 3600, time() + 7200, [
            'name' => $name,
            'products' => [$productId],
            'channels' => ['woocommerce'],
            'phase' => 'preview',
        ]);
        $preview = $this->saveCampaign($payload);
        $this->assertSame('success', $preview['type'], $preview['notice']);
        $this->assertSame(0, $this->latestCampaignId($name), 'preview must not create a campaign row');
        $this->assertIsArray(get_transient('osh_campaign_preview_' . get_current_user_id()));

        // Saving the campaign normally creates it and drops the old preview so it can never be applied later.
        $normal = $this->saveCampaign(array_merge($payload, ['phase' => 'save']));
        $this->assertSame('success', $normal['type'], $normal['notice']);
        $this->assertFalse(get_transient('osh_campaign_preview_' . get_current_user_id()));
        $campaignId = $this->rememberCampaign($this->latestCampaignId($name));
        $this->assertGreaterThan(0, $campaignId);

        // A preview for an existing campaign whose campaign changed in the meantime is not rendered at all.
        $fresh = $this->saveCampaign(array_merge($payload, ['campaign_id' => (string) $campaignId, 'phase' => 'preview']));
        $this->assertSame('success', $fresh['type'], $fresh['notice']);
        $this->assertIsArray(get_transient('osh_campaign_preview_' . get_current_user_id()));
        $wpdb->update(OSH_Plugin::table('campaigns'), ['amount' => 20], ['id' => $campaignId]);
        $oldGet = $_GET;
        $_GET = ['page' => 'osh-campaigns'];
        try {
            ob_start();
            OSH_Plugin::pageCampaigns();
            $html = (string) ob_get_clean();
        } finally {
            $_GET = $oldGet;
        }
        $this->assertStringNotContainsString('اعمال همین کمپین', $html);
        $this->assertFalse(get_transient('osh_campaign_preview_' . get_current_user_id()));
        $this->assertSame('', $this->storedSalePrice($productId));
    }
}
