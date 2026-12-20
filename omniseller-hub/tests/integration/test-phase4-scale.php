<?php
/**
 * Phase 4: 10,000-record scale, resumable durable tasks, bounded campaign
 * preview/catch-up and automation scans beyond the old 10,000-product cap.
 */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$suffix = wp_generate_password(6, false);
$T = OSH_Plugin::table('tasks');
$N = OSH_Plugin::table('notifications');
$H = OSH_Plugin::table('price_history');
$CP = OSH_Plugin::table('channel_prices');
$AR = OSH_Plugin::table('rules');
$C = OSH_Plugin::table('campaigns');
$CM = OSH_Plugin::table('campaign_products');
$A = OSH_Plugin::table('audit');
$auditMax = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$A}");
$prefix = 'osh_scale_' . $suffix . '_';
$taskIds = [];
$ruleIds = [];
$campaignIds = [];
$pausedRules = [];
$termId = 0;
$outsideId = 0;
$synthBase = random_int(400000000, 800000000);
$synthCount = 10000;
$scaleCount = 10050;

try {
    // 1. Durable task resume over 10,000 price-history rows.
    $now = current_time('mysql');
    $batchId = 'phase4_scale_' . $suffix;
    $oldPrice = 100000.0;
    $newPrice = 90000.0;
    for ($offset = 0; $offset < $synthCount; $offset += 500) {
        $historyValues = [];
        $historyArgs = [];
        $priceValues = [];
        $priceArgs = [];
        $limit = min(500, $synthCount - $offset);
        for ($i = 0; $i < $limit; $i++) {
            $productId = $synthBase + $offset + $i;
            $historyValues[] = '(%s,%s,%d,%s,%d,%d,%d,%f,%f,%s)';
            array_push($historyArgs, $batchId, $now, 1, 'telegram', 0, $productId, 0, $oldPrice, $newPrice, 'applied');
            $priceValues[] = '(%d,%d,%s,%f,%d,%s,%d,%s)';
            array_push($priceArgs, $productId, 0, 'telegram', $newPrice, 0, 'manual', 0, $now);
        }
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$H} (batch_id,created_at,user_id,channel_key,rule_id,product_id,variation_id,old_price,new_price,status) VALUES " . implode(',', $historyValues),
            ...$historyArgs
        ));
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$CP} (product_id,variation_id,channel_key,price,rule_id,owner_type,owner_id,updated_at) VALUES " . implode(',', $priceValues),
            ...$priceArgs
        ));
    }
    osh_check('scale fixture created 10,000 channel price history rows', (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE batch_id = %s AND status = 'applied'", $batchId)) === $synthCount);

    $taskId = OSH_Tasks::enqueue('undo_channel', ['batch_id' => $batchId], 0);
    if ($taskId !== '') {
        $taskIds[] = $taskId;
    }
    $first = $taskId !== '' ? OSH_Tasks::process($taskId, 500) : ['ok' => false];
    $row = $taskId !== '' ? OSH_Tasks::get($taskId) : null;
    osh_check(
        '10,000-record task processes one bounded page and persists its cursor',
        $taskId !== '' && !empty($first['ok']) && (int) $first['processed'] === 200 && empty($first['done']) && $row && $row->status === 'pending' && (int) $row->processed === 200 && (int) $row->cursor_pos > 0,
        [$first, $row]
    );

    if ($taskId !== '') {
        $stale = wp_date('Y-m-d H:i:s', time() - 2000);
        $wpdb->update($T, ['status' => 'running', 'updated_at' => $stale], ['id' => $taskId], ['%s', '%s'], ['%s']);
        $recovered = OSH_Tasks::recover();
        $row = OSH_Tasks::get($taskId);
        osh_check(
            'stale running task lease is recovered and rescheduled',
            in_array($taskId, $recovered['recovered'], true) && $row && $row->status === 'pending' && as_has_scheduled_action('osh_process_task', [$taskId], 'omniseller-hub') !== false,
            [$recovered, $row]
        );
    }

    $partial = $taskId !== '' ? OSH_Tasks::drain($taskId, 4, 200, 30) : ['steps' => 0];
    $row = $taskId !== '' ? OSH_Tasks::get($taskId) : null;
    osh_check(
        'step-limited drain leaves a resumable pending checkpoint',
        $row && $row->status === 'pending' && (int) $row->processed === 1000 && (int) $partial['steps'] === 4,
        [$partial, $row]
    );

    $finished = $taskId !== '' ? OSH_Tasks::drain($taskId, 200, 200, 120) : ['steps' => 0];
    $row = $taskId !== '' ? OSH_Tasks::get($taskId) : null;
    $undone = $taskId !== '' ? (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE batch_id = %s AND status = 'undone'", $batchId)) : 0;
    $stillApplied = $taskId !== '' ? (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE batch_id = %s AND status = 'applied'", $batchId)) : -1;
    $restoredPrices = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$CP} WHERE channel_key = 'telegram' AND product_id BETWEEN %d AND %d AND ABS(price - %f) < 0.01 AND owner_type = 'manual' AND owner_id = 0",
        $synthBase,
        $synthBase + $synthCount - 1,
        $oldPrice
    ));
    osh_check(
        '10,000-record task resumes to completion exactly once without replay',
        $row && $row->status === 'done' && (int) $row->processed === $synthCount && (int) $row->success === $synthCount && (int) $row->failed === 0 && $undone === $synthCount && $stillApplied === 0,
        [$finished, $row, $undone, $stillApplied]
    );
    osh_check('10,000-record task restored every channel price to manual ownership', $restoredPrices === $synthCount, $restoredPrices);
    $afterDone = $taskId !== '' ? OSH_Tasks::process($taskId, 200) : ['ok' => true];
    osh_check('completed task cannot be replayed by a late action', empty($afterDone['ok']) && (int) $wpdb->get_var($wpdb->prepare("SELECT processed FROM {$T} WHERE id = %s", $taskId)) === $synthCount, $afterDone);
    $wpdb->query($wpdb->prepare("DELETE FROM {$H} WHERE batch_id = %s", $batchId));
    $wpdb->query($wpdb->prepare("DELETE FROM {$CP} WHERE product_id BETWEEN %d AND %d", $synthBase, $synthBase + $synthCount - 1));

    // 2. Real WooCommerce catalog beyond the old 10,000-product automation cap.
    $outside = osh_make_product(['name' => 'OSH Scale Outside ' . $suffix, 'stock' => 5]);
    $outsideId = (int) $outside->get_id();
    $term = wp_insert_term('OSH Scale Cat ' . $suffix, 'product_cat');
    $termId = is_wp_error($term) ? 0 : (int) $term['term_id'];
    $termTt = $termId ? (int) $wpdb->get_var($wpdb->prepare("SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = 'product_cat'", $termId)) : 0;
    $simple = term_exists('simple', 'product_type');
    $simpleTt = is_array($simple) ? (int) $simple['term_taxonomy_id'] : 0;
    if (!$simpleTt) {
        $simpleId = is_array($simple) ? (int) $simple['term_id'] : (int) $simple;
        $simpleTt = (int) $wpdb->get_var($wpdb->prepare("SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = 'product_type'", $simpleId));
    }
    osh_check('scale category and simple product type taxonomy exist', $termId > 0 && $termTt > 0 && $simpleTt > 0, [$termId, $termTt, $simpleTt, $term]);

    $now = current_time('mysql');
    $postColumns = '(post_author,post_date,post_date_gmt,post_modified,post_modified_gmt,post_content,post_title,post_excerpt,post_status,comment_status,ping_status,post_name,post_type,guid,menu_order)';
    $postRow = '(%d,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%d)';
    for ($offset = 0; $offset < $scaleCount; $offset += 200) {
        $rows = [];
        $args = [];
        $limit = min(200, $scaleCount - $offset);
        for ($i = 0; $i < $limit; $i++) {
            $index = $offset + $i;
            $title = $prefix . $index;
            $rows[] = $postRow;
            array_push($args, 1, $now, $now, $now, $now, '', $title, '', 'publish', 'closed', 'closed', sanitize_title($title), 'product', '', 0);
        }
        $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->posts} {$postColumns} VALUES " . implode(',', $rows), ...$args));
    }
    $scaleIds = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_title LIKE %s ORDER BY ID ASC",
        $wpdb->esc_like($prefix) . '%'
    )));
    osh_check('scale fixture created 10,050 published WooCommerce products', count($scaleIds) === $scaleCount, count($scaleIds));

    $targetId = $scaleIds ? (int) end($scaleIds) : 0;
    $metaBatch = 200;
    for ($offset = 0; $offset < count($scaleIds); $offset += $metaBatch) {
        $ids = array_slice($scaleIds, $offset, $metaBatch);
        $metaRows = [];
        $metaArgs = [];
        $relRows = [];
        $relArgs = [];
        foreach ($ids as $index => $id) {
            $stock = $id === $targetId ? '1' : '5';
            foreach ([
                '_price' => '100000',
                '_regular_price' => '100000',
                '_stock' => $stock,
                '_manage_stock' => 'yes',
                '_stock_status' => 'instock',
                '_visibility' => 'visible',
            ] as $key => $value) {
                $metaRows[] = '(%d,%s,%s)';
                array_push($metaArgs, $id, $key, $value);
            }
            $relRows[] = '(%d,%d,%d)';
            array_push($relArgs, $id, $simpleTt, 0);
            $relRows[] = '(%d,%d,%d)';
            array_push($relArgs, $id, $termTt, 0);
        }
        $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->postmeta} (post_id,meta_key,meta_value) VALUES " . implode(',', $metaRows), ...$metaArgs));
        $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->term_relationships} (object_id,term_taxonomy_id,term_order) VALUES " . implode(',', $relRows), ...$relArgs));
    }
    osh_check(
        'scale fixture products carry simple type, category and stock meta',
        (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_regular_price' AND post_id IN (SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_title LIKE %s)", $wpdb->esc_like($prefix) . '%')) === $scaleCount
    );

    $pausedRules = $wpdb->get_results("SELECT id, active FROM {$AR} WHERE active = 1") ?: [];
    $wpdb->query("UPDATE {$AR} SET active = 0 WHERE active = 1");
    $wpdb->insert($AR, [
        'name' => 'OSH Scale Rule ' . $suffix,
        'channel_key' => 'telegram',
        'category_id' => $termId,
        'operator' => 'lte',
        'threshold' => 1,
        'action' => 'notify',
        'active' => 1,
        'created_at' => current_time('mysql'),
    ]);
    $ruleId = (int) $wpdb->insert_id;
    if ($ruleId) {
        $ruleIds[] = $ruleId;
    }

    $autoTask = OSH_Tasks::enqueue('automation_rule', ['rule_id' => $ruleId], 0);
    if ($autoTask !== '') {
        $taskIds[] = $autoTask;
    }
    $firstAuto = $autoTask !== '' ? OSH_Tasks::process($autoTask, 100) : ['ok' => false];
    $autoRow = $autoTask !== '' ? OSH_Tasks::get($autoTask) : null;
    $autoPayload = $autoRow ? (json_decode((string) $autoRow->payload, true) ?: []) : [];
    osh_check(
        'automation task checkpoints after first bounded product page',
        $autoTask !== '' && !empty($firstAuto['ok']) && $autoRow && $autoRow->status === 'pending' && (int) $autoRow->processed === 100 && (int) ($autoPayload['scan_cursor'] ?? 0) > 0 && (int) ($autoPayload['matched'] ?? -1) === 0,
        [$firstAuto, $autoRow]
    );

    $drains = 0;
    $startedAt = microtime(true);
    do {
        $autoDrain = $autoTask !== '' ? OSH_Tasks::drain($autoTask, 160, 100, 60) : ['steps' => 0];
        $drains++;
        $autoRow = $autoTask !== '' ? OSH_Tasks::get($autoTask) : null;
    } while ($autoRow && $autoRow->status === 'pending' && $drains < 20 && (microtime(true) - $startedAt) < 240);
    $autoPayload = $autoRow ? (json_decode((string) $autoRow->payload, true) ?: []) : [];
    osh_check(
        'automation scans beyond 10,000 products without truncation',
        $autoRow && $autoRow->status === 'done' && (int) $autoRow->processed === $scaleCount && (int) $autoRow->success === 1 && (int) ($autoPayload['matched'] ?? -1) === 1 && count((array) ($autoPayload['details'] ?? [])) === 1,
        [$autoDrain ?? null, $autoRow, $autoPayload, $drains]
    );
    $notification = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$N} WHERE rule_id = %d ORDER BY id DESC LIMIT 1", $ruleId));
    osh_check(
        'automation match queues exactly one pending notification',
        $notification && (int) $notification->product_id === $targetId && $notification->status === 'pending' && (string) $notification->active_dedupe_key !== '' && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$N} WHERE rule_id = %d", $ruleId)) === 1,
        [$notification, $targetId]
    );

    $mails = [];
    $mailStub = static function ($pre, $atts) use (&$mails) {
        if ($pre !== null) {
            return $pre;
        }
        $mails[] = $atts;
        return true;
    };
    add_filter('pre_wp_mail', $mailStub, 10, 2);
    $delivery = OSH_Automation::drainNotificationQueue(20, 15);
    remove_filter('pre_wp_mail', $mailStub, 10);
    $notification = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$N} WHERE rule_id = %d ORDER BY id DESC LIMIT 1", $ruleId));
    $notifyAudit = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$A} WHERE action = 'automation_notify' AND object_id = %d AND id > %d ORDER BY id DESC LIMIT 1", $targetId, $auditMax));
    $notifyAuditDetails = $notifyAudit ? (json_decode((string) $notifyAudit->details, true) ?: []) : [];
    osh_check(
        'queued notification drains once with truthful transport acceptance',
        (int) $delivery['accepted'] === 1 && (int) $delivery['failed'] === 0 && count($mails) === 1 && $notification && $notification->status === 'accepted' && $notification->active_dedupe_key === null,
        [$delivery, $mails, $notification]
    );
    osh_check(
        'notification mail and audit preserve product/rule context and unknown delivery',
        count($mails) === 1 && str_contains((string) $mails[0]['subject'], $prefix . ($scaleCount - 1)) && str_contains((string) $mails[0]['message'], 'OSH Scale Rule ' . $suffix) && str_contains((string) $mails[0]['message'], 'موجودی فعلی: 1') && ($notifyAuditDetails['status'] ?? '') === 'accepted' && ($notifyAuditDetails['transport_accepted'] ?? false) === true && ($notifyAuditDetails['delivery_confirmed'] ?? false) === false,
        [$mails, $notifyAuditDetails]
    );
    OSH_Automation::clearNotificationCooldown($ruleId, $targetId);

    // 3. Campaign preview is bounded and explicit selections honour category filtering.
    $start = wp_date('Y-m-d H:i:s', time() - 3600);
    $end = wp_date('Y-m-d H:i:s', time() + 3600);
    $wpdb->insert($C, [
        'name' => 'OSH Scale Campaign ' . $suffix,
        'description' => '',
        'start_at' => $start,
        'end_at' => $end,
        'type' => 'percent',
        'amount' => 10,
        'round_to' => 1000,
        'channels' => 'woocommerce',
        'category_id' => $termId,
        'show_label' => 1,
        'show_strikethrough' => 1,
        'status' => 'draft',
        'created_at' => current_time('mysql'),
        'updated_at' => current_time('mysql'),
    ]);
    $previewCampaignId = (int) $wpdb->insert_id;
    if ($previewCampaignId) {
        $campaignIds[] = $previewCampaignId;
    }
    foreach (array_slice($scaleIds, 0, 2) as $selectedId) {
        $wpdb->insert($CM, ['campaign_id' => $previewCampaignId, 'product_id' => $selectedId, 'variation_id' => 0]);
    }
    $wpdb->insert($CM, ['campaign_id' => $previewCampaignId, 'product_id' => $outsideId, 'variation_id' => 0]);
    $previewCampaign = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$C} WHERE id = %d", $previewCampaignId));
    $previewPageSizeFilter = static fn () => 1;
    add_filter('osh_campaign_preview_page_size', $previewPageSizeFilter, 10, 1);
    $previewRows = OSH_Campaigns::preview($previewCampaign, 10);
    remove_filter('osh_campaign_preview_page_size', $previewPageSizeFilter, 10);
    $previewLabels = array_map(static fn ($row) => $row['label'], $previewRows);
    osh_check(
        'campaign preview streams bounded pages and rejects out-of-category selections',
        count($previewRows) === 2 && $previewLabels === [$prefix . '0', $prefix . '1'] && !in_array('OSH Scale Outside ' . $suffix, $previewLabels, true),
        $previewRows
    );
    osh_check(
        'campaign preview computes discounts from real base prices',
        count($previewRows) === 2 && abs((float) $previewRows[0]['base'] - 100000.0) < 0.01 && abs((float) $previewRows[0]['new'] - 90000.0) < 0.01 && $previewRows[0]['channel'] === 'woocommerce',
        $previewRows
    );

    // 4. Catch-up walks more campaigns than one page and closes every expired one.
    $campaignStart = wp_date('Y-m-d H:i:s', time() - 7200);
    $campaignEnd = wp_date('Y-m-d H:i:s', time() - 3600);
    $dueIds = [];
    for ($i = 0; $i < 55; $i++) {
        $wpdb->insert($C, [
            'name' => 'OSH Scale Due ' . $suffix . ' #' . $i,
            'description' => '',
            'start_at' => $campaignStart,
            'end_at' => $campaignEnd,
            'type' => 'percent',
            'amount' => 10,
            'round_to' => 1000,
            'channels' => 'woocommerce',
            'category_id' => 0,
            'show_label' => 1,
            'show_strikethrough' => 1,
            'status' => 'scheduled',
            'created_at' => current_time('mysql'),
            'updated_at' => current_time('mysql'),
        ]);
        $dueIds[] = (int) $wpdb->insert_id;
    }
    $campaignIds = array_merge($campaignIds, $dueIds);
    $catchupPageFilter = static fn () => 10;
    add_filter('osh_campaign_catchup_page_size', $catchupPageFilter, 10, 1);
    OSH_Plugin::catchUpCampaigns();
    remove_filter('osh_campaign_catchup_page_size', $catchupPageFilter, 10);
    $duePlaceholders = implode(',', array_fill(0, count($dueIds), '%d'));
    $endedCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$C} WHERE id IN ({$duePlaceholders}) AND status = 'COMPLETED'", ...$dueIds));
    $expiredAudit = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$A} WHERE action = 'campaign_catchup_expired' AND object_id IN ({$duePlaceholders}) AND id > %d", ...array_merge($dueIds, [$auditMax])));
    osh_check('catch-up closes all 55 expired campaigns across bounded pages', $endedCount === 55 && $expiredAudit === 55, [$endedCount, $expiredAudit]);
} finally {
    remove_all_filters('pre_wp_mail');
    remove_all_filters('osh_campaign_preview_page_size');
    remove_all_filters('osh_campaign_catchup_page_size');
    foreach ($pausedRules as $pausedRule) {
        $wpdb->update($AR, ['active' => (int) $pausedRule->active], ['id' => (int) $pausedRule->id]);
    }
    foreach ($taskIds as $taskId) {
        OSH_Tasks::cancel($taskId);
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_task', [$taskId], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_task', [$taskId]);
        $wpdb->delete($T, ['id' => $taskId]);
    }
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('osh_automation_notifications', [], 'omniseller-hub');
    }
    foreach ($ruleIds as $ruleId) {
        $wpdb->delete($N, ['rule_id' => $ruleId]);
        $wpdb->delete($AR, ['id' => $ruleId]);
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", '_transient_osh_n_' . $ruleId . '_%', '_transient_timeout_osh_n_' . $ruleId . '_%'));
    }
    $synthBatchId = 'phase4_scale_' . $suffix;
    $wpdb->delete($H, ['batch_id' => $synthBatchId]);
    $wpdb->query($wpdb->prepare("DELETE FROM {$CP} WHERE product_id BETWEEN %d AND %d", $synthBase, $synthBase + $synthCount - 1));
    if (!$scaleIds) {
        $scaleIds = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_title LIKE %s ORDER BY ID ASC",
            $wpdb->esc_like($prefix) . '%'
        )));
    }
    foreach (array_chunk($scaleIds, 500) as $idChunk) {
        $placeholders = implode(',', array_fill(0, count($idChunk), '%d'));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$placeholders})", ...$idChunk));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$placeholders})", ...$idChunk));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID IN ({$placeholders})", ...$idChunk));
    }
    if ($outsideId) {
        $outside = wc_get_product($outsideId);
        if ($outside) {
            $outside->delete(true);
        } else {
            wp_delete_post($outsideId, true);
        }
    }
    if ($termId) {
        wp_delete_term($termId, 'product_cat');
    }
    if ($campaignIds) {
        $campaignIds = array_values(array_unique(array_filter($campaignIds)));
        foreach (array_chunk($campaignIds, 200) as $idChunk) {
            $placeholders = implode(',', array_fill(0, count($idChunk), '%d'));
            $wpdb->query($wpdb->prepare("DELETE FROM {$CM} WHERE campaign_id IN ({$placeholders})", ...$idChunk));
            $wpdb->query($wpdb->prepare("DELETE FROM {$C} WHERE id IN ({$placeholders})", ...$idChunk));
        }
    }
    $wpdb->query($wpdb->prepare("DELETE FROM {$A} WHERE id > %d", $auditMax));
    delete_transient('osh_blocked_campaign_retry');
}
osh_summary();
