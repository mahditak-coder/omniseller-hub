<?php
/** Channel allocation caps and publish guards. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();

global $wpdb;
$product = osh_make_product(['stock' => 10]);
$other = osh_make_product(['stock' => 4]);
$pid = $product->get_id();
$allocations = OSH_Plugin::table('channel_allocations');
$prices = OSH_Plugin::table('channel_prices');
try {
    osh_check('sellable stock is read from the main row', OSH_Allocations::physical($pid, 0) === 10, OSH_Allocations::physical($pid, 0));
    $a = OSH_Allocations::set($pid, 0, 'telegram', 3);
    $b = OSH_Allocations::set($pid, 0, 'torob', 2);
    osh_check('two channels can share stock', !empty($a['ok']) && !empty($b['ok']), [$a, $b]);
    $over = OSH_Allocations::set($pid, 0, 'woocommerce', 6);
    osh_check('the sum cannot exceed sellable stock', empty($over['ok']) && str_contains((string) $over['error'], 'بیشتر'), $over);
    osh_check('negative share is rejected', empty(OSH_Allocations::set($pid, 0, 'telegram', -1)['ok']));
    osh_check('unknown channel is rejected', empty(OSH_Allocations::set($pid, 0, 'not_a_channel', 1)['ok']));
    osh_check('available returns the share', OSH_Allocations::available($pid, 0, 'telegram') === 3, OSH_Allocations::available($pid, 0, 'telegram'));
    osh_check('no rows means unrestricted', OSH_Allocations::available($other->get_id(), 0, 'telegram') === null);

    $wpdb->replace($prices, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 10000, 'rule_id' => 0, 'updated_at' => current_time('mysql')]);
    $wpdb->update($allocations, ['allocated' => 0], ['product_id' => $pid, 'channel_key' => 'telegram']);
    $blocked = OSH_Plugin::canPublish($pid, 'telegram');
    osh_check('zero share blocks publishing', empty($blocked['ok']) && str_contains((string) $blocked['reason'], 'سهم'), $blocked);
    $wpdb->update($allocations, ['allocated' => 3], ['product_id' => $pid, 'channel_key' => 'telegram']);
    $allowed = OSH_Plugin::canPublish($pid, 'telegram');
    osh_check('valid share allows publishing', !empty($allowed['ok']), $allowed);
    $wpdb->update($allocations, ['allocated' => 99], ['product_id' => $pid, 'channel_key' => 'telegram']);
    $overPublish = OSH_Plugin::canPublish($pid, 'telegram');
    osh_check('a share above stock blocks publishing', empty($overPublish['ok']) && str_contains((string) $overPublish['reason'], 'بیشتر'), $overPublish);
    $conflicts = array_filter(OSH_Allocations::conflicts(), fn ($row) => (int) $row->product_id === $pid);
    osh_check('over-allocation is reported', (bool) $conflicts);
} finally {
    $wpdb->delete($allocations, ['product_id' => $pid]);
    $wpdb->delete($prices, ['product_id' => $pid, 'channel_key' => 'telegram']);
    $product->delete(true);
    $other->delete(true);
}
osh_summary();
