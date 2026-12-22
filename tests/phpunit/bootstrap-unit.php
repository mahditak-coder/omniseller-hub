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

// Minimal WordPress i18n shims so pure-logic classes can be tested without core.
// The plugin's source language is Persian, so returning the original string
// matches the default fa_IR runtime behavior.
if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string { return $text; }
}
if (!function_exists('_e')) {
    function _e(string $text, string $domain = 'default'): void { echo $text; }
}
if (!function_exists('esc_html__')) {
    function esc_html__(string $text, string $domain = 'default'): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('esc_attr__')) {
    function esc_attr__(string $text, string $domain = 'default'): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('esc_attr')) {
    function esc_attr(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
}

require_once $plugin . '/includes/class-osh-pricing.php';
require_once $plugin . '/includes/class-osh-automation.php';
require_once $plugin . '/includes/class-osh-reports.php';
require_once $plugin . '/includes/class-osh-utils.php';
require_once $plugin . '/includes/class-osh-templates.php';
require_once $plugin . '/includes/class-osh-media.php';
