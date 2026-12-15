<?php
/** Phase 5: catalog filters, bulk selection, variation support, channel set mode, campaign precedence. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$R = OSH_Plugin::table('price_rules');
$CP = OSH_Plugin::table('channel_prices');
$H = OSH_Plugin::table('price_history');
$B = OSH_Plugin::table('batches');
$BI = OSH_Plugin::table('batch_items');
$C = OSH_Plugin::table('campaigns');
$CPD = OSH_Plugin::table('campaign_products');
$suffix = wp_generate_password(6, false);
$catalogSection = function (string $html): string {
    $start = strpos($html, '<h2>کاتالوگ محصولات</h2>');
    if ($start === false) {
        return '';
    }
    $end = strpos($html, '</section>', $start);
    return substr($html, $start, $end === false ? null : $end - $start);
};
$productA = osh_make_product(['name' => 'OSH Catalog Alpha ' . $suffix, 'stock' => 5]);
$productA->set_sku('OSH-SKU-' . $suffix);
$productA->save();
$productB = osh_make_product(['name' => 'OSH Catalog Beta ' . $suffix, 'stock' => 0]);
$productB->set_stock_status('outofstock');
$productB->save();
$term = wp_insert_term('OSH Cat ' . $suffix, 'product_cat');
$termId = is_wp_error($term) ? 0 : (int) $term['term_id'];
if ($termId) {
    wp_set_object_terms($productA->get_id(), [$termId], 'product_cat');
}
$aId = $productA->get_id();
$bId = $productB->get_id();
$oldA = (float) $productA->get_regular_price();
$batchIds = [];
$ruleIds = [];
$campaignIds = [];
try {
    // 1. Catalog search by name, SKU, stock and type.
    $_GET = ['page' => 'osh-pricing', 'catalog_q' => 'Alpha ' . $suffix];
    ob_start(); OSH_Plugin::pagePricing(); $html = ob_get_clean();
    $catalogHtml = $catalogSection($html);
    osh_check('catalog searches by name', str_contains($catalogHtml, 'OSH Catalog Alpha ' . $suffix) && !str_contains($catalogHtml, 'OSH Catalog Beta ' . $suffix));
    $_GET = ['page' => 'osh-pricing', 'catalog_q' => 'OSH-SKU-' . $suffix];
    ob_start(); OSH_Plugin::pagePricing(); $html = ob_get_clean();
    $catalogHtml = $catalogSection($html);
    osh_check('catalog searches by exact SKU', str_contains($catalogHtml, 'OSH Catalog Alpha ' . $suffix) && !str_contains($catalogHtml, 'OSH Catalog Beta ' . $suffix));
    $_GET = ['page' => 'osh-pricing', 'catalog_stock' => 'outofstock'];
    ob_start(); OSH_Plugin::pagePricing(); $html = ob_get_clean();
    $catalogHtml = $catalogSection($html);
    osh_check('catalog filters stock status', str_contains($catalogHtml, 'OSH Catalog Beta ' . $suffix) && !str_contains($catalogHtml, 'OSH Catalog Alpha ' . $suffix));
    $_GET = ['page' => 'osh-pricing', 'catalog_type' => 'variable'];
    ob_start(); OSH_Plugin::pagePricing(); $html = ob_get_clean();
    $catalogHtml = $catalogSection($html);
    osh_check('catalog filters product type', !str_contains($catalogHtml, 'OSH Catalog Alpha ' . $suffix) && !str_contains($catalogHtml, 'OSH Catalog Beta ' . $suffix));
    if ($termId) {
        $_GET = ['page' => 'osh-pricing', 'catalog_cat' => $termId];
        ob_start(); OSH_Plugin::pagePricing(); $html = ob_get_clean();
        $catalogHtml = $catalogSection($html);
        osh_check('catalog filters category', str_contains($catalogHtml, 'OSH Catalog Alpha ' . $suffix) && !str_contains($catalogHtml, 'OSH Catalog Beta ' . $suffix));
    }
    osh_check('catalog renders the bulk selection form', str_contains($html, 'id="osh-bulk-price"'));

    // 2. Bulk selection only targets the selected products.
    $dry = OSH_Plugin::applyPriceBatch(['mode' => 'percent', 'amount' => 10, 'round' => 1000, 'productIds' => [$aId], 'dryRun' => true]);
    $ids = array_unique(array_map(fn ($row) => (int) $row['id'], $dry['rows']));
    osh_check('bulk preview only includes the selection', $dry['rows'] && $ids === [$aId], $ids);
    $apply = OSH_Plugin::applyPriceBatch(['mode' => 'percent', 'amount' => 10, 'round' => 1000, 'productIds' => [$aId], 'dryRun' => false]);
    $batchIds[] = $apply['batchId'];
    $batch = OSH_Batches::get($apply['batchId']);
    $items = OSH_Batches::items($apply['batchId']);
    osh_check('bulk apply queues only the selection', $batch && (int) $batch->total === 1 && (int) $items[0]->product_id === $aId, [$batch->total ?? null, $items]);
    OSH_Batches::process($apply['batchId']);
    osh_check('bulk apply changes the selected price', (float) wc_get_product($aId)->get_regular_price() > $oldA);
    $operations = OSH_Operations::list(['kind' => 'batch', 'correlation' => $batch->correlation_id], 10, 1);
    osh_check('bulk apply is visible in the Operation Center', $operations['total'] === 1 && $operations['rows'][0]->ref === $apply['batchId'], $operations['total']);
    OSH_Plugin::undoPriceBatch($apply['batchId']);
    osh_check('bulk apply can be undone', abs((float) wc_get_product($aId)->get_regular_price() - $oldA) < 0.01);

    // 3. Variable products are expanded into their variations (preview only).
    $variable = osh_make_variable_product([3, 4]);
    $variablePreview = OSH_Plugin::applyPriceBatch(['mode' => 'fixed', 'amount' => 1000, 'round' => 1, 'productIds' => [$variable->get_id()], 'dryRun' => true]);
    $variationIds = array_map(fn ($row) => (int) $row['variation_id'], $variablePreview['rows']);
    sort($variationIds);
    $children = $variable->get_children();
    sort($children);
    osh_check('variable products preview every variation', $variationIds === array_map('intval', $children), [$variationIds, $children]);

    // 4. A direct channel price via the set mode.
    $wpdb->insert($R, ['channel_key' => 'telegram', 'category_id' => 0, 'product_id' => $aId, 'priority' => 100, 'mode' => 'set', 'amount' => 777000, 'round_to' => 1000, 'active' => 1, 'created_at' => current_time('mysql')]);
    $ruleId = (int) $wpdb->insert_id;
    $ruleIds[] = $ruleId;
    $channelPreview = OSH_Plugin::applyChannelRules(true);
    $target = null;
    foreach ($channelPreview['rows'] as $row) {
        if ($row['label'] === wc_get_product($aId)->get_name() && $row['channel'] === 'telegram') {
            $target = $row;
            break;
        }
    }
    osh_check('set mode resolves the direct channel price', $target && abs($target['price'] - 777000) < 0.01, $target);

    // 5. Applying the same rule twice does not compound or duplicate history.
    $applied = OSH_Plugin::applyChannelRules(false);
    $historyAfterFirst = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE product_id = %d AND channel_key = 'telegram' AND rule_id = %d", $aId, $ruleId));
    OSH_Plugin::applyChannelRules(false);
    $historyAfterSecond = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE product_id = %d AND channel_key = 'telegram' AND rule_id = %d", $aId, $ruleId));
    $channelPrice = (float) $wpdb->get_var($wpdb->prepare("SELECT price FROM {$CP} WHERE product_id = %d AND variation_id = 0 AND channel_key = 'telegram'", $aId));
    osh_helper_cleanup_channel($aId, $ruleId, $applied['batchId'] ?? '');
    osh_check('repeated channel rule is idempotent', $historyAfterFirst === 1 && $historyAfterSecond === 1 && abs($channelPrice - 777000) < 0.01, [$historyAfterFirst, $historyAfterSecond, $channelPrice]);

    // 6. A channel campaign discounts the channel price, not the WooCommerce price.
    // Deactivate the rule above so campaign end restores the manual base instead of recalculating the rule.
    $wpdb->update($R, ['active' => 0], ['id' => $ruleId]);
    $wpdb->replace($CP, ['product_id' => $aId, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 120000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    $campaignId = osh_helper_campaign($aId);
    $campaignIds[] = $campaignId;
    $appliedCampaign = OSH_Campaigns::apply($campaignId);
    $campaignPrice = (float) $wpdb->get_var($wpdb->prepare("SELECT price FROM {$CP} WHERE product_id = %d AND variation_id = 0 AND channel_key = 'telegram'", $aId));
    osh_check('campaign uses the channel price as base', !empty($appliedCampaign['ok']) && abs($campaignPrice - 108000) < 0.01, [$appliedCampaign, $campaignPrice]);
    OSH_Campaigns::end($campaignId);
    $restored = (float) $wpdb->get_var($wpdb->prepare("SELECT price FROM {$CP} WHERE product_id = %d AND variation_id = 0 AND channel_key = 'telegram'", $aId));
    osh_check('campaign end restores the channel price', abs($restored - 120000) < 0.01, $restored);
} finally {
    foreach ($campaignIds as $campaignId) {
        as_unschedule_all_actions('osh_campaign_start', [$campaignId], 'omniseller-hub');
        as_unschedule_all_actions('osh_campaign_end', [$campaignId], 'omniseller-hub');
        $wpdb->delete($H, ['rule_id' => $campaignId]);
        $wpdb->delete($CPD, ['campaign_id' => $campaignId]);
        $wpdb->delete($C, ['id' => $campaignId]);
    }
    foreach ($batchIds as $batchId) {
        OSH_Batches::cancel($batchId);
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_batch', [$batchId], 'omniseller-hub');
        }
        $wpdb->delete($H, ['batch_id' => $batchId]);
        $wpdb->delete($BI, ['batch_id' => $batchId]);
        $wpdb->delete($B, ['id' => $batchId]);
    }
    foreach ($ruleIds as $ruleId) {
        $wpdb->delete($R, ['id' => $ruleId]);
    }
    $wpdb->delete($CP, ['product_id' => $aId]);
    if ($termId) {
        wp_delete_term($termId, 'product_cat');
    }
    foreach ([$productA, $productB, $variable ?? null] as $product) {
        if ($product) {
            $product->delete(true);
        }
    }
    $_GET = [];
}
function osh_helper_campaign(int $productId): int
{
    global $wpdb;
    $C = OSH_Plugin::table('campaigns');
    $CPD = OSH_Plugin::table('campaign_products');
    $now = current_time('mysql');
    $wpdb->insert($C, ['name' => 'OSH Campaign ' . wp_generate_password(5, false), 'description' => '', 'start_at' => wp_date('Y-m-d H:i:s', time() - 3600), 'end_at' => wp_date('Y-m-d H:i:s', time() + 3600), 'type' => 'percent', 'amount' => 10, 'round_to' => 1000, 'channels' => 'telegram', 'category_id' => 0, 'show_label' => 1, 'show_strikethrough' => 1, 'status' => 'scheduled', 'created_at' => $now, 'updated_at' => $now]);
    $id = (int) $wpdb->insert_id;
    $wpdb->insert($CPD, ['campaign_id' => $id, 'product_id' => $productId, 'variation_id' => 0]);
    OSH_Campaigns::setOwnershipPolicy($id, 'overwrite');
    return $id;
}
function osh_helper_cleanup_channel(int $productId, int $ruleId, string $batchId): void
{
    global $wpdb;
    $CP = OSH_Plugin::table('channel_prices');
    $H = OSH_Plugin::table('price_history');
    $wpdb->delete($CP, ['product_id' => $productId, 'channel_key' => 'telegram']);
    if ($batchId !== '') {
        $wpdb->delete($H, ['batch_id' => $batchId]);
    }
}
osh_summary();
