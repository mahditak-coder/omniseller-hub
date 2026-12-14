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
foreach (['osh_db_version', 'osh_upgrade_failure', 'osh_last_reconcile', 'osh_delete_data_on_uninstall'] as $option) {
    osh_check("uninstall handles {$option}", str_contains($uninstall, "'{$option}'"));
}

osh_summary();
