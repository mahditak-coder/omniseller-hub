<?php
/** RC remediation P1 (CD-12): bounded catalog/reconcile queries and indexed dashboard query review. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$mainSource = (string) file_get_contents(OSH_DIR . 'includes/class-osh-admin-products.php');
$uiSource = (string) file_get_contents(OSH_DIR . 'includes/class-osh-admin-ui.php');
$allSources = (string) file_get_contents(OSH_DIR . 'omniseller-hub.php');
foreach (glob(OSH_DIR . 'includes/*.php') ?: [] as $sourceFile) { $allSources .= (string) file_get_contents($sourceFile); }
$campaignSource = (string) file_get_contents(OSH_DIR . 'includes/class-osh-campaigns.php');
$inventorySource = (string) file_get_contents(OSH_DIR . 'includes/class-osh-inventory.php');

// Admin pickers load one bounded page and use AJAX search instead of the whole catalog.
$picker = osh_method_body($mainSource, 'pickerProducts') ?? '';
$pickerAjax = osh_method_body($mainSource, 'ajaxProductSearch') ?? '';
osh_check('admin product pickers are bounded, paginated and keep searchable selectors', $picker !== '' && str_contains($picker, "'paginate' => true") && str_contains($allSources, 'data-osh-filter-select') && !preg_match("/'limit'\s*=>\s*-1/", $mainSource), substr_count($mainSource, "'limit' => -1"));
osh_check('AJAX product search verifies nonce and capability and caps results', str_contains($pickerAjax, 'check_ajax_referer') && str_contains($pickerAjax, 'current_user_can') && str_contains($pickerAjax, 'osh_admin_picker_search_limit'), $pickerAjax === '' ? 'missing' : 'ok');
osh_check('pricing catalog table stays paginated instead of unbounded', str_contains($mainSource, "'paginate' => true") && str_contains($mainSource, 'catalog_page'), 'catalog pagination missing');
$targets = osh_method_body($campaignSource, 'targetKeys') ?? '';
osh_check('campaign target expansion is paginated with a page cap filter', str_contains($targets, "'paginate' => true") && str_contains($targets, 'osh_campaign_max_target_pages') && !preg_match("/'limit'\\s*=>\\s*-1/", $targets));
$reconcile = osh_method_body($inventorySource, 'reconcile') ?? '';
osh_check('inventory reconcile paginates stock ids and reservation candidates by cursor', str_contains($reconcile, 'osh_reconcile_page_size') && substr_count($reconcile, 'LIMIT %d') >= 2 && str_contains($reconcile, 'post_id > %d') && str_contains($reconcile, 'i.id > %d') && !str_contains($reconcile, 'get_col("SELECT post_id'));
osh_check('dashboard uses the product lookup table for out-of-stock counts with a bounded fallback', str_contains($uiSource, 'wc_product_meta_lookup') && str_contains($uiSource, 'osh_dashboard_count_max_pages'));

$inventory = OSH_Plugin::table('inventory');
$ledger = OSH_Plugin::table('stock_ledger');
$product = osh_make_product(['stock' => 4]);
$productId = $product->get_id();
$maxLedgerId = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$ledger}");
add_filter('osh_reconcile_page_size', $smallPage = static fn () => 1);
try {
    $wpdb->update($inventory, ['reserved' => 2, 'updated_at' => current_time('mysql')], ['product_id' => $productId, 'variation_id' => 0, 'warehouse' => 'main'], ['%d', '%s'], ['%d']);
    $report = OSH_Inventory::reconcile();
    $reserved = (int) $wpdb->get_var($wpdb->prepare("SELECT reserved FROM {$inventory} WHERE product_id = %d AND variation_id = 0 AND warehouse = 'main'", $productId));
    osh_check('paginated reconcile repairs divergent reserved counters without errors', ($report['reserved_fixed'] ?? 0) >= 1 && ($report['errors'] ?? 1) === 0 && ($report['products'] ?? 0) >= 1 && $reserved === 0, $report);
    $repairLedger = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$ledger} WHERE product_id = %d AND event = 'repair'", $productId));
    osh_check('reconcile records a repair ledger movement', $repairLedger >= 1, $repairLedger);
} finally {
    remove_filter('osh_reconcile_page_size', $smallPage);
    $wpdb->delete($inventory, ['product_id' => $productId, 'variation_id' => 0, 'warehouse' => 'main']);
    $wpdb->query($wpdb->prepare("DELETE FROM {$ledger} WHERE id > %d", $maxLedgerId));
    $product->delete(true);
}
osh_summary();
