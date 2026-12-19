<?php
/** Run: php tests/test-utils.php */
define('OSH_TESTING', true);
require __DIR__ . '/i18n-shim.php';
require __DIR__ . '/../includes/class-osh-utils.php';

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

// known reference dates
check('2024-03-20 is 1403-01-01', OSH_Utils::toJalali(2024, 3, 20), [1403, 1, 1]);
check('2025-03-21 is 1404-01-01', OSH_Utils::toJalali(2025, 3, 21), [1404, 1, 1]);
check('2026-12-13 is 1405-09-22', OSH_Utils::toJalali(2026, 12, 13), [1405, 9, 22]);
check('leap day 2024-02-29', OSH_Utils::toJalali(2024, 2, 29), [1402, 12, 10]);
check('jdate formats persian', OSH_Utils::jdate('2026-12-13 06:00:00'), '۲۲ آذر ۱۴۰۵ · ۰۶:۰۰');
check('jdate without time', OSH_Utils::jdate('2026-12-13 06:00:00', false), '۲۲ آذر ۱۴۰۵');
check('jdate empty', OSH_Utils::jdate(''), '—');
$previousTz = date_default_timezone_get();
date_default_timezone_set('UTC');
check('jdate uses the site timezone instead of PHP timezone', OSH_Utils::jdate('2026-03-21 10:00:00', true, new DateTimeZone('Asia/Tehran')), '۱ فروردین ۱۴۰۵ · ۱۰:۰۰');
check('jdate without site timezone falls back to UTC without shifting', OSH_Utils::jdate('2026-03-21 10:00:00'), '۱ فروردین ۱۴۰۵ · ۱۰:۰۰');
check('jdate invalid input is a dash', OSH_Utils::jdate('not-a-date'), '—');
date_default_timezone_set($previousTz);
check('fa digits', OSH_Utils::faDigits('1405'), '۱۴۰۵');
$tehran = new DateTimeZone('Asia/Tehran');
check('local time converts with the site offset', OSH_Utils::toTimestamp('2026-12-15 10:00:00', $tehran) - OSH_Utils::toTimestamp('2026-12-15 10:00:00', new DateTimeZone('UTC')), -12600);
check('local timestamp matches DateTimeImmutable', OSH_Utils::toTimestamp('2026-12-15 10:00:00', $tehran), (new DateTimeImmutable('2026-12-15 10:00:00', $tehran))->getTimestamp());
check('empty date has no timestamp', OSH_Utils::toTimestamp('', $tehran), null);
check('invalid date has no timestamp', OSH_Utils::toTimestamp('not-a-date', $tehran), null);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
