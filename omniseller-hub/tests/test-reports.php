<?php
/**
 * Dependency-free unit tests for Phase 7B reporting helpers.
 * Run: php tests/test-reports.php
 */
define('OSH_TESTING', true);
require __DIR__ . '/i18n-shim.php';
require __DIR__ . '/../includes/class-osh-reports.php';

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

check('processing is included', OSH_Reports::salesStatusIncluded('processing'), true);
check('wc-completed prefix is included', OSH_Reports::salesStatusIncluded('wc-completed'), true);
check('refunded order remains included', OSH_Reports::salesStatusIncluded('refunded'), true);
check('pending is excluded', OSH_Reports::salesStatusIncluded('pending'), false);
check('on-hold is excluded', OSH_Reports::salesStatusIncluded('on-hold'), false);
check('cancelled is excluded', OSH_Reports::salesStatusIncluded('cancelled'), false);
check('custom status is excluded', OSH_Reports::salesStatusIncluded('custom-status'), false);

$tehran = new DateTimeZone('Asia/Tehran');
[$start, $end] = OSH_Reports::localDayBounds('2026-03-21', '2026-03-21', $tehran);
check('local day start is site midnight in UTC', gmdate('Y-m-d H:i:s', $start), '2026-03-20 20:30:00');
check('local day end is next site midnight in UTC', gmdate('Y-m-d H:i:s', $end), '2026-03-21 20:30:00');
$invalid = false;
try {
    OSH_Reports::localDayBounds('2026-02-31', '2026-03-01', $tehran);
} catch (InvalidArgumentException $error) {
    $invalid = true;
}
check('invalid calendar date is rejected', $invalid, true);
$newYork = new DateTimeZone('America/New_York');
[$dstStart, $dstEnd] = OSH_Reports::localDayBounds('2026-03-08', '2026-03-08', $newYork);
check('DST day start is local midnight', gmdate('Y-m-d H:i:s', $dstStart), '2026-03-08 05:00:00');
check('DST day end accounts for 23-hour day', gmdate('Y-m-d H:i:s', $dstEnd), '2026-03-09 04:00:00');
check('DST day length is 23 hours', $dstEnd - $dstStart, 23 * 3600);

check('queued notification remains queued', OSH_Reports::notificationState(['state' => 'queued']), 'queued');
check('attempted notification remains attempted', OSH_Reports::notificationState(['status' => 'attempted']), 'attempted');
check('accepted notification is transport acceptance', OSH_Reports::notificationState(['status' => 'accepted', 'transport_accepted' => true]), 'accepted');
check('legacy sent maps to accepted not delivered', OSH_Reports::notificationState(['status' => 'sent', 'delivered' => true]), 'accepted');
check('legacy delivered status maps to accepted not delivery confirmed', OSH_Reports::notificationState(['status' => 'delivered']), 'accepted');
check('legacy delivered boolean without status maps to accepted', OSH_Reports::notificationState(['delivered' => true]), 'accepted');
check('empty state falls back to status', OSH_Reports::notificationState(['state' => '', 'status' => 'failed']), 'failed');
check('delivered boolean alone does not confirm delivery', OSH_Reports::notificationState(['status' => 'accepted', 'delivered' => true]), 'accepted');
check('explicit delivery evidence confirms delivery', OSH_Reports::notificationState(['status' => 'accepted', 'delivery_confirmed' => true]), 'delivery_confirmed');
check('failed notification stays failed', OSH_Reports::notificationState(['status' => 'failed']), 'failed');
check('legacy notification without status is unknown', OSH_Reports::notificationState(['rule' => 1]), 'unknown');
check('bare delivery_confirmed label without evidence is unknown', OSH_Reports::notificationState(['status' => 'delivery_confirmed']), 'unknown');
check('legacy unknown label', OSH_Reports::notificationStateLabel('unknown'), 'نامشخص (ثبت قدیمی)');
check('history applied label', OSH_Reports::historyStatusLabel('applied'), 'اعمال‌شده');
check('history undone label', OSH_Reports::historyStatusLabel('undone'), 'بازگردانده‌شده');
check('history unknown label', OSH_Reports::historyStatusLabel('legacy-weird'), 'نامشخص');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
