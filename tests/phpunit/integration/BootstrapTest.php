<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

use WP_UnitTestCase;

final class BootstrapTest extends WP_UnitTestCase
{
    public function test_plugin_and_woocommerce_are_loaded(): void
    {
        $this->assertTrue(class_exists('OSH_Plugin'));
        $this->assertTrue(class_exists('WooCommerce'));
        $this->assertTrue(function_exists('wc_get_product'));
    }

    public function test_plugin_schema_is_installed(): void
    {
        global $wpdb;
        $table = \OSH_Plugin::table('channels');
        $this->assertSame($table, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)));
        $this->assertSame(\OSH_Upgrades::VERSION, get_option('osh_db_version'));
    }
}
