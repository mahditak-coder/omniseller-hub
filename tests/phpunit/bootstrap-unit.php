<?php
/**
 * Unit test bootstrap (no WordPress runtime required).
 *
 * Run with: composer test:unit
 */

if (!defined('OSH_TESTING')) {
    define('OSH_TESTING', true);
}

$root = dirname(__DIR__, 2);
$plugin = $root . '/omniseller-hub';

if (!is_readable($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "Run `composer install` before running PHPUnit.\n");
    exit(2);
}

require_once $root . '/vendor/autoload.php';

// Some plugin classes guard on ABSPATH even for pure-logic unit tests.
if (!defined('ABSPATH')) {
    define('ABSPATH', $root . '/tests/phpunit/');
}

require_once $plugin . '/includes/class-osh-pricing.php';
require_once $plugin . '/includes/class-osh-automation.php';
require_once $plugin . '/includes/class-osh-reports.php';
require_once $plugin . '/includes/class-osh-utils.php';
require_once $plugin . '/includes/class-osh-templates.php';
require_once $plugin . '/includes/class-osh-media.php';
