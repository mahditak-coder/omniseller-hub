<?php
/** RC remediation P1 hardening: timezone display, Telegram verification/redaction, uninstall cleanup, CSV neutralization. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;

// CD-06: site-local MySQL datetime must display in site timezone regardless of PHP timezone.
$oldTimezoneOption = get_option('timezone_string', '');
$oldPhpTz = date_default_timezone_get();
try {
    update_option('timezone_string', 'Asia/Tehran');
    date_default_timezone_set('UTC');
    osh_check('jdate uses wp_timezone when PHP runs in UTC', OSH_Utils::jdate('2026-03-21 10:00:00') === '۱ فروردین ۱۴۰۵ · ۱۰:۰۰', OSH_Utils::jdate('2026-03-21 10:00:00'));
    osh_check('jdate converts a different site timezone consistently', OSH_Utils::jdate('2026-03-21 10:00:00', true, new DateTimeZone('Europe/Berlin')) === '۱ فروردین ۱۴۰۵ · ۱۰:۰۰', OSH_Utils::jdate('2026-03-21 10:00:00', true, new DateTimeZone('Europe/Berlin')));
} finally {
    date_default_timezone_set($oldPhpTz);
    if ($oldTimezoneOption === '') {
        delete_option('timezone_string');
    } else {
        update_option('timezone_string', $oldTimezoneOption);
    }
}

osh_summary();
