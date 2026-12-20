<?php
/** RC remediation P0: campaign serialization/journal recovery, lifecycle guards, expiry and delete safety. */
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

$make = function (string $name) use (&$productIds, &$campaignIds, $wpdb, $C, $CPD, $CP, $suffix): array {
    $product = osh_make_product(['name' => 'OSHR ' . $name . ' ' . $suffix, 'regular_price' => 100000, 'stock' => 5]);
    $pid = $product->get_id();
    $productIds[] = $pid;
    $wpdb->replace($CP, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 100000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    $now = current_time('mysql');
    $wpdb->insert($C, [
        'name' => 'OSHR Campaign ' . $name . ' ' . $suffix,
        'description' => '',
        'start_at' => wp_date('Y-m-d H:i:s', time() - 3600),
        'end_at' => wp_date('Y-m-d H:i:s', time() + 3600),
        'type' => 'percent',
        'amount' => 10,
        'round_to' => 1000,
        'channels' => 'telegram',
        'category_id' => 0,
        'show_label' => 1,
        'show_strikethrough' => 1,
        'status' => 'scheduled',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $cid = (int) $wpdb->insert_id;
    $campaignIds[] = $cid;
    $wpdb->insert($CPD, ['campaign_id' => $cid, 'product_id' => $pid, 'variation_id' => 0]);
    OSH_Campaigns::setOwnershipPolicy($cid, 'overwrite');
    return [$cid, $pid];
};
$makeCampaign = function (array $over = []) use ($wpdb, $C, &$campaignIds): int {
    $now = current_time('mysql');
    $wpdb->insert($C, array_merge([
        'name' => 'OSHR Extra ' . wp_generate_password(5, false),
        'description' => '',
        'start_at' => wp_date('Y-m-d H:i:s', time() - 3600),
        'end_at' => wp_date('Y-m-d H:i:s', time() + 3600),
        'type' => 'percent',
        'amount' => 10,
        'round_to' => 1000,
        'channels' => 'telegram',
        'category_id' => 0,
        'show_label' => 1,
        'show_strikethrough' => 1,
        'status' => 'scheduled',
        'created_at' => $now,
        'updated_at' => $now,
    ], $over));
    $id = (int) $wpdb->insert_id;
    $campaignIds[] = $id;
    OSH_Campaigns::setOwnershipPolicy($id, 'overwrite');
    return $id;
};
try {
    // 1. Apply fault injection leaves a resumable journal, not compounded partial discounts.
    [$campA, $prodA] = $make('ApplyA');
    [$campB, $prodB] = $make('ApplyB');
    // Disable the first helper campaign and put both products in one campaign to inject a mid-run failure.
    OSH_Campaigns::end($campA, 'cancelled');
    $wpdb->delete($CPD, ['campaign_id' => $campB]);
    $wpdb->insert($CPD, ['campaign_id' => $campB, 'product_id' => $prodB, 'variation_id' => 0]);
    $wpdb->insert($CPD, ['campaign_id' => $campB, 'product_id' => $prodA, 'variation_id' => 0]);
    $calls = 0;
    $fault = static function () use (&$calls) {
        $calls++;
        if ($calls === 2) {
            throw new RuntimeException('injected apply failure');
        }
    };
    add_action('osh_campaign_apply_item', $fault, 10, 5);
    $failed = OSH_Campaigns::apply($campB);
    remove_action('osh_campaign_apply_item', $fault, 10);
    $campRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$C} WHERE id = %d", $campB));
    $firstPrice = (float) $wpdb->get_var($wpdb->prepare("SELECT price FROM {$CP} WHERE product_id = %d AND channel_key = 'telegram'", $prodB));
    $secondPrice = (float) $wpdb->get_var($wpdb->prepare("SELECT price FROM {$CP} WHERE product_id = %d AND channel_key = 'telegram'", $prodA));
    $pending = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE rule_id = %d AND status = 'pending'", $campB));
    $appliedHist = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE rule_id = %d AND status = 'applied'", $campB));
    osh_check('apply fault stops within the locked run and keeps a pending journal row', empty($failed['ok']) && !empty($failed['resumable']) && $calls === 2 && $pending === 1 && $appliedHist === 1, [$failed, $pending, $appliedHist]);
    $partialPrices = [$firstPrice, $secondPrice];
    sort($partialPrices);
    osh_check('apply fault marks campaign blocked with exactly one target discounted and one untouched', $campRow && $campRow->status === 'FAILED' && $partialPrices === [90000.0, 100000.0], [$campRow->status ?? null, $firstPrice, $secondPrice]);

    $resumed = OSH_Campaigns::apply($campB);
    $campRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$C} WHERE id = %d", $campB));
    $secondPrice = (float) $wpdb->get_var($wpdb->prepare("SELECT price FROM {$CP} WHERE product_id = %d AND channel_key = 'telegram'", $prodA));
    $totalApplied = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE rule_id = %d AND status = 'applied'", $campB));
    $firstPriceAfter = (float) $wpdb->get_var($wpdb->prepare("SELECT price FROM {$CP} WHERE product_id = %d AND channel_key = 'telegram'", $prodB));
    osh_check('retry resumes pending target without re-discounting the applied target', !empty($resumed['ok']) && $campRow->status === 'ACTIVE' && abs($firstPriceAfter - 90000) < 0.01 && abs($secondPrice - 90000) < 0.01 && $totalApplied === 2, [$resumed, $campRow->status ?? null, $firstPriceAfter, $secondPrice, $totalApplied]);

    $again = OSH_Campaigns::apply($campB);
    $totalRows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE rule_id = %d", $campB));
    $priceAgain = (float) $wpdb->get_var($wpdb->prepare("SELECT price FROM {$CP} WHERE product_id = %d AND channel_key = 'telegram'", $prodA));
    osh_check('re-applying an already running campaign is idempotent', !empty($again['ok']) && !empty($again['already_applied']) && $totalRows === 2 && abs($priceAgain - 90000) < 0.01, [$again, $totalRows, $priceAgain]);

    $oldPrices = $wpdb->get_col($wpdb->prepare("SELECT old_price FROM {$H} WHERE rule_id = %d", $campB));
    osh_check('campaign apply journal records previous manual price snapshot', count(array_filter($oldPrices, fn ($p) => abs((float) $p - 100000) < 0.01)) === 2, $oldPrices);

    // 2. End fault injection is resumable and leaves no ending journal row.
    $endCalls = 0;
    $endFault = static function () use (&$endCalls) {
        $endCalls++;
        if ($endCalls === 2) {
            throw new RuntimeException('injected end failure');
        }
    };
    add_action('osh_campaign_end_item', $endFault, 10, 2);
    $endFailed = OSH_Campaigns::end($campB);
    remove_action('osh_campaign_end_item', $endFault, 10);
    $ending = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE rule_id = %d AND status IN ('applied','pending','ending')", $campB));
    $stillRunning = (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$C} WHERE id = %d", $campB));
    osh_check('end fault keeps campaign resumable with explicit unfinished journal', empty($endFailed['ok']) && $endCalls === 2 && $ending === 1 && $stillRunning === 'ACTIVE', [$endFailed, $endCalls, $ending, $stillRunning]);
    $endRetry = OSH_Campaigns::end($campB, 'ended');
    $restoredPrices = [];
    foreach ([$prodA, $prodB] as $pid) {
        $row = OSH_Plugin::channelPriceRow($pid, 'telegram');
        $restoredPrices[] = [$row ? (float) $row->price : 0.0, $row->owner_type ?? ''];
    }
    $openLeft = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE rule_id = %d AND status IN ('applied','pending','ending')", $campB));
    $endedStatus = (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$C} WHERE id = %d", $campB));
    osh_check('end retry restores all campaign prices and clears journal', !empty($endRetry['ok']) && $endedStatus === 'COMPLETED' && $openLeft === 0 && $restoredPrices === [[100000.0, 'manual'], [100000.0, 'manual']], [$endRetry, $endedStatus, $openLeft, $restoredPrices]);

    // Fresh apply over a manual/rule row records the explicit ownership override in audit.
    $wpdb->update($C, ['status' => 'scheduled'], ['id' => $campA]);
    $fresh = OSH_Campaigns::apply($campA);
    $overrideAudit = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'campaign_applied' AND object_id = %d ORDER BY id DESC LIMIT 1", $campA));
    $overrideDetails = $overrideAudit ? (json_decode((string) $overrideAudit->details, true) ?: []) : [];
    osh_check('fresh campaign apply audit records explicit owner override', !empty($fresh['ok']) && !empty($overrideDetails['owner_overrides']), [$fresh, $overrideDetails]);
    OSH_Campaigns::end($campA);

    // 3. Expired scheduled campaigns are auto-closed by the server cron callback without an admin user.
    [$expiredId, $expiredProd] = $make('Expired');
    $wpdb->update($C, [
        'start_at' => wp_date('Y-m-d H:i:s', time() - 7200),
        'end_at' => wp_date('Y-m-d H:i:s', time() - 3600),
    ], ['id' => $expiredId]);
    OSH_Plugin::ensureCatchupSchedule();
    $cronScheduled = as_next_scheduled_action('osh_campaign_catchup', [], 'omniseller-hub');
    wp_set_current_user(0);
    delete_transient('osh_blocked_campaign_retry');
    OSH_Plugin::campaignCron();
    wp_set_current_user(1);
    $expiredRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$C} WHERE id = %d", $expiredId));
    $expiredPrice = (float) $wpdb->get_var($wpdb->prepare("SELECT price FROM {$CP} WHERE product_id = %d AND channel_key = 'telegram'", $expiredProd));
    $expiredAudit = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'campaign_ended' AND object_id = %d ORDER BY id DESC LIMIT 1", $expiredId));
    $expiredDetails = $expiredAudit ? (json_decode((string) $expiredAudit->details, true) ?: []) : [];
    osh_check('campaign catch-up is scheduled on Action Scheduler', $cronScheduled !== false, $cronScheduled);
    osh_check('server cron auto-closes an expired scheduled campaign without admin', $expiredRow && $expiredRow->status === 'COMPLETED' && !empty($expiredDetails['expired']) && abs($expiredPrice - 100000) < 0.01, [$expiredRow->status ?? null, $expiredDetails, $expiredPrice]);

    // 4. Delayed start after explicit cancellation must not apply prices.
    [$lateStartId, $lateStartProd] = $make('LateStart');
    $cancel = OSH_Campaigns::end($lateStartId, 'cancelled');
    OSH_Plugin::campaignStart($lateStartId);
    $lateStartRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$C} WHERE id = %d", $lateStartId));
    $lateStartPrice = (float) $wpdb->get_var($wpdb->prepare("SELECT price FROM {$CP} WHERE product_id = %d AND channel_key = 'telegram'", $lateStartProd));
    $lateStartHist = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE rule_id = %d AND status IN ('applied','pending','ending')", $lateStartId));
    osh_check('delayed start callback ignores a cancelled campaign', !empty($cancel['ok']) && $lateStartRow->status === 'CANCELLED' && $lateStartHist === 0 && abs($lateStartPrice - 100000) < 0.01, [$lateStartRow->status ?? null, $lateStartHist, $lateStartPrice]);

    // 5. Delayed end callback must not overwrite explicit cancellation.
    [$lateEndId, $lateEndProd] = $make('LateEnd');
    $appliedLate = OSH_Campaigns::apply($lateEndId);
    $cancelledLate = OSH_Campaigns::end($lateEndId, 'cancelled');
    OSH_Plugin::campaignEnd($lateEndId);
    $lateEndRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$C} WHERE id = %d", $lateEndId));
    $ignoredAudit = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'campaign_end_ignored' AND object_id = %d ORDER BY id DESC LIMIT 1", $lateEndId));
    $lateEndPrice = (float) $wpdb->get_var($wpdb->prepare("SELECT price FROM {$CP} WHERE product_id = %d AND channel_key = 'telegram'", $lateEndProd));
    osh_check('delayed end callback preserves explicit cancellation', !empty($appliedLate['ok']) && !empty($cancelledLate['ok']) && $lateEndRow->status === 'CANCELLED' && $ignoredAudit && abs($lateEndPrice - 100000) < 0.01, [$lateEndRow->status ?? null, $ignoredAudit ? 'audit' : 'no audit', $lateEndPrice]);

    // 6. Delete safety: applied/owned state blocks deletion; unapplied draft can be deleted.
    [$delId, $delProd] = $make('Delete');
    $delApplied = OSH_Campaigns::apply($delId);
    $wpdb->update($C, ['status' => 'blocked'], ['id' => $delId]);
    $delCheck = OSH_Campaigns::canDelete($delId);
    $draftId = $makeCampaign(['status' => 'draft', 'name' => 'OSHR Draft ' . $suffix]);
    $draftCheck = OSH_Campaigns::canDelete($draftId);
    osh_check('campaign with applied history or ownership cannot be deleted before safe end', !empty($delApplied['ok']) && empty($delCheck['ok']) && str_contains($delCheck['reason'], 'تاریخچه'), $delCheck);
    osh_check('unapplied draft campaign can be deleted', !empty($draftCheck['ok']), $draftCheck);
} finally {
    remove_all_actions('osh_campaign_apply_item');
    remove_all_actions('osh_campaign_end_item');
    wp_set_current_user(1);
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
    $wpdb->query($wpdb->prepare("DELETE FROM {$A} WHERE id > %d", $maxAuditId));
}
osh_summary();
