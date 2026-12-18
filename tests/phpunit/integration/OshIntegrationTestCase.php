<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

use RuntimeException;
use WC_Order;
use WC_Product;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_UnitTestCase;

/**
 * Shared helpers for WordPress + WooCommerce integration tests.
 *
 * Tests create their own fixtures and clean them up in finally blocks so they
 * can also run against a disposable installation that already holds data.
 */
abstract class OshIntegrationTestCase extends WP_UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        wp_set_current_user(1);
        remove_all_filters('pre_http_request');
        remove_all_filters('pre_wp_mail');
        remove_all_filters('wp_die_handler');
        parent::tearDown();
    }

    /** Creates a real simple product and reconciles its central stock row. */
    protected function makeProduct(array $args = []): WC_Product
    {
        $product = new WC_Product_Simple();
        $product->set_name($args['name'] ?? 'OSH PHPUnit ' . wp_generate_password(5, false));
        $product->set_regular_price((string) ($args['regular_price'] ?? 100000));
        $product->set_manage_stock(true);
        $product->set_stock_quantity((int) ($args['stock'] ?? 10));
        $product->set_status('publish');
        $product->save();
        \OSH_Inventory::reconcileItem($product->get_id());
        return $product;
    }

    /** Creates a real variable product with two stock-managed variations. */
    protected function makeVariableProduct(array $stocks = [5, 7]): WC_Product
    {
        $parent = new WC_Product_Variable();
        $parent->set_name('OSH PHPUnit Variable ' . wp_generate_password(5, false));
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
            \OSH_Inventory::reconcileItem($parent->get_id(), (int) $variationId);
        }
        return wc_get_product($parent->get_id());
    }

    /** Deletes an order including refunds, using WooCommerce APIs. */
    protected function deleteOrder(?WC_Order $order): void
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
     *
     * @return array{url:string, page:string, notice:string, type:string}
     */
    protected function captureRedirect(callable $handler): array
    {
        $captured = ['url' => ''];
        $filter = static function ($location) use (&$captured): never {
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
    protected function post(callable $handler, array $payload): array
    {
        $oldPost = $_POST;
        $oldRequest = $_REQUEST;
        $_POST = $payload;
        $_REQUEST = $payload;
        try {
            return $this->captureRedirect($handler);
        } finally {
            $_POST = $oldPost;
            $_REQUEST = $oldRequest;
        }
    }

    /**
     * Invokes a guarded handler with a user id and captures wp_die() as a denial.
     *
     * @return array{0:bool, 1:string, 2:?string} denied, die status, redirect url
     */
    protected function invokeGuarded(callable $handler, array $payload, int $userId): array
    {
        $oldPost = $_POST;
        $oldRequest = $_REQUEST;
        $_POST = $payload;
        $_REQUEST = $payload;
        $oldUser = get_current_user_id();
        wp_set_current_user($userId);
        $redirect = '';
        $die = static function (): callable {
            return static function ($message, $title = '', $args = []): never {
                throw new RuntimeException('wp_die:' . (string) ($args['response'] ?? 0));
            };
        };
        $redirectFilter = static function ($location) use (&$redirect): never {
            $redirect = (string) $location;
            throw new RuntimeException('osh_test_redirect');
        };
        add_filter('wp_die_handler', $die);
        add_filter('wp_redirect', $redirectFilter, 1);
        $denied = false;
        $status = '';
        try {
            $handler();
        } catch (RuntimeException $error) {
            if (str_starts_with($error->getMessage(), 'wp_die:')) {
                $denied = true;
                $status = $error->getMessage();
            } elseif ($error->getMessage() !== 'osh_test_redirect') {
                throw $error;
            }
        } finally {
            remove_filter('wp_die_handler', $die);
            remove_filter('wp_redirect', $redirectFilter, 1);
            $_POST = $oldPost;
            $_REQUEST = $oldRequest;
            wp_set_current_user($oldUser);
        }
        return [$denied, $status, $redirect];
    }

    /** Extracts a method body from PHP source by brace matching. */
    protected function methodBody(string $source, string $method): ?string
    {
        if (!preg_match('/function\s+' . preg_quote($method, '/') . '\s*\([^)]*\)[^{]*\{/', $source, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $start = (int) $match[0][1];
        $open = strpos($source, '{', $start);
        if ($open === false) {
            return null;
        }
        $depth = 0;
        $length = strlen($source);
        for ($i = $open; $i < $length; $i++) {
            $char = $source[$i];
            if ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($source, $start, $i - $start + 1);
                }
            }
        }
        return null;
    }

    /** Saves channel configuration so a test can restore it in finally. */
    protected function channelSnapshot(string $key): array
    {
        $row = \OSH_Plugin::channel($key);
        return [
            'settings' => $row ? (json_decode((string) $row->settings, true) ?: []) : [],
            'status' => $row->status ?? 'inactive',
        ];
    }

    protected function restoreChannel(string $key, array $snapshot): void
    {
        \OSH_Plugin::updateChannel($key, $snapshot['settings'], $snapshot['status']);
    }

    protected function configureChannel(string $key, string $token, string $chat, string $status = 'active'): void
    {
        \OSH_Plugin::updateChannel($key, [
            'token' => \OSH_Plugin::encrypt($token),
            'chat_id' => $chat,
            'stock_action' => 'update',
        ], $status);
    }

    /** Cancels scheduled events and removes a channel job fixture. */
    protected function deleteJobRow(int $jobId): void
    {
        global $wpdb;
        if ($jobId <= 0) {
            return;
        }
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_job', [$jobId], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_job', [$jobId]);
        $wpdb->delete(\OSH_Plugin::table('jobs'), ['id' => $jobId]);
    }

    /** Cleans a task and any scheduled action tied to it. */
    protected function deleteTaskRow(string $taskId): void
    {
        global $wpdb;
        if ($taskId === '') {
            return;
        }
        \OSH_Tasks::cancel($taskId);
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_task', [$taskId], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_task', [$taskId]);
        $wpdb->delete(\OSH_Plugin::table('tasks'), ['id' => $taskId]);
    }

    /** Removes a product through WooCommerce. */
    protected function deleteProduct(int $productId): void
    {
        if ($productId <= 0) {
            return;
        }
        $product = wc_get_product($productId);
        if ($product) {
            $product->delete(true);
        }
    }
}
