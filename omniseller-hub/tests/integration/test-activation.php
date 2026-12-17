<?php
/** Activation state, schema and channel seeds. */
require_once __DIR__ . '/bootstrap.php';

global $wpdb;
$tables = ['channels', 'audit', 'jobs', 'inventory', 'channel_allocations', 'campaigns', 'campaign_products', 'batches', 'batch_items', 'market_rates', 'product_market', 'price_history', 'reservations', 'price_rules', 'channel_prices', 'rules'];
foreach ($tables as $table) {
    $name = $wpdb->prefix . 'osh_' . $table;
    osh_check("table {$table} exists", $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $name)) === $name);
}
$engine = $wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->prefix . 'osh_inventory'));
osh_check('inventory uses InnoDB', strtolower((string) $engine) === 'innodb', $engine);
osh_check('database version is checkpointed', get_option('osh_db_version') === OSH_Upgrades::VERSION, [get_option('osh_db_version'), OSH_Upgrades::VERSION]);
osh_check('no upgrade failure is recorded', !get_option('osh_upgrade_failure'));
$seeded = (int) $wpdb->get_var("SELECT COUNT(*) FROM " . OSH_Plugin::table('channels') . " WHERE channel_key IN ('woocommerce','telegram','bale')");
osh_check('core channels are seeded', $seeded === 3, $seeded);
osh_check('retired channel is not seeded', OSH_Plugin::channel('torob') === null);
osh_check('Bale channel is seeded and registered', OSH_Plugin::channel('bale') !== null && OSH_Connector_Registry::get('bale') !== null);
osh_check('plugin is active', function_exists('is_plugin_active') && is_plugin_active('omniseller-hub/omniseller-hub.php'));

if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
    $compat = \Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_plugins_for_feature('custom_order_tables');
    osh_check('HPOS compatibility is declared', in_array('omniseller-hub/omniseller-hub.php', $compat['compatible'] ?? [], true), $compat);
} else {
    osh_check('HPOS compatibility is declared', false, 'FeaturesUtil missing');
}

osh_summary();
