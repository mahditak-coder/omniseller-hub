<?php
/**
 * WordPress PHPUnit integration bootstrap.
 *
 * Uses the real WordPress test suite (wp-phpunit/wp-phpunit) against a
 * disposable WordPress + WooCommerce installation. Configure with:
 *
 *   OSH_TEST_WP_CORE_DIR=/path/to/disposable/wordpress
 *   OSH_TEST_DB_NAME=osh_phpunit_test
 *   OSH_TEST_DB_USER=root
 *   OSH_TEST_DB_PASSWORD=
 *   OSH_TEST_DB_HOST=127.0.0.1
 *
 * The database name must contain test, qa, sandbox or ci. A wp-tests config
 * file is generated in the system temporary directory so no credentials or
 * local paths are committed to the repository.
 */

$root = dirname(__DIR__, 2);
$pluginFile = $root . '/omniseller-hub/omniseller-hub.php';

if (!is_readable($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "Run `composer install` before running PHPUnit integration tests.\n");
    exit(2);
}
require_once $root . '/vendor/autoload.php';

$coreDir = getenv('OSH_TEST_WP_CORE_DIR');
if (!$coreDir) {
    fwrite(STDERR, "Set OSH_TEST_WP_CORE_DIR to a disposable WordPress directory containing WooCommerce.\n");
    exit(2);
}
$coreDir = rtrim((string) $coreDir, '/\\');
$testsDir = getenv('WP_TESTS_DIR');
if (!$testsDir) {
    $testsDir = $root . '/vendor/wp-phpunit/wp-phpunit';
}
$testsDir = rtrim((string) $testsDir, '/\\');

if (!is_readable($coreDir . '/wp-settings.php')) {
    fwrite(STDERR, "WordPress core was not found in {$coreDir}.\n");
    exit(2);
}
if (!is_readable($testsDir . '/includes/bootstrap.php')) {
    fwrite(STDERR, "WordPress test suite library was not found in {$testsDir}. Run `composer install`.\n");
    exit(2);
}

$dbName = (string) (getenv('OSH_TEST_DB_NAME') ?: 'osh_phpunit_test');
if (!preg_match('/(test|qa|sandbox|ci)/i', $dbName)) {
    fwrite(STDERR, "Refusing to use database '{$dbName}': its name must contain test, qa, sandbox or ci.\n");
    exit(4);
}

$wcPluginFile = getenv('OSH_TEST_WC_PLUGIN_FILE') ?: $coreDir . '/wp-content/plugins/woocommerce/woocommerce.php';
if (!is_readable($wcPluginFile)) {
    fwrite(STDERR, "WooCommerce was not found at {$wcPluginFile}. Set OSH_TEST_WC_PLUGIN_FILE.\n");
    exit(2);
}

if (!defined('WP_TESTS_PHPUNIT_POLYFILLS_PATH')) {
    define('WP_TESTS_PHPUNIT_POLYFILLS_PATH', $root . '/vendor/yoast/phpunit-polyfills');
}

$configPath = rtrim(sys_get_temp_dir(), '/\\') . '/osh-wp-tests-config-' . md5($coreDir . '|' . $dbName) . '.php';
$config = "<?php\n"
    . "define('ABSPATH', " . var_export($coreDir . '/', true) . ");\n"
    . "define('WP_DEFAULT_THEME', 'default');\n"
    . "define('WP_DEBUG', true);\n"
    . "define('DB_NAME', " . var_export($dbName, true) . ");\n"
    . "define('DB_USER', " . var_export((string) (getenv('OSH_TEST_DB_USER') ?: 'root'), true) . ");\n"
    . "define('DB_PASSWORD', " . var_export((string) (getenv('OSH_TEST_DB_PASSWORD') ?: ''), true) . ");\n"
    . "define('DB_HOST', " . var_export((string) (getenv('OSH_TEST_DB_HOST') ?: '127.0.0.1'), true) . ");\n"
    . "define('DB_CHARSET', 'utf8mb4');\n"
    . "define('DB_COLLATE', '');\n"
    . "define('AUTH_KEY', 'osh-test-auth-key-not-for-production');\n"
    . "define('SECURE_AUTH_KEY', 'osh-test-secure-auth-key-not-for-production');\n"
    . "define('LOGGED_IN_KEY', 'osh-test-logged-in-key-not-for-production');\n"
    . "define('NONCE_KEY', 'osh-test-nonce-key-not-for-production');\n"
    . "define('AUTH_SALT', 'osh-test-auth-salt-not-for-production');\n"
    . "define('SECURE_AUTH_SALT', 'osh-test-secure-auth-salt-not-for-production');\n"
    . "define('LOGGED_IN_SALT', 'osh-test-logged-in-salt-not-for-production');\n"
    . "define('NONCE_SALT', 'osh-test-nonce-salt-not-for-production');\n"
    . "\$table_prefix = 'wptests_';\n"
    . "define('WP_TESTS_DOMAIN', 'example.org');\n"
    . "define('WP_TESTS_EMAIL', 'admin@example.org');\n"
    . "define('WP_TESTS_TITLE', 'OmniSeller Hub Tests');\n"
    . "define('WP_PHP_BINARY', " . var_export(PHP_BINARY, true) . ");\n"
    . "define('WPLANG', '');\n";
if (file_put_contents($configPath, $config) === false) {
    fwrite(STDERR, "Could not write temporary wp-tests config.\n");
    exit(2);
}
putenv('WP_PHPUNIT__TESTS_CONFIG=' . $configPath);
putenv('WP_PHPUNIT__TABLE_PREFIX=wptests_');

require_once $testsDir . '/includes/functions.php';

tests_add_filter('muplugins_loaded', static function () use ($wcPluginFile, $pluginFile): void {
    if (!class_exists('WooCommerce')) {
        require_once $wcPluginFile;
    }
    require_once $pluginFile;
    // WooCommerce normally grants manage_woocommerce on activation; WP's test
    // installer creates a fresh administrator role, so mirror that grant here.
    $adminRole = get_role('administrator');
    if ($adminRole && !$adminRole->has_cap(\OSH_Plugin::CAP)) {
        $adminRole->add_cap(\OSH_Plugin::CAP);
    }
});

require $testsDir . '/includes/bootstrap.php';
