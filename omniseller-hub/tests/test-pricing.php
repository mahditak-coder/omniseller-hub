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
check('direct set mode', OSH_Pricing::compute(1_000_000, 'set', 750_000, 1000), 750_000.0);
check('direct set ignores a zero base', OSH_Pricing::compute(0, 'set', 90_000, 1000), 90_000.0);
check('direct set respects bounds', OSH_Pricing::compute(1_000_000, 'set', 750_000, 1000, 800_000), 800_000.0);
check('unknown mode throws', (function () { try { OSH_Pricing::compute(1_000_000, 'weird', 10, 1); return false; } catch (InvalidArgumentException $e) { return true; } })(), true);

$preview = OSH_Pricing::preview([
    ['name' => 'A', 'price' => 1_000_000],
    ['name' => 'B', 'price' => 0],
    ['name' => 'C', 'price' => 250_000]
], 'percent', 20, 1000);
check('preview skips free items', count($preview), 2);
check('preview computes new price', $preview[0]['new'], 1_200_000.0);

check('min clamps low', OSH_Pricing::compute(100_000, 'fixed', -500_000, 1000, 50_000), 50_000.0);
check('max clamps high', OSH_Pricing::compute(1_000_000, 'percent', 100, 1000, 0, 1_500_000), 1_500_000.0);
check('convert toman to rial', OSH_Pricing::convert(1, 'IRT', 'IRR'), 10.0);
check('convert rial to toman', OSH_Pricing::convert(10_000, 'IRR', 'IRT'), 1_000.0);
check('convert usd to toman', OSH_Pricing::convert(2, 'USD', 'IRT'), 120_000.0);
check('convert eur to usd', OSH_Pricing::convert(1, 'EUR', 'USD'), 1.08);
check('invalid currency throws', (function () { try { OSH_Pricing::convert(1, 'XXX', 'IRT'); return false; } catch (InvalidArgumentException $e) { return true; } })(), true);
check('valid regular price', OSH_Pricing::validatePrices(100_000, null)['ok'], true);
check('sale above regular is invalid', OSH_Pricing::validatePrices(100_000, 120_000)['ok'], false);
check('negative sale is invalid', OSH_Pricing::validatePrices(100_000, -1)['ok'], false);
check('zero regular is invalid', OSH_Pricing::validatePrices(0, null)['ok'], false);
check('effective price prefers sale', OSH_Pricing::effectivePrice(100_000, 80_000), 80_000.0);
check('effective price falls back to regular', OSH_Pricing::effectivePrice(100_000, null), 100_000.0);
check('delta percent', OSH_Pricing::deltaPercent(1_000_000, 1_100_000), 10.0);
check('market change up', OSH_Pricing::marketChange(60_000, 66_000), 10.0);
check('market change down', OSH_Pricing::marketChange(60_000, 54_000), -10.0);
check('market change zero base', OSH_Pricing::marketChange(0, 100), 0.0);
check('suggest full dependency', OSH_Pricing::suggestPrice(100_000, 10, 100), 110_000.0);
check('suggest half dependency', OSH_Pricing::suggestPrice(100_000, 10, 50), 105_000.0);
check('suggest negative market', OSH_Pricing::suggestPrice(100_000, -10, 100), 90_000.0);
check('suggest clamps share', OSH_Pricing::suggestPrice(100_000, 10, 500), 110_000.0);
check('target rounds', OSH_Pricing::target(123_456, 1000), 123_000.0);
check('target respects min', OSH_Pricing::target(10_000, 1000, 50_000), 50_000.0);
check('target respects max', OSH_Pricing::target(900_000, 1000, 0, 500_000), 500_000.0);
check('target zero', OSH_Pricing::target(0, 1000), 0.0);
check('delta percent zero base', OSH_Pricing::deltaPercent(0, 100), 0.0);

check('precedence: campaign wins', OSH_Pricing::resolvePrice(100, 120, 90), ['effective' => 90.0, 'source' => 'campaign', 'publishable' => true]);
check('precedence: channel over base', OSH_Pricing::resolvePrice(100, 120), ['effective' => 120.0, 'source' => 'channel', 'publishable' => true]);
check('precedence: base when allowed', OSH_Pricing::resolvePrice(100, null), ['effective' => 100.0, 'source' => 'base', 'publishable' => true]);
check('precedence: no base fallback for channels', OSH_Pricing::resolvePrice(100, null, null, true), ['effective' => 0.0, 'source' => 'missing', 'publishable' => false]);
check('precedence: zero channel is ignored', OSH_Pricing::resolvePrice(100, 0), ['effective' => 100.0, 'source' => 'base', 'publishable' => true]);

$rules = [
    ['id' => 1, 'product_id' => 0, 'category_id' => 0, 'priority' => 1000],
    ['id' => 2, 'product_id' => 0, 'category_id' => 7, 'priority' => 0],
    ['id' => 3, 'product_id' => 9, 'category_id' => 0, 'priority' => 0],
];
check('product rule beats high-priority general', OSH_Pricing::bestRule($rules), 2);
check('specificity of a product rule', OSH_Pricing::ruleSpecificity(9, 0), 3);
check('specificity of a category rule', OSH_Pricing::ruleSpecificity(0, 7), 2);
check('specificity of a general rule', OSH_Pricing::ruleSpecificity(0, 0), 1);
$priority = [
    ['id' => 4, 'product_id' => 9, 'category_id' => 0, 'priority' => 5],
    ['id' => 5, 'product_id' => 9, 'category_id' => 0, 'priority' => 50],
];
check('priority decides inside the same specificity', OSH_Pricing::bestRule($priority), 1);
$tie = [
    ['id' => 6, 'product_id' => 9, 'category_id' => 0, 'priority' => 5],
    ['id' => 8, 'product_id' => 9, 'category_id' => 0, 'priority' => 5],
];
check('newest id breaks a tie', OSH_Pricing::bestRule($tie), 1);
check('no rules returns null', OSH_Pricing::bestRule([]), null);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
