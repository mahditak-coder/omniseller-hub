<?php
/** RC remediation P1 (CD-02): campaign ownership policy preserves manual/rule channel prices unless explicitly overwritten. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$C = OSH_Plugin::table('campaigns');
$CPD = OSH_Plugin::table('campaign_products');
$H = OSH_Plugin::table('price_history');
$CP = OSH_Plugin::table('channel_prices');
$A = OSH_Plugin::table('audit');
$suffix = wp_generate_password(6, false);
$maxAuditId = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$A}");
$productIds = [];
$campaignIds = [];
$oldPolicies = get_option('osh_campaign_ownership_policies', null);
$oldGet = $_GET;

$makeCampaign = function (int $productId, float $amount = 10) use ($wpdb, $C, $CPD, &$campaignIds, $suffix): int {
    $now = current_time('mysql');
    $wpdb->insert($C, [
        'name' => 'OSHR Owner ' . $suffix . ' ' . wp_generate_password(4, false),
        'description' => '',
        'start_at' => wp_date('Y-m-d H:i:s', time() - 3600),
        'end_at' => wp_date('Y-m-d H:i:s', time() + 3600),
        'type' => 'percent',
        'amount' => $amount,
        'round_to' => 1000,
        'channels' => 'telegram',
        'category_id' => 0,
        'show_label' => 1,
        'show_strikethrough' => 1,
        'status' => 'scheduled',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $id = (int) $wpdb->insert_id;
    $campaignIds[] = $id;
    $wpdb->insert($CPD, ['campaign_id' => $id, 'product_id' => $productId, 'variation_id' => 0]);
    return $id;
};
try {
    // 1. Default policy skips manual/rule-owned channel prices, surfaces it in preview, and records the decision.
    $p1 = osh_make_product(['name' => 'OSHR Owner Manual ' . $suffix, 'regular_price' => 100000, 'stock' => 5]);
    $pid1 = $p1->get_id();
    $productIds[] = $pid1;
    $wpdb->replace($CP, ['product_id' => $pid1, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 100000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    $campManual = $makeCampaign($pid1);
    $campaignRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$C} WHERE id = %d", $campManual));
    $preview = OSH_Campaigns::preview($campaignRow);
    $previewRow = $preview[0] ?? null;
    osh_check('campaign preview surfaces ownership conflict for manual channel price', $previewRow && str_contains((string) ($previewRow['skip'] ?? ''), 'حفظ مالکیت'), $preview);
    $applyManual = OSH_Campaigns::apply($campManual);
    $row1 = OSH_Plugin::channelPriceRow($pid1, 'telegram');
    $hist1 = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$H} WHERE rule_id = %d AND product_id = %d AND channel_key = 'telegram' ORDER BY id DESC LIMIT 1", $campManual, $pid1));
    $audit1 = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'campaign_applied' AND object_id = %d ORDER BY id DESC LIMIT 1", $campManual));
    $auditDetail1 = $audit1 ? (json_decode((string) $audit1->details, true) ?: []) : [];
    osh_check('default campaign policy preserves manual channel price and ownership', !empty($applyManual['ok']) && (int) $applyManual['applied'] === 0 && (int) $applyManual['skipped'] === 1 && $row1 && abs((float) $row1->price - 100000) < 0.01 && $row1->owner_type === 'manual' && (int) $row1->owner_id === 0, [$applyManual, $row1]);
    osh_check('skipped ownership conflict is recorded in audit and never marked applied in history', !empty($auditDetail1['ownership_skips']) && ($auditDetail1['ownership_policy'] ?? '') === 'skip' && (!$hist1 || $hist1->status !== 'applied'), [$auditDetail1, $hist1]);

    // 2. Rule-owned prices are also preserved by default.
    $p2 = osh_make_product(['name' => 'OSHR Owner Rule ' . $suffix, 'regular_price' => 100000, 'stock' => 5]);
    $pid2 = $p2->get_id();
    $productIds[] = $pid2;
    $wpdb->replace($CP, ['product_id' => $pid2, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 88000, 'rule_id' => 42, 'owner_type' => 'rule', 'owner_id' => 42, 'updated_at' => current_time('mysql')]);
    $campRule = $makeCampaign($pid2);
    $applyRule = OSH_Campaigns::apply($campRule);
    $row2 = OSH_Plugin::channelPriceRow($pid2, 'telegram');
    osh_check('default campaign policy preserves rule-owned channel price', !empty($applyRule['ok']) && (int) $applyRule['applied'] === 0 && $row2 && abs((float) $row2->price - 88000) < 0.01 && $row2->owner_type === 'rule' && (int) $row2->owner_id === 42, [$applyRule, $row2]);

    // 3. Explicit per-campaign overwrite policy allows the change, records the override and restores at end.
    $p3 = osh_make_product(['name' => 'OSHR Owner Override ' . $suffix, 'regular_price' => 100000, 'stock' => 5]);
    $pid3 = $p3->get_id();
    $productIds[] = $pid3;
    $wpdb->replace($CP, ['product_id' => $pid3, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 120000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    $campOverwrite = $makeCampaign($pid3);
    OSH_Campaigns::setOwnershipPolicy($campOverwrite, 'overwrite');
    $campaignRow3 = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$C} WHERE id = %d", $campOverwrite));
    $preview3 = OSH_Campaigns::preview($campaignRow3);
    $preview3Row = $preview3[0] ?? null;
    osh_check('explicit overwrite policy clears preview ownership skip', $preview3Row && ($preview3Row['skip'] ?? '') === '', $preview3);
    $applyOverwrite = OSH_Campaigns::apply($campOverwrite);
    $row3 = OSH_Plugin::channelPriceRow($pid3, 'telegram');
    $audit3 = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'campaign_applied' AND object_id = %d ORDER BY id DESC LIMIT 1", $campOverwrite));
    $auditDetail3 = $audit3 ? (json_decode((string) $audit3->details, true) ?: []) : [];
    osh_check('explicit overwrite policy applies campaign and records prior owner override', !empty($applyOverwrite['ok']) && (int) $applyOverwrite['applied'] === 1 && $row3 && abs((float) $row3->price - 108000) < 0.01 && $row3->owner_type === 'campaign' && (int) $row3->owner_id === $campOverwrite && !empty($auditDetail3['owner_overrides']) && ($auditDetail3['ownership_policy'] ?? '') === 'overwrite', [$applyOverwrite, $row3, $auditDetail3]);
    $endOverwrite = OSH_Campaigns::end($campOverwrite);
    $row3After = OSH_Plugin::channelPriceRow($pid3, 'telegram');
    osh_check('campaign end restores the prior manual price after explicit overwrite', !empty($endOverwrite['ok']) && $row3After && abs((float) $row3After->price - 120000) < 0.01 && $row3After->owner_type === 'manual', [$endOverwrite, $row3After]);

    // 4. Admin form exposes the explicit policy and campaign page renders it truthfully.
    $_GET = ['page' => 'osh-campaigns', 'campaign_id' => $campManual];
    ob_start();
    OSH_Plugin::pageCampaigns();
    $html = (string) ob_get_clean();
    osh_check('campaign admin form exposes explicit overwrite checkbox and preservation help', str_contains($html, 'name="overwrite_owned"') && str_contains($html, 'پیش‌فرض: حفظ مالکیت') && str_contains($html, 'مالکیت غیرکمپینی') && !str_contains($html, 'Warning:') && !str_contains($html, 'Fatal error'), mb_substr($html, 0, 240));
    $_GET = [];
} finally {
    $_GET = $oldGet;
    foreach ($productIds as $productId) {
        $wpdb->delete($CP, ['product_id' => $productId]);
        $wpdb->delete($H, ['product_id' => $productId]);
        $product = wc_get_product($productId);
        if ($product) {
            $product->delete(true);
        }
    }
    foreach ($campaignIds as $campaignId) {
        as_unschedule_all_actions('osh_campaign_start', [$campaignId], 'omniseller-hub');
        as_unschedule_all_actions('osh_campaign_end', [$campaignId], 'omniseller-hub');
        $wpdb->delete($H, ['rule_id' => $campaignId]);
        $wpdb->delete($CPD, ['campaign_id' => $campaignId]);
        $wpdb->delete($C, ['id' => $campaignId]);
    }
    if ($oldPolicies === null) {
        delete_option('osh_campaign_ownership_policies');
    } else {
        update_option('osh_campaign_ownership_policies', $oldPolicies, false);
    }
    $wpdb->query($wpdb->prepare("DELETE FROM {$A} WHERE id > %d", $maxAuditId));
}
osh_summary();
