<?php
/**
 * Uninstall policy: keeps all data unless the store owner explicitly opted in
 * to deletion from the OmniSeller Hub dashboard.
 *
 * @package OmniSellerHub
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (get_option('osh_delete_data_on_uninstall') !== 'yes') {
    return; // customer data belongs to the customer
}

global $wpdb;
foreach (['channels', 'audit', 'jobs', 'inventory', 'reservations', 'stock_ledger', 'price_rules', 'channel_prices', 'price_history', 'rules', 'campaigns', 'campaign_products', 'batches', 'batch_items', 'market_rates', 'product_market', 'channel_allocations', 'channel_product_state'] as $table) {
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}osh_{$table}");
}
foreach (['osh_db_version', 'osh_upgrade_failure', 'osh_last_reconcile', 'osh_feed_key', 'osh_feed_last_build', 'osh_feed_last_pages', 'osh_feed_last_items', 'osh_last_price_batch', 'osh_last_batch_id', 'osh_last_channel_batch_id', 'osh_currency_rates', 'osh_automation_interval', 'osh_delete_data_on_uninstall'] as $option) {
    delete_option($option);
}
