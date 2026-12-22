<?php
/** Phase 6: partial SKU, product workspace, operation visibility and variation campaigns. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$CP = OSH_Plugin::table('channel_prices');
$CS = OSH_Plugin::table('channel_product_state');
$H = OSH_Plugin::table('price_history');
$C = OSH_Plugin::table('campaigns');
$CPD = OSH_Plugin::table('campaign_products');
$J = OSH_Plugin::table('jobs');
$B = OSH_Plugin::table('batches');
$BI = OSH_Plugin::table('batch_items');
$suffix = wp_generate_password(6, false);
$product = osh_make_product(['name' => 'OSH Workspace ' . $suffix, 'stock' => 5]);
$product->set_sku('OSH6-PART-' . $suffix);
$product->save();
$pid = $product->get_id();
$jobId = 0;
$batchId = '';
$campaignIds = [];
try {
    // 1. Partial SKU search stays inside the catalog table.
    $_GET = ['page' => 'osh-pricing', 'catalog_q' => 'PART-' . substr($suffix, 0, 4)];
    ob_start(); OSH_Plugin::pagePricing(); $html = ob_get_clean();
    $start = strpos($html, '<h2>کاتالوگ محصولات</h2>');
    $catalogHtml = $start === false ? '' : substr($html, $start, (strpos($html, '</section>', $start) ?: strlen($html)) - $start);
    osh_check('partial SKU search finds the product', str_contains($catalogHtml, 'OSH Workspace ' . $suffix), $catalogHtml === '' ? 'catalog missing' : 'not found');

    // 2. The product workspace aggregates price, channel state, campaign and operations.
    $wpdb->replace($CP, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 123000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    OSH_Channel_State::record($pid, 0, 'telegram', 'published', ['remote_id' => '777', 'remote_kind' => 'text', 'fingerprint' => OSH_Channel_State::fingerprint(wc_get_product($pid))]);
    $campaignId = osh6_campaign($pid, 'telegram', 'percent', 10, 0, 'OSH6 Campaign ' . $suffix);
    $campaignIds[] = $campaignId;
    $wpdb->update($C, ['status' => 'running'], ['id' => $campaignId]);
    $jobId = OSH_Plugin::enqueue('telegram', 'workspace_test', ['product_id' => $pid]);
    $batchId = OSH_Batches::create('workspace_test', [['product_id' => $pid, 'variation_id' => 0, 'new_price' => 200000]]);
    $_GET = ['page' => 'osh-pricing', 'product_id' => $pid];
    ob_start(); OSH_Plugin::pagePricing(); $workspace = ob_get_clean();
    osh_check('workspace renders without errors', !str_contains($workspace, 'Fatal error') && !str_contains($workspace, 'Warning:') && !str_contains($workspace, 'Notice:'));
    osh_check('workspace shows the product and base price', str_contains($workspace, 'جزئیات محصول: OSH Workspace ' . $suffix));
    $expectedChannelPrice = '123' . wc_get_price_thousand_separator() . '000';
    osh_check('workspace shows channel price and state', str_contains($workspace, $expectedChannelPrice) && str_contains($workspace, 'منتشرشده') && str_contains($workspace, '777'), ['expected_price' => $expectedChannelPrice]);
    osh_check('workspace shows the active campaign', str_contains($workspace, 'OSH6 Campaign ' . $suffix));
    osh_check('workspace shows both operation kinds', str_contains($workspace, 'J#' . $jobId) && str_contains($workspace, 'B#' . $batchId));

    // 3. Variation campaign in a channel discounts the variation channel price.
    $variable = osh_make_variable_product([5, 6]);
    $variations = array_map('intval', $variable->get_children());
    $channelBases = [150000, 180000];
    foreach ($variations as $index => $variationId) {
        $wpdb->replace($CP, ['product_id' => $variable->get_id(), 'variation_id' => $variationId, 'channel_key' => 'telegram', 'price' => $channelBases[$index], 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    }
    $varCampaign = osh6_campaign($variable->get_id(), 'telegram', 'percent', 10);
    $campaignIds[] = $varCampaign;
    $applied = OSH_Campaigns::apply($varCampaign);
    $after = [];
    foreach ($variations as $variationId) {
        $after[] = (float) $wpdb->get_var($wpdb->prepare("SELECT price FROM {$CP} WHERE product_id = %d AND variation_id = %d AND channel_key = 'telegram'", $variable->get_id(), $variationId));
    }
    osh_check('channel campaign discounts each variation channel price', !empty($applied['ok']) && $after === [135000.0, 162000.0], [$applied, $after]);
    OSH_Campaigns::end($varCampaign);
    $restored = [];
    foreach ($variations as $variationId) {
        $restored[] = (float) $wpdb->get_var($wpdb->prepare("SELECT price FROM {$CP} WHERE product_id = %d AND variation_id = %d AND channel_key = 'telegram'", $variable->get_id(), $variationId));
    }
    osh_check('channel campaign restores variation prices', $restored === [150000.0, 180000.0], $restored);

    // 4. WooCommerce variation campaign uses the variation sale price.
    $wooCampaign = osh6_campaign($variable->get_id(), 'woocommerce', 'percent', 10, $variations[0]);
    $campaignIds[] = $wooCampaign;
    $appliedWoo = OSH_Campaigns::apply($wooCampaign);
    $variation = wc_get_product($variations[0]);
    $expectedSale = OSH_Pricing::compute((float) $variation->get_regular_price(), 'percent', -10, 1000);
    osh_check('woo variation campaign sets the variation sale price', !empty($appliedWoo['ok']) && abs((float) $variation->get_sale_price() - $expectedSale) < 0.01, [$appliedWoo, $variation->get_sale_price(), $expectedSale]);
    OSH_Campaigns::end($wooCampaign);
    $variation = wc_get_product($variations[0]);
    osh_check('woo variation campaign restores the sale price', (string) $variation->get_sale_price() === '', $variation->get_sale_price());

    osh_check('operations for a product include jobs and batches', count(OSH_Operations::forProduct($pid)['jobs']) >= 1 && count(OSH_Operations::forProduct($pid)['batches']) >= 1);
    $variable->delete(true);
} finally {
    foreach ($campaignIds as $campaignId) {
        as_unschedule_all_actions('osh_campaign_start', [$campaignId], 'omniseller-hub');
        as_unschedule_all_actions('osh_campaign_end', [$campaignId], 'omniseller-hub');
        $wpdb->delete($H, ['rule_id' => $campaignId]);
        $wpdb->delete($CPD, ['campaign_id' => $campaignId]);
        $wpdb->delete($C, ['id' => $campaignId]);
    }
    if ($jobId) {
        if (function_exists('as_unschedule_action')) as_unschedule_action('osh_process_job', [$jobId], 'omniseller-hub');
        wp_clear_scheduled_hook('osh_process_job', [$jobId]);
        $wpdb->delete($J, ['id' => $jobId]);
    }
    if ($batchId) {
        OSH_Batches::cancel($batchId);
        if (function_exists('as_unschedule_action')) as_unschedule_action('osh_process_batch', [$batchId], 'omniseller-hub');
        $wpdb->delete($BI, ['batch_id' => $batchId]);
        $wpdb->delete($B, ['id' => $batchId]);
    }
    $wpdb->delete($CP, ['product_id' => $pid]);
    $wpdb->delete($CS, ['product_id' => $pid]);
    if (!empty($variable)) {
        $wpdb->delete($CP, ['product_id' => $variable->get_id()]);
    }
    $p = wc_get_product($pid);
    if ($p) $p->delete(true);
    $_GET = [];
}
function osh6_campaign(int $productId, string $channel, string $type, float $amount, int $variationId = 0, string $label = ''): int
{
    global $wpdb;
    $C = OSH_Plugin::table('campaigns');
    $CPD = OSH_Plugin::table('campaign_products');
    $now = current_time('mysql');
    $wpdb->insert($C, ['name' => $label !== '' ? $label : 'OSH6 Campaign ' . wp_generate_password(5, false), 'description' => '', 'start_at' => wp_date('Y-m-d H:i:s', time() - 3600), 'end_at' => wp_date('Y-m-d H:i:s', time() + 3600), 'type' => $type, 'amount' => $amount, 'round_to' => 1000, 'channels' => $channel, 'category_id' => 0, 'show_label' => 1, 'show_strikethrough' => 1, 'status' => 'scheduled', 'created_at' => $now, 'updated_at' => $now]);
    $id = (int) $wpdb->insert_id;
    $wpdb->insert($CPD, ['campaign_id' => $id, 'product_id' => $productId, 'variation_id' => $variationId]);
    OSH_Campaigns::setOwnershipPolicy($id, 'overwrite');
    return $id;
}
osh_summary();
