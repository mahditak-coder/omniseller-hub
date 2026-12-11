<?php
/**
 * Dependency-free unit tests for the pricing engine.
 * Run: php tests/test-pricing.php
 */
define('OSH_TESTING', true);
require __DIR__ . '/../includes/class-osh-pricing.php';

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

check('percent increase', OSH_Pricing::compute(1_000_000, 'percent', 10, 1), 1_100_000.0);
check('percent decrease', OSH_Pricing::compute(1_000_000, 'percent', -10, 1), 900_000.0);
check('fixed increase', OSH_Pricing::compute(500_000, 'fixed', 50_000, 1), 550_000.0);
check('rounds to step', OSH_Pricing::compute(1_234_567, 'percent', 0, 1000), 1_235_000.0);
check('never negative', OSH_Pricing::compute(100_000, 'fixed', -900_000, 1), 0.0);
check('zero stays zero', OSH_Pricing::compute(0, 'percent', 20, 1), 0.0);
check('invalid round is clamped', OSH_Pricing::compute(1_500, 'fixed', 0, 0), 1_500.0);
check('unknown mode behaves as percent', OSH_Pricing::compute(1_000_000, 'weird', 10, 1), 1_100_000.0);

$preview = OSH_Pricing::preview([
    ['name' => 'A', 'price' => 1_000_000],
    ['name' => 'B', 'price' => 0],
    ['name' => 'C', 'price' => 250_000]
], 'percent', 20, 1000);
check('preview skips free items', count($preview), 2);
check('preview computes new price', $preview[0]['new'], 1_200_000.0);

check('delta percent', OSH_Pricing::deltaPercent(1_000_000, 1_100_000), 10.0);
check('delta percent zero base', OSH_Pricing::deltaPercent(0, 100), 0.0);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
