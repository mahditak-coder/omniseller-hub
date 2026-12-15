<?php
/** Phase 1: timezone-aware campaign scheduling, edit safety, market idempotency and price precedence. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();

global $wpdb;
$C = OSH_Plugin::table('campaigns');
$CP = OSH_Plugin::table('campaign_products');
$H = OSH_Plugin::table('price_history');
$R = OSH_Plugin::table('price_rules');
$CPR = OSH_Plugin::table('channel_prices');
$M = OSH_Plugin::table('market_rates');
$PM = OSH_Plugin::table('product_market');
$campaignIds = [];
$ruleIds = [];
$productIds = [];
$marketRateIds = [];
$categoryIds = [];
$insertCampaign = function (array $over = []) use ($wpdb, $C, &$campaignIds) {
    $now = current_time('mysql');
    $defaults = [
        'name' => 'OSH Phase1 ' . wp_generate_password(6, false), 'description' => '',
        'start_at' => wp_date('Y-m-d H:i:s', time() - 3600), 'end_at' => wp_date('Y-m-d H:i:s', time() + 7200),
        'type' => 'percent', 'amount' => 10, 'round_to' => 1000, 'channels' => 'telegram',
        'category_id' => 0, 'show_label' => 1, 'show_strikethrough' => 1, 'status' => 'scheduled',
        'created_at' => $now, 'updated_at' => $now,
    ];
    $wpdb->insert($C, array_merge($defaults, $over));
    $id = (int) $wpdb->insert_id;
    $campaignIds[] = $id;
    return $id;
};
try {
    // 1. Scheduling uses the site timezone and schedules both boundaries.
    $id = $insertCampaign();
    OSH_Plugin::rescheduleCampaign($id);
    $campaign = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$C} WHERE id = %d", $id));
    $startAction = as_next_scheduled_action('osh_campaign_start', [$id], 'omniseller-hub');
    $endAction = as_next_scheduled_action('osh_campaign_end', [$id], 'omniseller-hub');
    osh_check('scheduled campaign has a start action', $startAction !== false, $startAction);
    osh_check('scheduled campaign has an end guard', $endAction !== false, $endAction);
    osh_check('end action uses the site timezone', $endAction !== false && abs($endAction - OSH_Utils::toTimestamp($campaign->end_at)) <= 1, [$endAction, OSH_Utils::toTimestamp($campaign->end_at)]);
    OSH_Plugin::rescheduleCampaign($id);
    osh_check('rescheduling is idempotent', as_next_scheduled_action('osh_campaign_end', [$id], 'omniseller-hub') === $endAction);

    OSH_Plugin::campaignStart($id);
    osh_check('starting applies the campaign', OSH_Batches_Status($C, $id) === 'running', OSH_Batches_Status($C, $id));
    osh_check('starting schedules the end', as_next_scheduled_action('osh_campaign_end', [$id], 'omniseller-hub') !== false);
    osh_check('starting removes the start action', as_next_scheduled_action('osh_campaign_start', [$id], 'omniseller-hub') === false);
    OSH_Plugin::campaignEnd($id);
    osh_check('ending removes both actions', as_next_scheduled_action('osh_campaign_end', [$id], 'omniseller-hub') === false && as_next_scheduled_action('osh_campaign_start', [$id], 'omniseller-hub') === false);

    // 1b. Missed cron: an overdue scheduled campaign is caught up and its end is scheduled.
    $missedId = $insertCampaign(['status' => 'scheduled', 'start_at' => wp_date('Y-m-d H:i:s', time() - 7200), 'end_at' => wp_date('Y-m-d H:i:s', time() + 7200)]);
    delete_transient('osh_blocked_campaign_retry');
    wp_set_current_user(1);
    OSH_Plugin::catchUpCampaigns();
    osh_check('missed cron applies the campaign', OSH_Batches_Status($C, $missedId) === 'running', OSH_Batches_Status($C, $missedId));
    osh_check('missed cron schedules the end', as_next_scheduled_action('osh_campaign_end', [$missedId], 'omniseller-hub') !== false);
    OSH_Plugin::campaignEnd($missedId);

    // 1c. Partial failure: one target is skipped (pre-existing sale) while another applies.
    $partialA = osh_make_product(['regular_price' => 100000, 'stock' => 5]);
    $partialB = osh_make_product(['regular_price' => 100000, 'stock' => 5]);
    $partialB->set_sale_price('90000');
    $partialB->save();
    $productIds[] = $partialA->get_id();
    $productIds[] = $partialB->get_id();
    $partialId = $insertCampaign(['status' => 'scheduled', 'channels' => 'woocommerce', 'amount' => 10]);
    $wpdb->insert($CP, ['campaign_id' => $partialId, 'product_id' => $partialA->get_id(), 'variation_id' => 0]);
    $wpdb->insert($CP, ['campaign_id' => $partialId, 'product_id' => $partialB->get_id(), 'variation_id' => 0]);
    OSH_Plugin::campaignStart($partialId);
    $partialRows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE rule_id = %d AND channel_key = 'woocommerce' AND status = 'applied'", $partialId));
    osh_check('partial campaign applies one and skips one', $partialRows === 1 && (string) wc_get_product($partialB->get_id())->get_sale_price() === '90000' && (string) wc_get_product($partialA->get_id())->get_sale_price() !== '', [$partialRows, wc_get_product($partialB->get_id())->get_sale_price()]);
    osh_check('partial campaign still schedules its end', as_next_scheduled_action('osh_campaign_end', [$partialId], 'omniseller-hub') !== false);
    OSH_Plugin::campaignEnd($partialId);
    osh_check('partial campaign end restores applied prices', (string) wc_get_product($partialA->get_id())->get_sale_price() === '', wc_get_product($partialA->get_id())->get_sale_price());

    // 1d. Cancelling a scheduled campaign clears its actions.
    $cancelId = $insertCampaign(['status' => 'scheduled']);
    OSH_Plugin::rescheduleCampaign($cancelId);
    $cancelResult = OSH_Campaigns::end($cancelId, 'cancelled');
    OSH_Plugin::rescheduleCampaign($cancelId);
    osh_check('cancelling clears start and end actions', !empty($cancelResult['ok']) && OSH_Batches_Status($C, $cancelId) === 'cancelled' && as_next_scheduled_action('osh_campaign_start', [$cancelId], 'omniseller-hub') === false && as_next_scheduled_action('osh_campaign_end', [$cancelId], 'omniseller-hub') === false, $cancelResult);

    // 2. Editing a category campaign keeps the category selected.
    $catProduct = osh_make_product(['stock' => 1]);
    $productIds[] = $catProduct->get_id();
    $term = wp_insert_term('OSH Cat ' . wp_generate_password(4, false), 'product_cat');
    $termId = is_wp_error($term) ? 0 : (int) $term['term_id'];
    if ($termId) {
        wp_set_object_terms($catProduct->get_id(), [$termId], 'product_cat');
        $categoryIds[] = $termId;
        $editId = $insertCampaign(['category_id' => $termId, 'status' => 'draft', 'channels' => 'woocommerce']);
        $_GET = ['page' => 'osh-campaigns', 'campaign_id' => $editId];
        ob_start();
        OSH_Plugin::pageCampaigns();
        $html = ob_get_clean();
        osh_check('edit form preselects the campaign category', (bool) preg_match('/value="' . preg_quote((string) $termId, '/') . '"\s+selected=/', $html));
        osh_check('campaign page renders without PHP errors', !str_contains($html, 'Fatal error') && !str_contains($html, 'Warning:') && !str_contains($html, 'Notice:'));
    } else {
        osh_check('edit form preselects the campaign category', false, 'no product category');
    }

    // 3. The same market snapshot is not compounded.
    $product = osh_make_product(['regular_price' => 100000, 'stock' => 5]);
    $productIds[] = $product->get_id();
    $maxRateId = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$M}");
    foreach ([100000, 110000] as $rate) {
        $wpdb->insert($M, ['indicator' => 'usd', 'rate' => $rate, 'unit' => 'toman', 'source' => 'manual', 'fetched_at' => current_time('mysql'), 'entered_by' => 1, 'note' => 'phase1 test']);
        $marketRateIds[] = (int) $wpdb->insert_id;
    }
    $wpdb->replace($PM, ['product_id' => $product->get_id(), 'indicator' => 'usd', 'dependency_percent' => 100, 'updated_at' => current_time('mysql')]);
    $first = OSH_Plugin::applyMarketSuggestion($product->get_id());
    $priceAfterFirst = (float) wc_get_product($product->get_id())->get_regular_price();
    $second = OSH_Plugin::applyMarketSuggestion($product->get_id());
    $priceAfterSecond = (float) wc_get_product($product->get_id())->get_regular_price();
    osh_check('market suggestion applies once', empty($first['noop']) && $priceAfterFirst > 100000, [$first, $priceAfterFirst]);
    osh_check('repeated market suggestion does not compound', !empty($second['noop']) && $priceAfterSecond === $priceAfterFirst, [$second, $priceAfterFirst, $priceAfterSecond]);
    $manual = wc_get_product($product->get_id());
    $manual->set_regular_price('120000');
    $manual->save();
    $third = OSH_Plugin::applyMarketSuggestion($product->get_id());
    osh_check('a manual price change allows a fresh application', empty($third['noop']) && (float) wc_get_product($product->get_id())->get_regular_price() > 120000, $third);

    // 4. A running campaign owns its channel price; the rule must not overwrite it.
    $campProduct = osh_make_product(['regular_price' => 100000, 'stock' => 5]);
    $productIds[] = $campProduct->get_id();
    $campId = $insertCampaign(['status' => 'running', 'channels' => 'telegram', 'name' => 'OSH Owner ' . wp_generate_password(6, false)]);
    $wpdb->insert($CP, ['campaign_id' => $campId, 'product_id' => $campProduct->get_id(), 'variation_id' => 0]);
    $wpdb->replace($CPR, ['product_id' => $campProduct->get_id(), 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 90000, 'rule_id' => $campId, 'owner_type' => 'campaign', 'owner_id' => $campId, 'updated_at' => current_time('mysql')]);
    $wpdb->insert($H, ['batch_id' => 'cmp_test_' . wp_generate_password(5, false), 'created_at' => current_time('mysql'), 'user_id' => 1, 'channel_key' => 'telegram', 'rule_id' => $campId, 'product_id' => $campProduct->get_id(), 'variation_id' => 0, 'old_price' => 100000, 'new_price' => 90000, 'status' => 'applied']);
    $wpdb->insert($R, ['channel_key' => 'telegram', 'category_id' => 0, 'product_id' => $campProduct->get_id(), 'priority' => 10, 'mode' => 'percent', 'amount' => 20, 'round_to' => 1000, 'active' => 1, 'created_at' => current_time('mysql')]);
    $ruleId = (int) $wpdb->insert_id;
    $ruleIds[] = $ruleId;
    $preview = OSH_Plugin::applyChannelRules(true);
    $target = null;
    foreach ($preview['rows'] as $previewRow) {
        if ($previewRow['label'] === $campProduct->get_name() && $previewRow['channel'] === 'telegram') {
            $target = $previewRow;
            break;
        }
    }
    osh_check('campaign ownership is detected in preview', $target && str_contains((string) $target['skip'], 'کمپین'), $target);
    $wpdb->update($C, ['status' => 'ended'], ['id' => $campId]);
    $wpdb->update($H, ['status' => 'undone'], ['rule_id' => $campId, 'channel_key' => 'telegram']);
    $preview2 = OSH_Plugin::applyChannelRules(true);
    $target2 = null;
    foreach ($preview2['rows'] as $previewRow) {
        if ($previewRow['label'] === $campProduct->get_name() && $previewRow['channel'] === 'telegram') {
            $target2 = $previewRow;
            break;
        }
    }
    osh_check('rule applies after the campaign ends', $target2 && $target2['skip'] === '' && (int) $target2['rule'] === $ruleId, $target2);
} finally {
    foreach ($campaignIds as $cid) {
        as_unschedule_all_actions('osh_campaign_start', [$cid], 'omniseller-hub');
        as_unschedule_all_actions('osh_campaign_end', [$cid], 'omniseller-hub');
        $wpdb->delete($H, ['rule_id' => $cid]);
        $wpdb->delete($CP, ['campaign_id' => $cid]);
        $wpdb->delete($C, ['id' => $cid]);
    }
    foreach ($ruleIds as $rid) {
        $wpdb->delete($R, ['id' => $rid]);
    }
    foreach ($marketRateIds as $rateId) {
        $wpdb->delete($M, ['id' => $rateId]);
    }
    foreach ($categoryIds as $categoryId) {
        wp_delete_term($categoryId, 'product_cat');
    }
    foreach ($productIds as $productId) {
        $wpdb->delete($H, ['product_id' => $productId, 'channel_key' => 'market']);
        $wpdb->delete($PM, ['product_id' => $productId]);
        $wpdb->delete($CPR, ['product_id' => $productId]);
        $p = wc_get_product($productId);
        if ($p) {
            $p->delete(true);
        }
    }
    $_GET = [];
    delete_transient('osh_blocked_campaign_retry');
}
function OSH_Batches_Status(string $table, int $id): string
{
    global $wpdb;
    return (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$table} WHERE id = %d", $id));
}
osh_summary();
