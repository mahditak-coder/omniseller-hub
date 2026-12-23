<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use OSH_Automation;
use OSH_Channel_State;
use OSH_Plugin;

/** P0 automation and notifications: safe soft-block/release, cooldown, dedupe and honest delivery state. */
final class AutomationNotificationsTest extends OshIntegrationTestCase
{
    public function test_block_rule_preserves_price_blocks_publication_and_releases_on_recovery(): void
    {
        global $wpdb;
        $rules = OSH_Plugin::table('rules');
        $prices = OSH_Plugin::table('channel_prices');
        $history = OSH_Plugin::table('price_history');
        $states = OSH_Plugin::table('channel_product_state');
        $audit = OSH_Plugin::table('audit');
        $maxAuditId = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$audit}");
        $telegramSnapshot = $this->channelSnapshot('telegram');
        $pausedRules = [];
        $ruleIds = [];
        $termIds = [];
        $productIds = [];
        $suffix = wp_generate_password(6, false);

        try {
            $pausedRules = $wpdb->get_results("SELECT id, active FROM {$rules} WHERE active = 1");
            $wpdb->query("UPDATE {$rules} SET active = 0 WHERE active = 1");
            $this->configureChannel('telegram', '123456:PHPUNITTOKEN', '999', 'inactive');

            $term = wp_insert_term('OSH PHPUnit Block Cat ' . $suffix, 'product_cat');
            $this->assertNotWPError($term);
            $termId = (int) $term['term_id'];
            $termIds[] = $termId;

            $product = $this->makeProduct(['stock' => 2, 'regular_price' => 100000]);
            $productId = $product->get_id();
            $productIds[] = $productId;
            wp_set_object_terms($productId, [$termId], 'product_cat');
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
            $wpdb->insert($rules, [
                'name' => 'OSH PHPUnit Block Rule ' . $suffix,
                'channel_key' => 'telegram',
                'category_id' => $termId,
                'operator' => 'lte',
                'threshold' => 5,
                'action' => 'block_channel',
                'active' => 1,
                'created_at' => current_time('mysql'),
            ]);
            $blockRule = (int) $wpdb->insert_id;
            $ruleIds[] = $blockRule;

            $run = OSH_Automation::run();
            $priceRow = OSH_Plugin::channelPriceRow($productId, 'telegram');
            $blockedState = OSH_Channel_State::get($productId, 0, 'telegram');
            $this->assertSame(1, (int) ($run['blocked'] ?? -1));
            $this->assertNotFalse($priceRow);
            $this->assertEqualsWithDelta(90000.0, (float) $priceRow->price, 0.01);
            $this->assertSame('manual', $priceRow->owner_type);
            $this->assertSame('blocked', $blockedState->state);
            $this->assertStringContainsString('rule:' . $blockRule . '|', (string) $blockedState->error);

            $publishCheck = OSH_Plugin::canPublish($productId, 'telegram');
            $this->assertEmpty($publishCheck['ok'] ?? false);
            $this->assertStringContainsString('مسدود', (string) ($publishCheck['reason'] ?? ''));

            $runAgain = OSH_Automation::run();
            $blockAuditCount = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$audit} WHERE action = 'automation_blocked' AND object_id = %d AND id > %d",
                $productId,
                $maxAuditId
            ));
            $this->assertSame(0, (int) ($runAgain['blocked'] ?? -1));
            $this->assertSame(1, $blockAuditCount);

            $fresh = wc_get_product($productId);
            $fresh->set_stock_quantity(10);
            $fresh->save();
            $runRecovered = OSH_Automation::run();
            $recoveredState = OSH_Channel_State::get($productId, 0, 'telegram');
            $priceAfter = OSH_Plugin::channelPriceRow($productId, 'telegram');
            $publishAgain = OSH_Plugin::canPublish($productId, 'telegram');
            $this->assertSame(1, (int) ($runRecovered['released'] ?? 0));
            $this->assertSame('draft', $recoveredState->state);
            $this->assertEmpty($recoveredState->error);
            $this->assertEqualsWithDelta(90000.0, (float) $priceAfter->price, 0.01);
            $this->assertTrue((bool) ($publishAgain['ok'] ?? false));

            $fresh2 = wc_get_product($productId);
            $fresh2->set_stock_quantity(1);
            $fresh2->save();
            OSH_Automation::run();
            $releasedByRule = OSH_Automation::releaseRule($blockRule, 'telegram');
            $stateAfterRelease = OSH_Channel_State::get($productId, 0, 'telegram');
            $this->assertSame(1, $releasedByRule);
            $this->assertSame('draft', $stateAfterRelease->state);
        } finally {
            remove_all_filters('pre_wp_mail');
            remove_all_filters('osh_notification_email');
            remove_all_filters('osh_notification_cooldown');
            remove_all_filters('osh_notification_backoff');
            remove_all_filters('osh_notification_max_attempts');
            foreach ($pausedRules as $pausedRule) {
                $wpdb->update($rules, ['active' => (int) $pausedRule->active], ['id' => (int) $pausedRule->id]);
            }
            foreach ($ruleIds as $ruleId) {
                $wpdb->delete(OSH_Plugin::table('notifications'), ['rule_id' => $ruleId]);
                $wpdb->delete($rules, ['id' => $ruleId]);
                $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                    '_transient_osh_n_' . $ruleId . '_%',
                    '_transient_timeout_osh_n_' . $ruleId . '_%'
                ));
            }
            foreach (array_unique($productIds) as $productId) {
                $wpdb->delete($states, ['product_id' => $productId]);
                $wpdb->delete($prices, ['product_id' => $productId]);
                $wpdb->delete($history, ['product_id' => $productId]);
                $this->deleteProduct($productId);
            }
            foreach ($termIds as $termId) {
                wp_delete_term($termId, 'product_cat');
            }
            $wpdb->query($wpdb->prepare("DELETE FROM {$audit} WHERE id > %d", $maxAuditId));
            $this->restoreChannel('telegram', $telegramSnapshot);
        }
    }

    public function test_notification_queue_dedupes_cooldown_and_reports_truthful_states(): void
    {
        global $wpdb;
        $rules = OSH_Plugin::table('rules');
        $prices = OSH_Plugin::table('channel_prices');
        $history = OSH_Plugin::table('price_history');
        $states = OSH_Plugin::table('channel_product_state');
        $notifications = OSH_Plugin::table('notifications');
        $audit = OSH_Plugin::table('audit');
        $maxAuditId = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$audit}");
        $telegramSnapshot = $this->channelSnapshot('telegram');
        $pausedRules = [];
        $ruleId = 0;
        $termIds = [];
        $productIds = [];
        $suffix = wp_generate_password(6, false);
        $fakeMail = null;

        try {
            $pausedRules = $wpdb->get_results("SELECT id, active FROM {$rules} WHERE active = 1");
            $wpdb->query("UPDATE {$rules} SET active = 0 WHERE active = 1");
            $this->configureChannel('telegram', '123456:PHPUNITTOKEN', '999', 'inactive');

            $term = wp_insert_term('OSH PHPUnit Notify Cat ' . $suffix, 'product_cat');
            $this->assertNotWPError($term);
            $termId = (int) $term['term_id'];
            $termIds[] = $termId;
            $product = $this->makeProduct(['stock' => 2, 'regular_price' => 100000]);
            $productId = $product->get_id();
            $productIds[] = $productId;
            wp_set_object_terms($productId, [$termId], 'product_cat');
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
            $wpdb->insert($rules, [
                'name' => 'OSH PHPUnit Notify Rule ' . $suffix,
                'channel_key' => 'telegram',
                'category_id' => $termId,
                'operator' => 'lte',
                'threshold' => 5,
                'action' => 'notify',
                'active' => 1,
                'created_at' => current_time('mysql'),
            ]);
            $ruleId = (int) $wpdb->insert_id;
            $this->assertGreaterThan(0, $ruleId);

            $attempts = 0;
            $acceptedFilter = static function ($pre, $atts) use (&$attempts) {
                if ($pre !== null) {
                    return $pre;
                }
                $attempts++;
                return true;
            };
            add_filter('pre_wp_mail', $acceptedFilter, 10, 2);
            $first = OSH_Automation::run();
            $second = OSH_Automation::run();
            $this->assertSame(1, (int) ($first['notifications_accepted'] ?? -1));
            $this->assertSame(1, (int) ($second['notifications_suppressed'] ?? -1));
            $this->assertSame(1, $attempts);

            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$notifications} WHERE rule_id = %d ORDER BY id DESC LIMIT 1",
                $ruleId
            ));
            $this->assertSame('accepted', $row->status);
            $this->assertNull($row->active_dedupe_key);
            $acceptedAudit = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$audit} WHERE action = 'automation_notify' AND object_id = %d AND id > %d ORDER BY id DESC LIMIT 1",
                $productId,
                $maxAuditId
            ));
            $acceptedDetails = json_decode((string) $acceptedAudit->details, true) ?: [];
            $this->assertSame('accepted', $acceptedDetails['status'] ?? null);
            $this->assertTrue((bool) ($acceptedDetails['transport_accepted'] ?? false));
            $this->assertFalse((bool) ($acceptedDetails['delivery_confirmed'] ?? true));
            remove_filter('pre_wp_mail', $acceptedFilter, 10);

            OSH_Automation::clearNotificationCooldown($ruleId, $productId, (string) get_option('admin_email'), 'telegram');
            $failedAttempts = 0;
            $failedFilter = static function ($pre, $atts) use (&$failedAttempts) {
                if ($pre !== null) {
                    return $pre;
                }
                $failedAttempts++;
                return false;
            };
            add_filter('pre_wp_mail', $failedFilter, 10, 2);
            $failedRun = OSH_Automation::run();
            $this->assertSame(1, (int) ($failedRun['notifications_failed'] ?? -1));
            $this->assertSame(0, (int) ($failedRun['notifications_accepted'] ?? -1));
            $this->assertSame(1, $failedAttempts);
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$notifications} WHERE rule_id = %d ORDER BY id DESC LIMIT 1",
                $ruleId
            ));
            $this->assertSame('pending', $row->status);
            $this->assertSame(1, (int) $row->attempts);
            $this->assertNotNull($row->next_attempt_at);
            $this->assertNotEmpty($row->error);
            remove_filter('pre_wp_mail', $failedFilter, 10);

            add_filter('osh_notification_backoff', static fn () => [0]);
            add_filter('osh_notification_max_attempts', static fn () => 2);
            $wpdb->update(
                $notifications,
                ['next_attempt_at' => wp_date('Y-m-d H:i:s', time() - 5)],
                ['id' => (int) $row->id]
            );
            $terminalAttempts = 0;
            $terminalFilter = static function ($pre, $atts) use (&$terminalAttempts) {
                if ($pre !== null) {
                    return $pre;
                }
                $terminalAttempts++;
                return false;
            };
            add_filter('pre_wp_mail', $terminalFilter, 10, 2);
            $drained = OSH_Automation::drainNotificationQueue(20, 15);
            remove_filter('pre_wp_mail', $terminalFilter, 10);
            $terminal = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$notifications} WHERE id = %d", (int) $row->id));
            $this->assertSame(1, (int) ($drained['failed'] ?? -1));
            $this->assertSame(2, (int) $terminal->attempts);
            $this->assertSame('failed', $terminal->status);
            $this->assertNull($terminal->active_dedupe_key);
            $this->assertNotEmpty($terminal->error);
            $this->assertSame(1, $terminalAttempts);

            $again = OSH_Automation::drainNotificationQueue(20, 15);
            $this->assertSame(0, (int) ($again['processed'] ?? -1));
            $this->assertSame(1, $terminalAttempts);
        } finally {
            if ($fakeMail !== null) {
                remove_filter('pre_wp_mail', $fakeMail, 10);
            }
            remove_all_filters('pre_wp_mail');
            remove_all_filters('osh_notification_email');
            remove_all_filters('osh_notification_cooldown');
            remove_all_filters('osh_notification_backoff');
            remove_all_filters('osh_notification_max_attempts');
            foreach ($pausedRules as $pausedRule) {
                $wpdb->update($rules, ['active' => (int) $pausedRule->active], ['id' => (int) $pausedRule->id]);
            }
            if ($ruleId > 0) {
                $wpdb->delete($notifications, ['rule_id' => $ruleId]);
                $wpdb->delete($rules, ['id' => $ruleId]);
                $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                    '_transient_osh_n_' . $ruleId . '_%',
                    '_transient_timeout_osh_n_' . $ruleId . '_%'
                ));
            }
            foreach (array_unique($productIds) as $productId) {
                $wpdb->delete($states, ['product_id' => $productId]);
                $wpdb->delete($prices, ['product_id' => $productId]);
                $wpdb->delete($history, ['product_id' => $productId]);
                $this->deleteProduct($productId);
            }
            foreach ($termIds as $termId) {
                wp_delete_term($termId, 'product_cat');
            }
            $wpdb->query($wpdb->prepare("DELETE FROM {$audit} WHERE id > %d", $maxAuditId));
            $this->restoreChannel('telegram', $telegramSnapshot);
        }
    }

    public function test_low_stock_notification_evaluates_variable_product_variation_stock(): void
    {
        global $wpdb;
        $rules = OSH_Plugin::table('rules');
        $prices = OSH_Plugin::table('channel_prices');
        $history = OSH_Plugin::table('price_history');
        $states = OSH_Plugin::table('channel_product_state');
        $audit = OSH_Plugin::table('audit');
        $maxAuditId = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$audit}");
        $telegramSnapshot = $this->channelSnapshot('telegram');
        $pausedRules = [];
        $ruleId = 0;
        $termId = 0;
        $productId = 0;
        $suffix = wp_generate_password(6, false);
        try {
            $pausedRules = $wpdb->get_results("SELECT id, active FROM {$rules} WHERE active = 1");
            $wpdb->query("UPDATE {$rules} SET active = 0 WHERE active = 1");
            $this->configureChannel('telegram', '123456:PHPUNITTOKEN', '999', 'inactive');
            $term = wp_insert_term('OSH PHPUnit Variable Cat ' . $suffix, 'product_cat');
            $this->assertNotWPError($term);
            $termId = (int) $term['term_id'];
            $variable = $this->makeVariableProduct([2, 10]);
            $productId = $variable->get_id();
            wp_set_object_terms($productId, [$termId], 'product_cat');
            $wpdb->insert($rules, [
                'name' => 'OSH PHPUnit Variable Notify ' . $suffix,
                'channel_key' => 'telegram',
                'category_id' => $termId,
                'operator' => 'lte',
                'threshold' => 5,
                'action' => 'notify',
                'active' => 1,
                'created_at' => current_time('mysql'),
            ]);
            $ruleId = (int) $wpdb->insert_id;
            $attempts = 0;
            add_filter('pre_wp_mail', static function ($pre, $atts) use (&$attempts) {
                if ($pre !== null) {
                    return $pre;
                }
                $attempts++;
                return true;
            }, 10, 2);
            $run = OSH_Automation::run();
            $this->assertSame(1, (int) ($run['notifications_accepted'] ?? -1));
            $this->assertSame(1, $attempts);
            $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('notifications') . ' WHERE rule_id = %d ORDER BY id DESC LIMIT 1', $ruleId));
            $this->assertNotNull($row);
            $this->assertSame($productId, (int) $row->product_id);
            $this->assertSame('accepted', $row->status);
        } finally {
            remove_all_filters('pre_wp_mail');
            remove_all_filters('osh_notification_cooldown');
            remove_all_filters('osh_notification_backoff');
            remove_all_filters('osh_notification_max_attempts');
            foreach ($pausedRules as $pausedRule) {
                $wpdb->update($rules, ['active' => (int) $pausedRule->active], ['id' => (int) $pausedRule->id]);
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
            if ($productId > 0) {
                $wpdb->delete($states, ['product_id' => $productId]);
                $wpdb->delete($prices, ['product_id' => $productId]);
                $wpdb->delete($history, ['product_id' => $productId]);
                $this->deleteProduct($productId);
            }
            if ($termId > 0) {
                wp_delete_term($termId, 'product_cat');
            }
            $wpdb->query($wpdb->prepare("DELETE FROM {$audit} WHERE id > %d", $maxAuditId));
            $this->restoreChannel('telegram', $telegramSnapshot);
        }
    }
}
