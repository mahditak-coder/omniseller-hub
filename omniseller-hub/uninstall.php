<?php
/**
 * Uninstall policy: keeps all data unless the store owner explicitly opted in
 * to deletion from the OmniSeller Hub dashboard. When opted in, removes plugin
 * tables, options, transients and plugin-group Action Scheduler actions.
 *
 * @package OmniSellerHub
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (get_option('osh_delete_data_on_uninstall') !== 'yes') {
    return; // customer data belongs to the customer
}

$oshHooks = ['osh_process_batch', 'osh_process_task', 'osh_campaign_start', 'osh_campaign_end', 'osh_campaign_catchup', 'osh_run_automation', 'osh_process_job', 'osh_automation_notifications'];

$oshUninstallSite = static function () use ($oshHooks): void {
    global $wpdb;

    // Unschedule plugin actions via API when Action Scheduler is loaded.
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('', [], 'omniseller-hub');
    }
    // Also clear WordPress-cron fallback events when Action Scheduler is absent.
    foreach ($oshHooks as $oshHook) {
        if (function_exists('wp_unschedule_hook')) {
            wp_unschedule_hook($oshHook);
        }
        wp_clear_scheduled_hook($oshHook);
    }

    // Also remove them directly from Action Scheduler tables when AS is not loaded.
    $oshActions = $wpdb->prefix . 'actionscheduler_actions';
    $oshGroups = $wpdb->prefix . 'actionscheduler_groups';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $oshActions)) === $oshActions) {
        $oshPlaceholders = implode(',', array_fill(0, count($oshHooks), '%s'));
        $oshGroupIds = [];
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $oshGroups)) === $oshGroups) {
            $oshGroupIds = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT group_id FROM {$oshGroups} WHERE slug = %s", 'omniseller-hub')));
        }
        $oshWhere = "hook IN ({$oshPlaceholders})";
        $oshArgs = $oshHooks;
        if ($oshGroupIds) {
            $oshWhere .= ' OR group_id IN (' . implode(',', array_fill(0, count($oshGroupIds), '%d')) . ')';
            $oshArgs = array_merge($oshArgs, $oshGroupIds);
        }
        $oshActionIds = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT action_id FROM {$oshActions} WHERE {$oshWhere}", ...$oshArgs)));
        if ($oshActionIds) {
            $oshIdPlaceholders = implode(',', array_fill(0, count($oshActionIds), '%d'));
            $oshLogs = $wpdb->prefix . 'actionscheduler_logs';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $oshLogs)) === $oshLogs) {
                $wpdb->query($wpdb->prepare("DELETE FROM {$oshLogs} WHERE action_id IN ({$oshIdPlaceholders})", ...$oshActionIds));
            }
            $wpdb->query($wpdb->prepare("DELETE FROM {$oshActions} WHERE action_id IN ({$oshIdPlaceholders})", ...$oshActionIds));
        }
    }

    foreach (['channels', 'audit', 'jobs', 'inventory', 'reservations', 'stock_ledger', 'price_rules', 'channel_prices', 'price_history', 'rules', 'campaigns', 'campaign_products', 'campaign_announcements', 'campaign_announcement_parts', 'batches', 'batch_items', 'tasks', 'notifications', 'market_rates', 'product_market', 'channel_allocations', 'channel_product_state', 'templates'] as $table) {
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}osh_{$table}");
    }
    foreach (['osh_db_version', 'osh_upgrade_failure', 'osh_last_reconcile', 'osh_last_price_batch', 'osh_last_batch_id', 'osh_last_channel_batch_id', 'osh_currency_rates', 'osh_automation_interval', 'osh_delete_data_on_uninstall', 'osh_campaign_ownership_policies', 'osh_telegram_verification', 'osh_bale_verification', 'osh_last_channel_owner_backfill', 'osh_legacy_ambiguous_jobs_marked', 'osh_template_cta', 'osh_template_default_telegram', 'osh_template_default_bale', 'osh_auto_publish_new_telegram', 'osh_auto_publish_new_bale', 'osh_allow_private_links', 'osh_campaign_announcement_policy', 'osh_locale', 'osh_legacy_secrets_cleaned'] as $option) {
        delete_option($option);
    }
    // Catch any future plugin option automatically as well.
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('osh_') . '%'));
    // Product-level template choices, per-product captions and attribution meta.
    $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_osh\\_%'");
    $oshOrderMeta = $wpdb->prefix . 'wc_orders_meta';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $oshOrderMeta)) === $oshOrderMeta) {
        $wpdb->query("DELETE FROM {$oshOrderMeta} WHERE meta_key LIKE '\\_osh\\_%'");
    }
    foreach (['_transient_osh_', '_transient_timeout_osh_', '_site_transient_osh_', '_site_transient_timeout_osh_'] as $oshPrefix) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($oshPrefix) . '%'));
    }
};

if (is_multisite() && function_exists('get_sites')) {
    foreach ((array) get_sites(['fields' => 'ids', 'number' => 0]) as $oshBlogId) {
        switch_to_blog((int) $oshBlogId);
        $oshUninstallSite();
        restore_current_blog();
    }
} else {
    $oshUninstallSite();
}
