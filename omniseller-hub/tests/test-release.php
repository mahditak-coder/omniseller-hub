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

$release = $header[1] ?? null;
check('plugin header version is semantic', (bool) preg_match('/^\d+\.\d+\.\d+$/', (string) $release), true);
check('OSH_VERSION constant matches header', $constant[1] ?? null, $release);
check('readme stable tag matches header', $stable[1] ?? null, $release);
check('latest changelog matches header', $changelog[1] ?? null, $release);
check('schema version is not newer than release', isset($db[1]) && version_compare($db[1], (string) $release, '<=') === true, true);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
