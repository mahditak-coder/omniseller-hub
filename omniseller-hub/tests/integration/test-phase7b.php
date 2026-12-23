<?php
/** Phase 7B: canonical WooCommerce sales reports, campaign lifecycle evidence and truthful notification states. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$A = OSH_Plugin::table('audit');
$C = OSH_Plugin::table('campaigns');
$H = OSH_Plugin::table('price_history');
$CP = OSH_Plugin::table('channel_prices');
$AR = OSH_Plugin::table('rules');
$orderIds = [];
$campaignIds = [];
$historyIds = [];
$productIds = [];
$termIds = [];
$autoRuleIds = [];
$pausedRules = [];
$oldTimezone = (string) get_option('timezone_string', '');
$maxAuditId = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$A}");
$suffix = wp_generate_password(6, false);

$makeOrder = function (string $localDateTime, string $status, int $qty, string $currency, int $refundAmount = 0, ?int $productId = null) use (&$orderIds): int {
    $order = wc_create_order(['status' => 'pending']);
    $order->set_currency($currency);
    if ($productId) {
        $order->add_product(wc_get_product($productId), max(1, $qty));
    }
    $order->calculate_totals();
    $order->set_date_created(new WC_DateTime($localDateTime, wp_timezone()));
    $order->save();
    $orderId = $order->get_id();
    $orderIds[] = $orderId;
    if ($status !== 'pending') {
        $order->update_status($status);
    }
    if ($refundAmount > 0) {
        wc_create_refund(['order_id' => $orderId, 'amount' => $refundAmount]);
        if ($status === 'refunded') {
            $order = wc_get_order($orderId);
            if ($order && $order->get_status() !== 'refunded') {
                $order->update_status('refunded');
            }
        }
    }
    return $orderId;
};
$makeCampaign = function (string $name, string $status, array $overrides = []) use ($wpdb, $C, &$campaignIds): int {
    $row = array_merge([
        'name' => $name,
        'description' => '',
        'start_at' => '2026-03-20 10:00:00',
        'end_at' => '2026-03-22 10:00:00',
        'type' => 'percent',
        'amount' => 10,
        'round_to' => 1000,
        'channels' => 'telegram',
        'category_id' => 0,
        'show_label' => 1,
        'show_strikethrough' => 1,
        'status' => $status,
        'created_at' => '2026-03-19 10:00:00',
        'updated_at' => '2026-03-19 10:00:00',
    ], $overrides);
    $wpdb->insert($C, $row);
    $id = (int) $wpdb->insert_id;
    $campaignIds[] = $id;
    return $id;
};
$makeHistory = function (int $campaignId, string $channel, string $status, int $productId) use ($wpdb, $H, $suffix, &$historyIds): int {
    $wpdb->insert($H, [
        'batch_id' => 'cmp_' . $campaignId . '_' . $suffix,
        'created_at' => '2026-03-20 10:00:00',
        'user_id' => 1,
        'channel_key' => $channel,
        'rule_id' => $campaignId,
        'product_id' => $productId,
        'variation_id' => 0,
        'old_price' => 100000,
        'new_price' => 90000,
        'status' => $status,
    ]);
    $id = (int) $wpdb->insert_id;
    $historyIds[] = $id;
    return $id;
};

try {
    // 1. Sales report: site-local boundaries, included/excluded statuses, refunds, currencies and HPOS.
    update_option('timezone_string', 'Asia/Tehran');
    $product = osh_make_product(['name' => 'OSH7B Sales ' . $suffix, 'regular_price' => 100000, 'stock' => 500]);
    $salesProduct = $product->get_id();
    $productIds[] = $salesProduct;

    $orderA = $makeOrder('2026-03-21 00:00:00', 'processing', 3, 'IRR', 0, $salesProduct);
    $orderB = $makeOrder('2026-03-21 23:59:59', 'completed', 4, 'IRR', 100000, $salesProduct);
    $orderH = $makeOrder('2026-03-21 12:00:00', 'refunded', 2, 'IRR', 200000, $salesProduct);
    $makeOrder('2026-03-21 13:00:00', 'processing', 1, 'USD', 0, $salesProduct);
    $makeOrder('2026-03-20 23:59:59', 'processing', 9, 'IRR', 0, $salesProduct);
    $makeOrder('2026-03-22 00:00:00', 'processing', 8, 'IRR', 0, $salesProduct);
    $makeOrder('2026-03-21 10:00:00', 'pending', 5, 'IRR', 0, $salesProduct);
    $makeOrder('2026-03-21 10:01:00', 'on-hold', 5, 'IRR', 0, $salesProduct);
    $makeOrder('2026-03-21 10:02:00', 'cancelled', 5, 'IRR', 0, $salesProduct);
    $makeOrder('2026-03-21 10:03:00', 'failed', 5, 'IRR', 0, $salesProduct);

    $report = OSH_Reports::salesReport('2026-03-21', '2026-03-21');
    $expectLegacy = getenv('OSH_EXPECT_LEGACY_ORDERS') === '1';
    osh_check($expectLegacy ? 'sales report runs with legacy order storage' : 'sales report runs with HPOS enabled', ($expectLegacy ? !osh_hpos_enabled() : osh_hpos_enabled()) && !empty($report['ok']), [$report['error'] ?? '', osh_hpos_enabled()]);
    osh_check('sales report declares site timezone and UTC bounds', ($report['timezone'] ?? '') === 'Asia/Tehran' && ($report['start_utc'] ?? '') === '2026-03-20T20:30:00+00:00' && ($report['end_exclusive_utc'] ?? '') === '2026-03-21T20:30:00+00:00', [$report['timezone'] ?? '', $report['start_utc'] ?? '', $report['end_exclusive_utc'] ?? '']);
    osh_check('exact local day boundaries include start and end, exclude adjacent days', (int) ($report['orders'] ?? -1) === 4, [$report['orders'] ?? null, $report['scanned_orders'] ?? null]);
    $irr = $report['currencies']['IRR'] ?? [];
    osh_check('IRR gross sales include processing, completed and fully refunded orders', abs((float) ($irr['gross'] ?? 0) - 900000.0) < 0.01, $irr);
    osh_check('IRR refunds are counted separately including fully refunded order', abs((float) ($irr['refunds'] ?? 0) - 300000.0) < 0.01, $irr);
    osh_check('IRR net sales equals gross minus refunds', abs((float) ($irr['net'] ?? 0) - 600000.0) < 0.01, $irr);
    osh_check('IRR order count excludes pending on-hold failed cancelled and adjacent days', (int) ($irr['orders'] ?? 0) === 3, $irr);
    $usd = $report['currencies']['USD'] ?? [];
    osh_check('mixed currencies are grouped without conversion', abs((float) ($usd['gross'] ?? 0) - 100000.0) < 0.01 && (int) ($usd['orders'] ?? 0) === 1 && !isset($report['currencies']['IRR']['USD']), [$usd, array_keys($report['currencies'])]);
    osh_check('included status counts are exact', ($report['status_counts']['processing'] ?? 0) === 2 && ($report['status_counts']['completed'] ?? 0) === 1 && ($report['status_counts']['refunded'] ?? 0) === 1, $report['status_counts'] ?? []);
    osh_check('sales report is bounded and paginated metadata present', (int) ($report['page_size'] ?? 0) === 100 && (int) ($report['max_orders'] ?? 0) === 10000 && (int) ($report['scanned_pages'] ?? 0) >= 1 && array_key_exists('truncated', $report), [$report['page_size'] ?? null, $report['max_orders'] ?? null, $report['scanned_pages'] ?? null]);
    $invalidSales = OSH_Reports::salesReport('2026-02-31', '2026-03-01');
    osh_check('sales report returns an error instead of throwing on invalid dates', empty($invalidSales['ok']) && str_contains((string) ($invalidSales['error'] ?? ''), 'نامعتبر'), $invalidSales);
    $invalidCampaign = OSH_Reports::campaignReport('2026-02-31', '2026-03-01');
    osh_check('campaign report returns an error instead of querying invalid dates', empty($invalidCampaign['ok']) && str_contains((string) ($invalidCampaign['error'] ?? ''), 'نامعتبر'), $invalidCampaign);
    $throwFilter = static function ($results, $args) {
        throw new RuntimeException('<b>boom</b><script>alert(1)</script>');
    };
    add_filter('woocommerce_order_query', $throwFilter, 10, 2);
    $thrownSales = OSH_Reports::salesReport('2026-03-21', '2026-03-21');
    remove_filter('woocommerce_order_query', $throwFilter, 10);
    osh_check('sales report catches order query errors with sanitized message', empty($thrownSales['ok']) && str_contains((string) ($thrownSales['error'] ?? ''), 'boom') && !str_contains((string) ($thrownSales['error'] ?? ''), '<'), $thrownSales);
    $noMaxFilter = static function ($results, $args) {
        if (($args['limit'] ?? 0) === OSH_Reports::ORDER_PAGE_SIZE) {
            return (object) ['orders' => [], 'total' => 0];
        }
        return $results;
    };
    add_filter('woocommerce_order_query', $noMaxFilter, 10, 2);
    $noMaxSales = OSH_Reports::salesReport('2026-03-21', '2026-03-21');
    remove_filter('woocommerce_order_query', $noMaxFilter, 10);
    osh_check('sales report handles query responses without max_num_pages', !empty($noMaxSales['ok']) && (int) ($noMaxSales['scanned_pages'] ?? 0) === 1 && empty($noMaxSales['truncated']), $noMaxSales);

    // 2. Pagination crosses a real second page (101 orders) in one day.
    for ($i = 0; $i < 101; $i++) {
        $makeOrder('2026-04-10 12:00:00', 'completed', 1, 'USD', 0, null);
    }
    $paged = OSH_Reports::salesReport('2026-04-10', '2026-04-10');
    osh_check('sales report paginates beyond the first page', !empty($paged['ok']) && (int) ($paged['orders'] ?? 0) === 101 && (int) ($paged['scanned_pages'] ?? 0) === 2 && empty($paged['truncated']), [$paged['orders'] ?? null, $paged['scanned_pages'] ?? null, $paged['truncated'] ?? null]);

    // 2b. Hard 100-page cap reports truncation instead of silently presenting partial totals as complete.
    $aprilOrders = [];
    foreach ($orderIds as $orderId) {
        $order = wc_get_order($orderId);
        if ($order && $order->get_date_created() && $order->get_date_created()->date('Y-m-d') === '2026-04-10') {
            $aprilOrders[] = $order;
        }
    }
    [$capStart, $capEnd] = OSH_Reports::localDayBounds('2026-04-10', '2026-04-10', wp_timezone());
    $capRange = $capStart . '...' . ($capEnd - 1);
    $capFilter = static function ($results, $args) use ($aprilOrders, $capRange) {
        if (($args['limit'] ?? 0) === OSH_Reports::ORDER_PAGE_SIZE && ($args['date_created'] ?? '') === $capRange) {
            return (object) [
                'orders' => array_slice($aprilOrders, 0, OSH_Reports::ORDER_PAGE_SIZE),
                'total' => 10001,
                'max_num_pages' => OSH_Reports::MAX_ORDER_PAGES + 1,
            ];
        }
        return $results;
    };
    add_filter('woocommerce_order_query', $capFilter, 10, 2);
    $cappedSales = OSH_Reports::salesReport('2026-04-10', '2026-04-10');
    remove_filter('woocommerce_order_query', $capFilter, 10);
    osh_check('sales report enforces 100-page cap, deduplicates orders and flags truncated report', !empty($cappedSales['ok']) && !empty($cappedSales['truncated']) && (int) ($cappedSales['scanned_pages'] ?? 0) === 100 && (int) ($cappedSales['orders'] ?? 0) === 100, [$cappedSales['orders'] ?? null, $cappedSales['scanned_pages'] ?? null, $cappedSales['truncated'] ?? null, $cappedSales['error'] ?? null]);

    // 3. Report filters validate real calendar dates and cap the range.
    $filters = OSH_Plugin::reportFilters(['from' => '2026-02-31', 'to' => '2026-03-05', 'channel' => ' telegram <x> ']);
    $invalidFromParsed = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($filters[0] ?? ''));
    osh_check('invalid calendar date is discarded rather than normalized', ($filters[0] ?? '') !== '2026-02-31' && $invalidFromParsed && $invalidFromParsed->format('Y-m-d') === $filters[0] && ($filters[0] ?? '') <= ($filters[1] ?? '') && ($filters[2] ?? '') === 'telegramx', $filters);
    $capped = OSH_Plugin::reportFilters(['from' => '2024-01-01', 'to' => '2026-01-01']);
    $days = (int) DateTimeImmutable::createFromFormat('!Y-m-d', $capped[0])->diff(DateTimeImmutable::createFromFormat('!Y-m-d', $capped[1]))->days;
    osh_check('report range is capped to 366 days', $days <= 366 && $capped[1] === '2026-01-01', [$capped[0], $capped[1], $days]);

    // 4. Campaign lifecycle report: explicit outcomes and legacy/uncertain records.
    $running = $makeCampaign('OSH7B Running ' . $suffix, 'running', ['channels' => 'telegram,woocommerce']);
    $makeHistory($running, 'telegram', 'applied', $salesProduct);
    $makeHistory($running, 'woocommerce', 'applied', $salesProduct);
    $wpdb->replace($CP, ['product_id' => $salesProduct + 100000, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 90000, 'rule_id' => $running, 'owner_type' => 'campaign', 'owner_id' => $running, 'updated_at' => current_time('mysql')]);
    OSH_Plugin::audit('campaign_applied', 'campaign', $running, ['batch' => 'cmp_' . $running . '_' . $suffix, 'applied' => 1, 'skipped' => 2]);

    $endedRestored = $makeCampaign('OSH7B Restored ' . $suffix, 'ended');
    $makeHistory($endedRestored, 'telegram', 'undone', $salesProduct);
    OSH_Plugin::audit('campaign_ended', 'campaign', $endedRestored, ['status' => 'ended', 'restored' => 1, 'skipped' => 0, 'recalculated' => 0]);

    $endedUnresolved = $makeCampaign('OSH7B Unresolved ' . $suffix, 'ended', ['channels' => 'telegram,woocommerce']);
    $makeHistory($endedUnresolved, 'telegram', 'applied', $salesProduct);
    $wpdb->replace($CP, ['product_id' => $salesProduct + 100001, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 91000, 'rule_id' => $endedUnresolved, 'owner_type' => 'campaign', 'owner_id' => $endedUnresolved, 'updated_at' => current_time('mysql')]);

    $legacyEnded = $makeCampaign('OSH7B <script>alert(1)</script> ' . $suffix, 'ended');
    $legacyWeird = $makeCampaign('OSH7B Legacy Weird ' . $suffix, 'ended');
    $makeHistory($legacyWeird, 'telegram', 'legacy-mystery', $salesProduct);

    $failedCampaign = $makeCampaign('OSH7B Failed ' . $suffix, 'ended');
    $makeHistory($failedCampaign, 'telegram', 'skipped', $salesProduct);
    OSH_Plugin::audit('campaign_failed', 'campaign', $failedCampaign, ['phase' => 'end', 'error' => 'test failure']);

    $missingHistory = $makeCampaign('OSH7B Missing History ' . $suffix, 'ended');
    OSH_Plugin::audit('campaign_ended', 'campaign', $missingHistory, ['status' => 'ended', 'restored' => 2, 'skipped' => 0, 'recalculated' => 0]);

    $missingApplyHistory = $makeCampaign('OSH7B Missing Apply History ' . $suffix, 'running');
    OSH_Plugin::audit('campaign_applied', 'campaign', $missingApplyHistory, ['batch' => 'cmp_' . $missingApplyHistory . '_' . $suffix, 'applied' => 3, 'skipped' => 0]);

    // Skipped rows must not mask a missing restoration claimed by the end audit.
    $maskedRestore = $makeCampaign('OSH7B Masked Restore ' . $suffix, 'ended');
    $makeHistory($maskedRestore, 'telegram', 'skipped', $salesProduct);
    OSH_Plugin::audit('campaign_ended', 'campaign', $maskedRestore, ['status' => 'ended', 'restored' => 1, 'skipped' => 1, 'recalculated' => 0]);

    // Older campaign evidence must survive >1000 newer audit rows on another selected campaign.
    $bulkValues = [];
    for ($i = 0; $i < 1005; $i++) {
        $bulkValues[] = $wpdb->prepare('(%s, %d, %s, %s, %d, %s)', current_time('mysql'), 1, 'campaign_applied', 'campaign', $running, wp_json_encode(['applied' => 1, 'skipped' => 2]));
    }
    $wpdb->query("INSERT INTO {$A} (created_at, user_id, action, object_type, object_id, details) VALUES " . implode(',', $bulkValues));

    $campaignReport = OSH_Reports::campaignReport('2026-03-21', '2026-03-21', '', 100);
    $byId = [];
    foreach (($campaignReport['campaigns'] ?? []) as $row) {
        $byId[$row['id']] = $row;
    }
    $rowRunning = $byId[$running] ?? [];
    osh_check('running campaign reports applied, apply-skipped and explicit ownership', ($rowRunning['applied_open'] ?? -1) === 2 && ($rowRunning['apply_skipped'] ?? -1) === 2 && ($rowRunning['owned'] ?? -1) === 1 && empty($rowRunning['unresolved']), $rowRunning);
    $rowRestored = $byId[$endedRestored] ?? [];
    osh_check('ended campaign reports explicit restored outcome without unresolved flag', ($rowRestored['restored'] ?? -1) === 1 && empty($rowRestored['applied_open']) && empty($rowRestored['unresolved']), $rowRestored);
    $rowUnresolved = $byId[$endedUnresolved] ?? [];
    osh_check('ended campaign with remaining applied rows and ownership is unresolved not restored', ($rowUnresolved['applied_open'] ?? 0) === 1 && ($rowUnresolved['owned'] ?? 0) === 1 && ($rowUnresolved['restored'] ?? -1) === 0 && !empty($rowUnresolved['unresolved']) && str_contains(implode(' ', $rowUnresolved['unresolved_reasons'] ?? []), 'اعمال‌شده'), $rowUnresolved);
    $rowLegacy = $byId[$legacyEnded] ?? [];
    osh_check('legacy ended campaign with no history is unresolved, never inferred restored', ($rowLegacy['restored'] ?? -1) === 0 && !empty($rowLegacy['unresolved']) && str_contains(implode(' ', $rowLegacy['unresolved_reasons'] ?? []), 'شاهد'), $rowLegacy);
    $rowWeird = $byId[$legacyWeird] ?? [];
    osh_check('unknown legacy history status is unresolved and counted separately', ($rowWeird['unknown_history'] ?? 0) === 1 && ($rowWeird['restored'] ?? -1) === 0 && !empty($rowWeird['unresolved']), $rowWeird);
    $rowFailed = $byId[$failedCampaign] ?? [];
    osh_check('explicit skipped history and failed audit are reported separately', ($rowFailed['skipped'] ?? -1) === 1 && ($rowFailed['failed'] ?? -1) === 1 && ($rowFailed['restored'] ?? -1) === 0, $rowFailed);
    $rowMissingHistory = $byId[$missingHistory] ?? [];
    osh_check('end audit claiming restored rows with missing history is unresolved', ($rowMissingHistory['restored'] ?? -1) === 0 && !empty($rowMissingHistory['unresolved']) && str_contains(implode(' ', $rowMissingHistory['unresolved_reasons'] ?? []), 'همخوانی'), $rowMissingHistory);
    $rowMissingApply = $byId[$missingApplyHistory] ?? [];
    osh_check('apply audit claiming applied rows with missing history is unresolved despite >1000 newer audit rows', !empty($rowMissingApply['unresolved']) && str_contains(implode(' ', $rowMissingApply['unresolved_reasons'] ?? []), 'ناقص'), $rowMissingApply);
    $rowMaskedRestore = $byId[$maskedRestore] ?? [];
    osh_check('skipped history does not mask missing-restoration end audit claim', ($rowMaskedRestore['restored'] ?? -1) === 0 && ($rowMaskedRestore['skipped'] ?? -1) === 1 && !empty($rowMaskedRestore['unresolved']) && str_contains(implode(' ', $rowMaskedRestore['unresolved_reasons'] ?? []), 'همخوانی'), $rowMaskedRestore);
    $channelFiltered = OSH_Reports::campaignReport('2026-03-21', '2026-03-21', 'woocommerce', 100);
    $filteredRunning = null;
    foreach ($channelFiltered['campaigns'] ?? [] as $filteredRow) {
        if ((int) $filteredRow['id'] === $running) {
            $filteredRunning = $filteredRow;
        }
    }
    osh_check('campaign report applies channel filter to selection and event counts', $filteredRunning && $filteredRunning['applied_open'] === 1 && $filteredRunning['owned'] === 0, $filteredRunning);
    $filteredUnresolved = null;
    foreach ($channelFiltered['campaigns'] ?? [] as $filteredRow) {
        if ((int) $filteredRow['id'] === $endedUnresolved) {
            $filteredUnresolved = $filteredRow;
        }
    }
    osh_check('channel filter shows scoped event counts but unresolved checks all channels', $filteredUnresolved && $filteredUnresolved['applied_open'] === 0 && $filteredUnresolved['owned'] === 0 && !empty($filteredUnresolved['unresolved']) && str_contains(implode(' ', $filteredUnresolved['unresolved_reasons'] ?? []), 'اعمال‌شده'), $filteredUnresolved);
    $truncatedCampaigns = OSH_Reports::campaignReport('2026-03-21', '2026-03-21', '', 1);
    osh_check('campaign report enforces its row cap and exposes truncation', !empty($truncatedCampaigns['truncated']) && count($truncatedCampaigns['campaigns'] ?? []) === 1, $truncatedCampaigns);
    OSH_Plugin::campaignStart(999999999);
    $scheduledFailure = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'campaign_failed' AND object_id = %d ORDER BY id DESC LIMIT 1", 999999999));
    $scheduledFailureDetails = $scheduledFailure ? (json_decode((string) $scheduledFailure->details, true) ?: []) : [];
    osh_check('scheduled campaign failure writes campaign_failed audit evidence', $scheduledFailure && ($scheduledFailureDetails['phase'] ?? '') === 'start' && str_contains((string) ($scheduledFailureDetails['error'] ?? ''), 'پیدا نشد'), [$scheduledFailureDetails]);

    // 5. Notification states: attempted, accepted (transport), failed, explicit delivery evidence and legacy rows.
    $notifyProduct = osh_make_product(['name' => 'OSH7B Notify ' . $suffix, 'regular_price' => 100000, 'stock' => 1]);
    $notifyProductId = $notifyProduct->get_id();
    $productIds[] = $notifyProductId;
    $notifyTerm = wp_insert_term('OSH7B Notify ' . $suffix, 'product_cat');
    $notifyTermId = is_wp_error($notifyTerm) ? 0 : (int) $notifyTerm['term_id'];
    if ($notifyTermId) {
        $termIds[] = $notifyTermId;
        wp_set_object_terms($notifyProductId, [$notifyTermId], 'product_cat');
    }
    $pausedRules = $wpdb->get_results('SELECT id, active FROM ' . $AR . ' WHERE active = 1');
    $wpdb->query('UPDATE ' . $AR . ' SET active = 0 WHERE active = 1');
    $wpdb->insert($AR, [
        'name' => 'OSH7B Notify Rule ' . $suffix,
        'channel_key' => 'telegram',
        'category_id' => $notifyTermId,
        'operator' => 'lte',
        'threshold' => 2,
        'action' => 'notify',
        'active' => 1,
        'created_at' => current_time('mysql'),
    ]);
    $notifyRule = (int) $wpdb->insert_id;
    $autoRuleIds[] = $notifyRule;

    $mails = [];
    $attemptSeen = false;
    $accept = function ($pre, $atts) use (&$mails, &$attemptSeen, $wpdb, $A, $notifyProductId, $maxAuditId) {
        if ($pre !== null) {
            return $pre;
        }
        $duringAttempt = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'automation_notify' AND object_id = %d AND id > %d ORDER BY id DESC LIMIT 1", $notifyProductId, $maxAuditId));
        $duringDetails = $duringAttempt ? (json_decode((string) $duringAttempt->details, true) ?: []) : [];
        $attemptSeen = ($duringDetails['state'] ?? '') === 'attempted' && ($duringDetails['status'] ?? '') === 'attempted' && ($duringDetails['delivery_confirmed'] ?? true) === false;
        $mails[] = $atts;
        return true;
    };
    add_filter('pre_wp_mail', $accept, 10, 2);
    $runAccepted = OSH_Automation::run();
    $acceptedAudit = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'automation_notify' AND object_id = %d AND id > %d ORDER BY id DESC LIMIT 1", $notifyProductId, $maxAuditId));
    $acceptedDetails = $acceptedAudit ? (json_decode((string) $acceptedAudit->details, true) ?: []) : [];
    osh_check('attempted audit row exists before wp_mail is called', $attemptSeen, [$attemptSeen]);
    osh_check('wp_mail true updates attempt to transport accepted, not delivery confirmed', ($acceptedDetails['status'] ?? '') === 'accepted' && ($acceptedDetails['transport_accepted'] ?? false) === true && ($acceptedDetails['delivery_confirmed'] ?? true) === false && !isset($acceptedDetails['delivered']) && (int) ($runAccepted['notifications_accepted'] ?? -1) === 1 && count($mails) === 1, [$runAccepted, $acceptedDetails, count($mails)]);
    OSH_Automation::clearNotificationCooldown($notifyRule, $notifyProductId);
    remove_filter('pre_wp_mail', $accept, 10);

    $reject = static fn ($pre, $atts) => $pre !== null ? $pre : false;
    add_filter('pre_wp_mail', $reject, 10, 2);
    $runFailed = OSH_Automation::run();
    $failedAudit = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'automation_notify' AND object_id = %d AND id > %d ORDER BY id DESC LIMIT 1", $notifyProductId, $maxAuditId));
    $failedDetails = $failedAudit ? (json_decode((string) $failedAudit->details, true) ?: []) : [];
    osh_check('wp_mail false is stored as failed with sanitized error', ($failedDetails['status'] ?? '') === 'failed' && ($failedDetails['transport_accepted'] ?? true) === false && str_contains((string) ($failedDetails['error'] ?? ''), 'wp_mail') && (int) ($runFailed['notifications_failed'] ?? -1) === 1, [$runFailed, $failedDetails]);
    remove_filter('pre_wp_mail', $reject, 10);

    $wpdb->query($wpdb->prepare('UPDATE ' . OSH_Plugin::table('notifications') . " SET next_attempt_at = %s WHERE rule_id = %d AND product_id = %d AND status = 'pending'", wp_date('Y-m-d H:i:s', time() - 5), $notifyRule, $notifyProductId));
    $dirtyError = static fn ($pre, $atts) => $pre !== null ? $pre : new WP_Error('mail_failed', '<b>SMTP</b> refused <script>alert(1)</script>');
    add_filter('pre_wp_mail', $dirtyError, 10, 2);
    OSH_Automation::drainNotificationQueue(20, 15);
    remove_filter('pre_wp_mail', $dirtyError, 10);
    $sanitizedAudit = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'automation_notify' AND object_id = %d AND id > %d ORDER BY id DESC LIMIT 1", $notifyProductId, $maxAuditId));
    $sanitizedDetails = $sanitizedAudit ? (json_decode((string) $sanitizedAudit->details, true) ?: []) : [];
    osh_check('failed notification error is sanitized before storage', str_contains((string) ($sanitizedDetails['error'] ?? ''), 'SMTP') && !str_contains((string) ($sanitizedDetails['error'] ?? ''), '<') && !str_contains((string) ($sanitizedDetails['error'] ?? ''), 'alert'), $sanitizedDetails);

    $notifyBase = ['created_at' => current_time('mysql'), 'user_id' => 1, 'action' => 'automation_notify', 'object_type' => 'product', 'object_id' => $notifyProductId];
    $wpdb->insert($A, $notifyBase + ['details' => wp_json_encode(['rule' => $notifyRule, 'recipient' => 'admin@example.test', 'status' => 'attempted', 'state' => 'attempted'])]);
    $wpdb->insert($A, $notifyBase + ['details' => wp_json_encode(['rule' => $notifyRule, 'recipient' => 'admin@example.test', 'status' => 'sent', 'delivered' => true])]);
    $wpdb->insert($A, $notifyBase + ['details' => wp_json_encode(['rule' => $notifyRule, 'recipient' => 'admin@example.test'])]);
    $wpdb->insert($A, $notifyBase + ['details' => wp_json_encode(['rule' => $notifyRule, 'recipient' => 'admin@example.test', 'status' => 'accepted', 'transport_accepted' => true, 'delivery_confirmed' => true])]);
    $notifyReport = OSH_Reports::notificationReport(200);
    $stateCounts = $notifyReport['counts'];
    osh_check('notification report separates attempted accepted failed confirmed and legacy unknown', ($stateCounts['attempted'] ?? 0) >= 1 && ($stateCounts['accepted'] ?? 0) >= 2 && ($stateCounts['failed'] ?? 0) >= 1 && ($stateCounts['delivery_confirmed'] ?? 0) >= 1 && ($stateCounts['unknown'] ?? 0) >= 1 && array_key_exists('queued', $stateCounts), $stateCounts);
    $legacySent = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'automation_notify' AND details LIKE %s ORDER BY id DESC LIMIT 1", '%"status":"sent"%'));
    $legacyDetails = $legacySent ? json_decode((string) $legacySent->details, true) : [];
    osh_check('legacy sent/delivered row maps to accepted not delivery confirmed', OSH_Reports::notificationState($legacyDetails) === 'accepted', $legacyDetails);

    $_GET = ['page' => 'osh-automation'];
    ob_start();
    OSH_Plugin::pageAutomation();
    $automationHtml = (string) ob_get_clean();
    osh_check('automation UI uses truthful transport wording and shows states', str_contains($automationHtml, 'پذیرفته‌شده توسط انتقال‌دهنده ایمیل') && str_contains($automationHtml, 'نامشخص (ثبت قدیمی)') && str_contains($automationHtml, 'تضمین رسیدن به صندوق ورودی نیست') && !str_contains($automationHtml, 'Fatal error') && !str_contains($automationHtml, 'Warning:'), mb_substr($automationHtml, 0, 200));
    osh_check('automation UI does not label accepted as delivered', !str_contains($automationHtml, '>ارسال شد<') && !str_contains($automationHtml, 'ارسال موفق'), mb_substr($automationHtml, 0, 200));

    $_GET = ['page' => 'osh-campaigns', 'history_id' => $running];
    ob_start();
    OSH_Plugin::pageCampaigns();
    $campaignHistoryHtml = (string) ob_get_clean();
    osh_check('campaign history UI localizes statuses and warns missing history is not restoration', str_contains($campaignHistoryHtml, 'اعمال‌شده') && str_contains($campaignHistoryHtml, 'نبود تاریخچه به معنی بازگردانی موفق نیست') && !str_contains($campaignHistoryHtml, 'Fatal error') && !str_contains($campaignHistoryHtml, 'Warning:'), mb_substr($campaignHistoryHtml, 0, 200));
    $_GET = ['page' => 'osh-campaigns', 'history_id' => $legacyEnded];
    ob_start();
    OSH_Plugin::pageCampaigns();
    $emptyHistoryHtml = (string) ob_get_clean();
    osh_check('empty campaign history explicitly does not imply successful restoration', str_contains($emptyHistoryHtml, 'تاریخچه‌ای برای این کمپین ثبت نشده است؛ این وضعیت شاهد بازگردانی موفق نیست.'), mb_substr($emptyHistoryHtml, 0, 200));

    $_GET = ['page' => 'osh-reports', 'from' => '2026-03-21', 'to' => '2026-03-21'];
    ob_start();
    OSH_Plugin::pageReports();
    $reportsHtml = (string) ob_get_clean();
    osh_check('reports UI shows canonical sales, campaign lifecycle and notification sections', str_contains($reportsHtml, 'گزارش فروش ووکامرس') && str_contains($reportsHtml, 'چرخه کمپین‌ها') && str_contains($reportsHtml, 'خلاصه وضعیت اعلان‌ها') && str_contains($reportsHtml, 'فروش خالص') && str_contains($reportsHtml, 'نیازمند بررسی'), mb_substr($reportsHtml, 0, 200));
    osh_check('reports UI states timezone, status scope and no profit/channel claims', str_contains($reportsHtml, 'Asia/Tehran') && str_contains($reportsHtml, 'سود، حاشیه و ارزش انبار محاسبه نمی‌شود') && str_contains($reportsHtml, 'انتساب کانال فقط از فیلد منبع') && str_contains($reportsHtml, 'هیچ منبعی حدس زده نمی‌شود') && str_contains($reportsHtml, 'نه تعداد کلیک') && !str_contains($reportsHtml, 'Fatal error') && !str_contains($reportsHtml, 'Warning:'), mb_substr($reportsHtml, 0, 220));
    osh_check('reports UI escapes campaign names and has no raw injected markup', str_contains($reportsHtml, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($reportsHtml, '<script>alert(1)</script>'), mb_substr($reportsHtml, 0, 220));
    $pluginSource = (string) file_get_contents(OSH_DIR . 'includes/class-osh-admin-ui.php');
    $reportsSource = (string) file_get_contents(OSH_DIR . 'includes/class-osh-admin-reports.php');
    $shellBody = osh_method_body($pluginSource, 'shell') ?? '';
    $reportsBody = osh_method_body($reportsSource, 'pageReports') ?? '';
    osh_check('admin page shell enforces manage_woocommerce capability', str_contains($shellBody, 'current_user_can(OSH_Plugin::CAP)'), $shellBody);
    osh_check('reports page response is read-only and bounded through reporting service', str_contains($reportsBody, 'OSH_Reports::salesReport') && str_contains($reportsBody, 'OSH_Reports::campaignReport') && str_contains($reportsBody, 'OSH_Reports::notificationReport') && !str_contains($reportsBody, 'wc_get_orders'), mb_substr($reportsBody, 0, 200));

    $_GET = ['page' => 'osh-reports', 'from' => '2026-02-31', 'to' => '2026-03-05', 'channel' => 'telegram<x>'];
    ob_start();
    OSH_Plugin::pageReports();
    $filteredReportsHtml = (string) ob_get_clean();
    osh_check('reports UI sanitizes hostile filters and still renders without warnings', str_contains($filteredReportsHtml, 'گزارش فروش ووکامرس') && !str_contains($filteredReportsHtml, 'telegram<x>') && !str_contains($filteredReportsHtml, 'Fatal error') && !str_contains($filteredReportsHtml, 'Warning:'), mb_substr($filteredReportsHtml, 0, 200));

    require_once ABSPATH . 'wp-admin/includes/user.php';
    $deniedUser = wp_insert_user(['user_login' => 'osh7b_denied_' . $suffix, 'user_pass' => wp_generate_password(16), 'user_email' => 'denied' . $suffix . '@example.test', 'role' => 'subscriber']);
    $dieFilter = static function (): callable {
        return static function ($message, $title = '', $args = []): void {
            throw new RuntimeException('wp_die:' . (string) $args['response']);
        };
    };
    add_filter('wp_die_handler', $dieFilter);
    wp_set_current_user($deniedUser);
    $denied = false;
    $deniedStatus = '';
    try {
        OSH_Plugin::pageReports();
    } catch (RuntimeException $error) {
        $denied = str_starts_with($error->getMessage(), 'wp_die:');
        $deniedStatus = $error->getMessage();
    }
    remove_filter('wp_die_handler', $dieFilter);
    wp_set_current_user(1);
    wp_delete_user($deniedUser);
    osh_check('reports page denies users without manage_woocommerce capability', $denied && $deniedStatus === 'wp_die:403', [$denied, $deniedStatus]);
    $_GET = [];
} finally {
    remove_all_filters('pre_wp_mail');
    foreach ($pausedRules as $pausedRule) {
        if (!empty($pausedRule->id)) {
            $wpdb->update($AR, ['active' => (int) $pausedRule->active], ['id' => (int) $pausedRule->id]);
        }
    }
    foreach ($autoRuleIds as $ruleId) {
        $wpdb->delete($AR, ['id' => $ruleId]);
    }
    foreach ($campaignIds as $campaignId) {
        $wpdb->delete(OSH_Plugin::table('campaign_products'), ['campaign_id' => $campaignId]);
        $wpdb->delete($C, ['id' => $campaignId]);
    }
    foreach ($historyIds as $historyId) {
        $wpdb->delete($H, ['id' => $historyId]);
    }
    foreach ($productIds as $productId) {
        $wpdb->delete($CP, ['product_id' => $productId]);
        $wpdb->delete($CP, ['product_id' => $productId + 100000]);
        $wpdb->delete($CP, ['product_id' => $productId + 100001]);
        $wpdb->delete($H, ['product_id' => $productId]);
        $wpdb->delete(OSH_Plugin::table('channel_product_state'), ['product_id' => $productId]);
        $product = wc_get_product($productId);
        if ($product) {
            $product->delete(true);
        }
    }
    foreach ($termIds as $termId) {
        wp_delete_term($termId, 'product_cat');
    }
    foreach (array_unique($orderIds) as $orderId) {
        $order = wc_get_order($orderId);
        osh_delete_order($order);
    }
    $wpdb->query($wpdb->prepare("DELETE FROM {$A} WHERE id > %d", $maxAuditId));
    if ($oldTimezone !== '') {
        update_option('timezone_string', $oldTimezone);
    } else {
        delete_option('timezone_string');
    }
    $_GET = [];
}
osh_summary();
