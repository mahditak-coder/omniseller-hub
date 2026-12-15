<?php
/**
 * Uninstall policy: the default keeps data, and the opt-in list covers every table.
 * The destructive branch is intentionally not run here.
 */
require_once __DIR__ . '/bootstrap.php';

global $wpdb;
$tablesBefore = count($wpdb->get_col("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'wp_osh_%'"));
$saved = get_option('osh_delete_data_on_uninstall');
update_option('osh_delete_data_on_uninstall', 'no', false);
$optionsBefore = count($wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'osh_%'"));
if (!defined('WP_UNINSTALL_PLUGIN')) {
    define('WP_UNINSTALL_PLUGIN', true);
}
include OSH_DIR . 'uninstall.php';
$tablesAfter = count($wpdb->get_col("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'wp_osh_%'"));
$optionsAfter = count($wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'osh_%'"));
osh_check('default uninstall keeps every table', $tablesAfter === $tablesBefore, [$tablesBefore, $tablesAfter]);
osh_check('default uninstall keeps every option', $optionsAfter === $optionsBefore, [$optionsBefore, $optionsAfter]);
if ($saved === false) {
    delete_option('osh_delete_data_on_uninstall');
} else {
    update_option('osh_delete_data_on_uninstall', $saved, false);
}

// Static completeness: each declared table must be in the opt-in drop list.
$main = (string) file_get_contents(OSH_DIR . 'omniseller-hub.php');
$uninstall = (string) file_get_contents(OSH_DIR . 'uninstall.php');
preg_match_all('/CREATE TABLE \{\$p\}([a-z_]+)/', $main, $matches);
$declared = array_values(array_unique($matches[1]));
$missing = array_values(array_filter($declared, fn ($table) => !str_contains($uninstall, "'{$table}'")));
osh_check('every declared table is in the uninstall list', $missing === [], $missing);
foreach (['osh_db_version', 'osh_upgrade_failure', 'osh_last_reconcile', 'osh_delete_data_on_uninstall', 'osh_campaign_ownership_policies', 'osh_telegram_verification', 'osh_torob_feed_enabled'] as $option) {
    osh_check("uninstall handles {$option}", str_contains($uninstall, "'{$option}'"));
}
osh_check('uninstall cleans Action Scheduler hooks for the plugin group', str_contains($uninstall, "as_unschedule_all_actions") && str_contains($uninstall, "osh_campaign_catchup") && str_contains($uninstall, "osh_process_job"));
osh_check('uninstall cleans plugin transients', str_contains($uninstall, "_transient_osh_") && str_contains($uninstall, "_site_transient_osh_"));
$mainSource = (string) file_get_contents(OSH_DIR . 'omniseller-hub.php');
osh_check('plugin registers a deactivation cleanup hook', str_contains($mainSource, "register_deactivation_hook(OSH_FILE, [OSH_Plugin::class, 'deactivate'])") && str_contains($mainSource, 'function deactivate(): void'));
osh_check('deactivation preserves durable store options', !str_contains(substr($mainSource, strpos($mainSource, 'public static function deactivate'), 500), 'delete_option'));

osh_summary();
