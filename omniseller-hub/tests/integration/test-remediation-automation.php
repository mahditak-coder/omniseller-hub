<?php
/** RC remediation P0/P1: automation soft-block preserves prices, restores on recovery, bounded paging, notification cooldown/counters. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$AR = OSH_Plugin::table('rules');
$CP = OSH_Plugin::table('channel_prices');
$H = OSH_Plugin::table('price_history');
$CS = OSH_Plugin::table('channel_product_state');
$A = OSH_Plugin::table('audit');
$suffix = wp_generate_password(6, false);
$maxAuditId = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$A}");
$productIds = [];
$ruleIds = [];
$termIds = [];
$pausedRules = [];
$telegram = OSH_Plugin::channel('telegram');
$oldSettings = $telegram ? (json_decode((string) $telegram->settings, true) ?: []) : [];
$oldStatus = $telegram->status ?? 'inactive';
OSH_Plugin::updateChannel('telegram', $oldSettings, 'inactive');

try {
    $term = wp_insert_term('OSHR Auto ' . $suffix, 'product_cat');
    $termId = is_wp_error($term) ? 0 : (int) $term['term_id'];
    if ($termId) {
        $termIds[] = $termId;
    }
    $product = osh_make_product(['name' => 'OSHR Auto Product ' . $suffix, 'regular_price' => 100000, 'stock' => 2]);
    $pid = $product->get_id();
    $productIds[] = $pid;
    if ($termId) {
        wp_set_object_terms($pid, [$termId], 'product_cat');
    }
    $wpdb->replace($CP, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 90000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);

    $pausedRules = $wpdb->get_results('SELECT id, active FROM ' . $AR . ' WHERE active = 1');
    $wpdb->query('UPDATE ' . $AR . ' SET active = 0 WHERE active = 1');
    $wpdb->insert($AR, [
        'name' => 'OSHR Block Rule ' . $suffix,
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
    $priceRow = OSH_Plugin::channelPriceRow($pid, 'telegram');
    $blockedState = OSH_Channel_State::get($pid, 0, 'telegram');
    osh_check('block_channel preserves channel price and ownership instead of deleting', $priceRow && abs((float) $priceRow->price - 90000) < 0.01 && $priceRow->owner_type === 'manual' && (int) $priceRow->owner_id === 0, [$priceRow, $run]);
    osh_check('block_channel records an explicit soft-blocked channel state', $blockedState && $blockedState->state === 'blocked' && str_contains((string) $blockedState->error, 'rule:' . $blockRule . '|') && (int) ($run['blocked'] ?? -1) === 1, [$blockedState, $run]);
    $publishCheck = OSH_Plugin::canPublish($pid, 'telegram');
    osh_check('soft-blocked product cannot be published to that channel', empty($publishCheck['ok']) && str_contains((string) $publishCheck['reason'], 'مسدود'), $publishCheck);

    $runAgain = OSH_Automation::run();
    $blockAuditCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$A} WHERE action = 'automation_blocked' AND object_id = %d AND id > %d", $pid, $maxAuditId));
    osh_check('repeated run does not duplicate the block action', (int) ($runAgain['blocked'] ?? -1) === 0 && $blockAuditCount === 1, [$runAgain, $blockAuditCount]);

    // Stock recovery releases the soft block and preserves the price rows.
    $fresh = wc_get_product($pid);
    $fresh->set_stock_quantity(10);
    $fresh->save();
    $runRecovered = OSH_Automation::run();
    $recoveredState = OSH_Channel_State::get($pid, 0, 'telegram');
    $priceAfter = OSH_Plugin::channelPriceRow($pid, 'telegram');
    $publishAgain = OSH_Plugin::canPublish($pid, 'telegram');
    osh_check('stock recovery automatically releases the soft block', (int) ($runRecovered['released'] ?? 0) === 1 && $recoveredState && $recoveredState->state === 'draft' && empty($recoveredState->error), [$runRecovered, $recoveredState]);
    osh_check('unblocking keeps the preserved price row and restores publishability', $priceAfter && abs((float) $priceAfter->price - 90000) < 0.01 && !empty($publishAgain['ok']), [$priceAfter, $publishAgain]);

    // Explicit rule release (used by delete/toggle handlers) clears blocks for that rule.
    $fresh2 = wc_get_product($pid);
    $fresh2->set_stock_quantity(1);
    $fresh2->save();
    OSH_Automation::run();
    $releasedByRule = OSH_Automation::releaseRule($blockRule, 'telegram');
    $stateAfterRelease = OSH_Channel_State::get($pid, 0, 'telegram');
    osh_check('releaseRule clears soft blocks when a rule is disabled or deleted', $releasedByRule === 1 && $stateAfterRelease && $stateAfterRelease->state === 'draft', [$releasedByRule, $stateAfterRelease]);

    // Notification cooldown: accepted alert is sent once, then suppressed; failed attempt remains retryable and is not an action.
    $wpdb->update($AR, ['active' => 0], ['id' => $blockRule]);
    $wpdb->insert($AR, [
        'name' => 'OSHR Notify Rule ' . $suffix,
        'channel_key' => 'telegram',
        'category_id' => $termId,
        'operator' => 'lte',
        'threshold' => 5,
        'action' => 'notify',
        'active' => 1,
        'created_at' => current_time('mysql'),
    ]);
    $notifyRule = (int) $wpdb->insert_id;
    $ruleIds[] = $notifyRule;
    $attempts = 0;
    $acceptedFilter = static function ($pre, $atts) use (&$attempts) {
        if ($pre !== null) {
            return $pre;
        }
        $attempts++;
        return true;
    };
    add_filter('pre_wp_mail', $acceptedFilter, 10, 2);
    $notifyFirst = OSH_Automation::run();
    $notifySecond = OSH_Automation::run();
    osh_check('accepted notification is sent once within cooldown and duplicate is suppressed', (int) ($notifyFirst['notifications_accepted'] ?? -1) === 1 && (int) ($notifySecond['notifications_suppressed'] ?? -1) === 1 && $attempts === 1, [$notifyFirst, $notifySecond, $attempts]);
    remove_filter('pre_wp_mail', $acceptedFilter, 10);

    OSH_Automation::clearNotificationCooldown($notifyRule, $pid);
    $failAttempts = 0;
    $failedFilter = static function ($pre, $atts) use (&$failAttempts) {
        if ($pre !== null) {
            return $pre;
        }
        $failAttempts++;
        return false;
    };
    add_filter('pre_wp_mail', $failedFilter, 10, 2);
    $notifyFailed = OSH_Automation::run();
    remove_filter('pre_wp_mail', $failedFilter, 10);
    osh_check('failed notification is recorded separately and stays retryable', (int) ($notifyFailed['notifications_failed'] ?? -1) === 1 && (int) ($notifyFailed['notifications_accepted'] ?? -1) === 0 && $failAttempts === 1, [$notifyFailed, $failAttempts]);

    $invalidFilter = static function () {
        return 'not-an-email';
    };
    add_filter('osh_notification_email', $invalidFilter, 10, 1);
    $notifyInvalid = OSH_Automation::run();
    remove_filter('osh_notification_email', $invalidFilter, 10);
    $ruleRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$AR} WHERE id = %d", $notifyRule));
    $runAudit = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'automation_run' AND id > %d ORDER BY id DESC LIMIT 1", $maxAuditId));
    $runDetails = $runAudit ? (json_decode((string) $runAudit->details, true) ?: []) : [];
    osh_check('invalid recipient is counted as failure, not as a completed action', (int) ($notifyInvalid['notifications_failed'] ?? -1) === 1 && (int) ($notifyInvalid['actions'] ?? -1) === 0 && isset($runDetails['matched'], $runDetails['actions']), [$notifyInvalid, $runDetails]);

    // Static pagination guards for automation product loads.
    $automationSource = (string) file_get_contents(OSH_DIR . 'includes/class-osh-automation.php');
    osh_check('automation product queries are paginated and never unbounded', str_contains($automationSource, "'paginate' => true") && !preg_match("/'limit'\\s*=>\\s*-1/", $automationSource), 'automation pagination guard');
} finally {
    remove_all_filters('pre_wp_mail');
    remove_all_filters('osh_notification_email');
    foreach ($pausedRules as $pausedRule) {
        $wpdb->update($AR, ['active' => (int) $pausedRule->active], ['id' => (int) $pausedRule->id]);
    }
    if (!empty($notifyRule)) {
        OSH_Automation::clearNotificationCooldown($notifyRule, $pid);
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_osh_n_{$notifyRule}_%' OR option_name LIKE '_transient_timeout_osh_n_{$notifyRule}_%'");
    }
    foreach ($productIds as $productId) {
        $wpdb->delete($CS, ['product_id' => $productId]);
        $wpdb->delete($CP, ['product_id' => $productId]);
        $wpdb->delete($H, ['product_id' => $productId]);
        $product = wc_get_product($productId);
        if ($product) {
            $product->delete(true);
        }
    }
    foreach ($ruleIds as $ruleId) {
        $wpdb->delete($AR, ['id' => $ruleId]);
    }
    foreach ($termIds as $termId) {
        wp_delete_term($termId, 'product_cat');
    }
    $wpdb->query($wpdb->prepare("DELETE FROM {$A} WHERE id > %d", $maxAuditId));
    OSH_Plugin::updateChannel('telegram', $oldSettings, $oldStatus);
}
osh_summary();
