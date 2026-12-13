<?php
/** Release consistency: every version marker must agree. Run: php tests/test-release.php */
$root = dirname(__DIR__);
$main = (string) file_get_contents($root . '/omniseller-hub.php');
$readme = (string) file_get_contents($root . '/readme.txt');
$upgrades = (string) file_get_contents($root . '/includes/class-osh-upgrades.php');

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

preg_match('/^\s*\*\s*Version:\s*(\S+)/m', $main, $header);
preg_match("/define\('OSH_VERSION',\s*'([^']+)'\)/", $main, $constant);
preg_match('/Stable tag:\s*(\S+)/', $readme, $stable);
preg_match('/== Changelog ==\s*\n\s*= ([^=]+?) =/', $readme, $changelog);
preg_match("/public const VERSION = '([^']+)'/", $upgrades, $db);

check('plugin header version', $header[1] ?? null, $db[1] ?? 'missing');
check('OSH_VERSION constant', $constant[1] ?? null, $db[1] ?? 'missing');
check('readme stable tag', $stable[1] ?? null, $db[1] ?? 'missing');
check('latest changelog entry', $changelog[1] ?? null, $db[1] ?? 'missing');
check('version is semantic', (bool) preg_match('/^\d+\.\d+\.\d+$/', $db[1] ?? ''), true);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
