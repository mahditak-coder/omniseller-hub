<?php
/** Unit tests for the automation predicate. Run: php tests/test-automation.php */
define('OSH_TESTING', true);
require __DIR__ . '/i18n-shim.php';
// The class guards on ABSPATH; provide it so the pure logic can be loaded in CLI.
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__);
}
require __DIR__ . '/../includes/class-osh-automation.php';

$failures = 0;
$checks = 0;
function check(string $label, $actual, $expected): void
{
    global $failures, $checks;
    $checks++;
    if ($actual === $expected) {
        echo "PASS {$label}\n";
        return;
    }
    $failures++;
    echo "FAIL {$label}: got " . var_export($actual, true) . ' expected ' . var_export($expected, true) . "\n";
}

check('lte matches below', OSH_Automation::matches(2, 'lte', 5), true);
check('lte matches equal', OSH_Automation::matches(5, 'lte', 5), true);
check('lte rejects above', OSH_Automation::matches(6, 'lte', 5), false);
check('eq matches exactly', OSH_Automation::matches(0, 'eq', 0), true);
check('eq rejects other', OSH_Automation::matches(3, 'eq', 0), false);
check('null stock never matches', OSH_Automation::matches(null, 'lte', 5), false);
check('unknown operator behaves as lte', OSH_Automation::matches(1, 'weird', 5), true);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
