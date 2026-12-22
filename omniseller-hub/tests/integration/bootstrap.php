<?php
/**
 * Shared bootstrap for integration tests.
 *
 * These tests write to the database, so they only run through WP-CLI in a
 * disposable WordPress installation whose database name contains
 * test/qa/sandbox/ci, and only with OSH_TEST_ALLOW_WRITE=1.
 *
 *   wp eval-file tests/integration/test-orders.php --path=/path/to/wordpress
 */

if (!defined('ABSPATH')) {
    fwrite(STDERR, "Run through WordPress: wp eval-file <test> --path=<wordpress>\n");
    exit(2);
}
if (!class_exists('OSH_Plugin')) {
    fwrite(STDERR, "OmniSeller Hub is not active in this WordPress installation.\n");
    exit(3);
}
if (!defined('OSH_TESTING')) {
    define('OSH_TESTING', true);
}

$osh_db_name = defined('DB_NAME') ? (string) DB_NAME : '';
if (!preg_match('/(test|qa|sandbox|ci)/i', $osh_db_name)) {
    fwrite(STDERR, "Refusing to write to database '{$osh_db_name}': its name must contain test, qa, sandbox or ci.\n");
    exit(4);
}
if (getenv('OSH_TEST_ALLOW_WRITE') !== '1') {
    fwrite(STDERR, "Refusing to write: set OSH_TEST_ALLOW_WRITE=1 for a disposable database.\n");
    exit(5);
}

// Disposable QA databases run on a local URL (127.0.0.1). The explicit QA
// switch is required by the public-link gate; production defaults remain off.
update_option('osh_allow_private_links', 'yes', false);

$GLOBALS['osh_test'] = ['checks' => 0, 'failures' => 0];

function osh_check(string $name, bool $ok, $detail = null): void
{
    $GLOBALS['osh_test']['checks']++;
    if ($ok) {
        echo "PASS {$name}\n";
        return;
    }
    $GLOBALS['osh_test']['failures']++;
    $suffix = $detail === null ? '' : ' :: ' . mb_substr(is_string($detail) ? $detail : wp_json_encode($detail, JSON_UNESCAPED_UNICODE), 0, 400);
    echo "FAIL {$name}{$suffix}\n";
}

function osh_summary(): void
{
    $state = $GLOBALS['osh_test'];
    echo "\n{$state['checks']} checks, {$state['failures']} failures\n";
    exit($state['failures'] === 0 ? 0 : 1);
}

function osh_require_woocommerce(): void
{
    if (!class_exists('WooCommerce') || !function_exists('wc_get_product')) {
        fwrite(STDERR, "WooCommerce is required for this suite.\n");
        exit(6);
    }
}

function osh_hpos_enabled(): bool
{
    return class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')
        && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
}

/** Creates a real simple product and returns it. */
function osh_make_product(array $args = []): WC_Product
{
    $product = new WC_Product_Simple();
    $product->set_name($args['name'] ?? 'OSH Test ' . wp_generate_password(5, false));
    $product->set_regular_price((string) ($args['regular_price'] ?? 100000));
    $product->set_manage_stock(true);
    $product->set_stock_quantity((int) ($args['stock'] ?? 10));
    $product->set_status('publish');
    $product->save();
    OSH_Inventory::reconcileItem($product->get_id());
    return $product;
}

/** Creates a real variable product with two stock-managed variations. */
function osh_make_variable_product(array $stocks = [5, 7]): WC_Product
{
    $parent = new WC_Product_Variable();
    $parent->set_name('OSH Variable ' . wp_generate_password(5, false));
    $parent->set_status('publish');
    $parent->save();
    foreach ($stocks as $index => $stock) {
        $variation = new WC_Product_Variation();
        $variation->set_parent_id($parent->get_id());
        $variation->set_name('Variation ' . ($index + 1));
        $variation->set_regular_price((string) (100000 + $index * 1000));
        $variation->set_manage_stock(true);
        $variation->set_stock_quantity((int) $stock);
        $variation->save();
    }
    WC_Product_Variable::sync($parent->get_id());
    foreach (wc_get_product($parent->get_id())->get_children() as $variationId) {
        OSH_Inventory::reconcileItem($parent->get_id(), (int) $variationId);
    }
    return wc_get_product($parent->get_id());
}

function osh_delete_order(?WC_Order $order): void
{
    if (!$order) {
        return;
    }
    $order = wc_get_order($order->get_id());
    if (!$order) {
        return;
    }
    foreach ($order->get_refunds() as $refund) {
        $refund->delete(true);
    }
    if (!in_array($order->get_status(), ['cancelled', 'refunded'], true)) {
        $order->update_status('cancelled');
    }
    $order->delete(true);
}

/**
 * Runs an admin-post handler and captures its final redirect instead of exiting.
 * Throwing from the WordPress redirect filter unwinds before the handler's exit().
 *
 * @return array{url:string, page:string, notice:string, type:string}
 */
function osh_capture_redirect(callable $handler): array
{
    $captured = ['url' => ''];
    $filter = static function ($location) use (&$captured) {
        $captured['url'] = (string) $location;
        throw new RuntimeException('osh_test_redirect');
    };
    add_filter('wp_redirect', $filter, 1);
    try {
        $handler();
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() !== 'osh_test_redirect') {
            throw $exception;
        }
    } finally {
        remove_filter('wp_redirect', $filter, 1);
    }
    $query = (string) parse_url($captured['url'], PHP_URL_QUERY);
    parse_str($query, $args);
    $notice = isset($args['osh_notice']) ? (string) $args['osh_notice'] : '';
    if (str_contains($notice, '%')) {
        $notice = rawurldecode($notice);
    }
    return [
        'url' => $captured['url'],
        'page' => isset($args['page']) ? (string) $args['page'] : '',
        'notice' => $notice,
        'type' => isset($args['osh_type']) ? (string) $args['osh_type'] : '',
    ];
}

/** Invokes an admin-post handler with a temporary POST/REQUEST payload. */
function osh_post(callable $handler, array $payload): array
{
    $oldPost = $_POST;
    $oldRequest = $_REQUEST;
    $_POST = $payload;
    $_REQUEST = $payload;
    try {
        return osh_capture_redirect($handler);
    } finally {
        $_POST = $oldPost;
        $_REQUEST = $oldRequest;
    }
}

/** Extracts a method body from a PHP source file by brace matching. */
function osh_method_body(string $source, string $method): ?string
{
    if (!preg_match('/function\s+' . preg_quote($method, '/') . '\s*\([^)]*\)[^{]*\{/', $source, $match, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    $start = $match[0][1] + strlen($match[0][0]);
    $depth = 1;
    for ($i = $start; $i < strlen($source); $i++) {
        if ($source[$i] === '{') {
            $depth++;
        } elseif ($source[$i] === '}') {
            $depth--;
            if ($depth === 0) {
                return substr($source, $start, $i - $start);
            }
        }
    }
    return null;
}
