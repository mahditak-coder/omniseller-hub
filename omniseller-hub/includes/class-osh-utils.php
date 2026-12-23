<?php
/**
 * Small utilities shared by the plugin (Jalali dates, formatting).
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH') && !defined('OSH_TESTING')) {
    exit;
}

final class OSH_Utils
{
    /** @return string[] Jalali month names for the current plugin locale. */
    public static function months(): array
    {
        return [
            __('فروردین', 'omniseller-hub'),
            __('اردیبهشت', 'omniseller-hub'),
            __('خرداد', 'omniseller-hub'),
            __('تیر', 'omniseller-hub'),
            __('مرداد', 'omniseller-hub'),
            __('شهریور', 'omniseller-hub'),
            __('مهر', 'omniseller-hub'),
            __('آبان', 'omniseller-hub'),
            __('آذر', 'omniseller-hub'),
            __('دی', 'omniseller-hub'),
            __('بهمن', 'omniseller-hub'),
            __('اسفند', 'omniseller-hub'),
        ];
    }

    /** Gregorian to Jalali. Returns [year, month, day]. */
    public static function toJalali(int $year, int $month, int $day): array
    {
        $daysInMonth = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        $jalaliYear = 979;
        $gregorianYear = $year - 1600;
        $adjustedYear = $month > 2 ? $gregorianYear + 1 : $gregorianYear;
        $days = 365 * $gregorianYear
            + intdiv($adjustedYear + 3, 4)
            - intdiv($adjustedYear + 99, 100)
            + intdiv($adjustedYear + 399, 400)
            - 80
            + $day
            + $daysInMonth[$month - 1];
        $jalaliYear += 33 * intdiv($days, 12053);
        $days %= 12053;
        $jalaliYear += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $jalaliYear += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        $jalaliMonth = $days < 186 ? 1 + intdiv($days, 31) : 7 + intdiv($days - 186, 30);
        $jalaliDay = 1 + ($days < 186 ? $days % 31 : ($days - 186) % 30);
        return [$jalaliYear, $jalaliMonth, $jalaliDay];
    }

    /**
     * Jalali to Gregorian. Returns [year, month, day].
     * Uses the same 33-year Khayyam cycle as toJalali() so round trips are exact.
     */
    public static function toGregorian(int $jalaliYear, int $jalaliMonth, int $jalaliDay): array
    {
        $year = $jalaliYear + 1595;
        $days = -355668
            + (365 * $year)
            + (intdiv($year, 33) * 8)
            + intdiv(($year % 33) + 3, 4)
            + $jalaliDay
            + ($jalaliMonth < 7 ? ($jalaliMonth - 1) * 31 : (($jalaliMonth - 7) * 30) + 186);
        $gregorianYear = 400 * intdiv($days, 146097);
        $days %= 146097;
        if ($days > 36524) {
            $days--;
            $gregorianYear += 100 * intdiv($days, 36524);
            $days %= 36524;
            if ($days >= 365) {
                $days++;
            }
        }
        $gregorianYear += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $gregorianYear += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        $gregorianDay = $days + 1;
        $leap = ($gregorianYear % 4 === 0 && $gregorianYear % 100 !== 0) || $gregorianYear % 400 === 0;
        $monthLengths = [0, 31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        $gregorianMonth = 1;
        while ($gregorianMonth < 13 && $gregorianDay > $monthLengths[$gregorianMonth]) {
            $gregorianDay -= $monthLengths[$gregorianMonth];
            $gregorianMonth++;
        }
        return [$gregorianYear, $gregorianMonth, $gregorianDay];
    }

    /** Whether a Jalali year has 366 days (Esfand has 30 days). */
    public static function isJalaliLeap(int $jalaliYear): bool
    {
        $start = self::toGregorian($jalaliYear, 1, 1);
        $next = self::toGregorian($jalaliYear + 1, 1, 1);
        $utc = new DateTimeZone('UTC');
        $a = DateTimeImmutable::createFromFormat('!Y-n-j', $start[0] . '-' . $start[1] . '-' . $start[2], $utc);
        $b = DateTimeImmutable::createFromFormat('!Y-n-j', $next[0] . '-' . $next[1] . '-' . $next[2], $utc);
        if (!$a || !$b) {
            return false;
        }
        return ((int) $a->diff($b)->days) === 366;
    }

    public static function jalaliMonthLength(int $jalaliYear, int $jalaliMonth): int
    {
        if ($jalaliMonth <= 6) {
            return 31;
        }
        if ($jalaliMonth <= 11) {
            return 30;
        }
        return self::isJalaliLeap($jalaliYear) ? 30 : 29;
    }

    public static function isValidJalali(int $jalaliYear, int $jalaliMonth, int $jalaliDay): bool
    {
        if ($jalaliYear < 1 || $jalaliYear > 9999 || $jalaliMonth < 1 || $jalaliMonth > 12 || $jalaliDay < 1) {
            return false;
        }
        return $jalaliDay <= self::jalaliMonthLength($jalaliYear, $jalaliMonth);
    }

    /** Latin digits for numeric parsing (accepts Persian and Arabic-Indic digits). */
    public static function latinDigits(string $value): string
    {
        return strtr($value, [
            "\u{06F0}" => '0', "\u{06F1}" => '1', "\u{06F2}" => '2', "\u{06F3}" => '3', "\u{06F4}" => '4',
            "\u{06F5}" => '5', "\u{06F6}" => '6', "\u{06F7}" => '7', "\u{06F8}" => '8', "\u{06F9}" => '9',
            "\u{0660}" => '0', "\u{0661}" => '1', "\u{0662}" => '2', "\u{0663}" => '3', "\u{0664}" => '4',
            "\u{0665}" => '5', "\u{0666}" => '6', "\u{0667}" => '7', "\u{0668}" => '8', "\u{0669}" => '9',
        ]);
    }

    /** Parses "YYYY-MM-DD" (Persian digits/slashes accepted) into validated Jalali parts. */
    public static function parseJalali($raw): ?array
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $text = trim(self::latinDigits((string) $raw));
        $text = str_replace(['/', '.'], '-', $text);
        if (!preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/D', $text, $matches)) {
            return null;
        }
        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        return self::isValidJalali($year, $month, $day) ? [$year, $month, $day] : null;
    }

    /** Strict site-local MySQL datetime (YYYY-MM-DD HH:MM:SS) validation. */
    public static function isValidMysqlDatetime(string $value): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value)) {
            return false;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        return $parsed !== false && $parsed->format('Y-m-d H:i:s') === $value;
    }

    /**
     * Converts validated Jalali date/time components to a site-local MySQL datetime.
     * Rejects out-of-range fields and local wall times skipped by a DST transition.
     */
    public static function jalaliToMysql(int $jalaliYear, int $jalaliMonth, int $jalaliDay, int $hour, int $minute, ?DateTimeZone $timezone = null): ?string
    {
        if (!self::isValidJalali($jalaliYear, $jalaliMonth, $jalaliDay) || $hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) {
            return null;
        }
        $timezone = $timezone ?? (function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC'));
        [$year, $month, $day] = self::toGregorian($jalaliYear, $jalaliMonth, $jalaliDay);
        $local = sprintf('%04d-%02d-%02d %02d:%02d:00', $year, $month, $day, $hour, $minute);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $local, $timezone);
        if (!$date || $date->format('Y-m-d H:i:s') !== $local) {
            return null;
        }
        return $local;
    }

    /**
     * Lenient local datetime input (Y-m-d\TH:i, Y-m-d H:i or with seconds)
     * to a strict site-local MySQL datetime. Wall times skipped by DST are rejected.
     */
    public static function localInputToMysql($raw, ?DateTimeZone $timezone = null): ?string
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $text = str_replace('T', ' ', trim(self::latinDigits((string) $raw)));
        if (!preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2}) (\d{1,2}):(\d{2})(?::(\d{2}))?$/D', $text, $m)) {
            return null;
        }
        $local = sprintf('%04d-%02d-%02d %02d:%02d:%02d', (int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) ($m[6] ?? 0));
        if (!self::isValidMysqlDatetime($local)) {
            return null;
        }
        $timezone = $timezone ?? (function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC'));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $local, $timezone);
        if (!$date || $date->format('Y-m-d H:i:s') !== $local) {
            return null;
        }
        return $local;
    }

    /**
     * Shared Jalali date input with a calendar picker trigger.
     * Keeps the existing field name/value contract so stored campaigns and
     * server-side validation remain unchanged.
     *
     * @param array{name:string,id?:string,value?:string,required?:bool,placeholder?:string} $args
     */
    public static function jalaliField(array $args): string
    {
        $name = (string) ($args['name'] ?? '');
        $id = (string) ($args['id'] ?? $name);
        $value = (string) ($args['value'] ?? '');
        $placeholder = (string) ($args['placeholder'] ?? __('۱۴۰۵/۰۱/۰۱', 'omniseller-hub'));
        $required = !empty($args['required']);
        $html = '<span class="osh-jalali">';
        $html .= '<input type="text" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '"'
            . ' value="' . esc_attr($value) . '" inputmode="numeric" autocomplete="off"'
            . ' placeholder="' . esc_attr($placeholder) . '"'
            . ' data-osh-jalali="1"'
            . ($required ? ' required data-osh-req="1"' : '') . '>';
        $html .= '<button type="button" class="button osh-jalali-toggle" data-osh-jalali-open="' . esc_attr($id) . '"'
            . ' aria-label="' . esc_attr__('باز کردن تقویم شمسی', 'omniseller-hub') . '"'
            . ' aria-haspopup="dialog" aria-expanded="false">'
            . '<span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span></button>';
        $html .= '</span>';
        return $html;
    }

    /** Stored local datetime -> Jalali numeric input value (YYYY/MM/DD). */
    public static function mysqlToJalaliDate(?string $mysql): string
    {
        $parts = self::mysqlToJalaliParts($mysql);
        if (!$parts) {
            return '';
        }
        return sprintf('%04d/%02d/%02d', $parts['jy'], $parts['jm'], $parts['jd']);
    }

    /**
     * Stored site-local datetime -> Jalali input parts (no timezone shift).
     *
     * @return array{jy:int,jm:int,jd:int,hour:int,minute:int}|null
     */
    public static function mysqlToJalaliParts(?string $mysql): ?array
    {
        if (!$mysql || !self::isValidMysqlDatetime($mysql)) {
            return null;
        }
        [$year, $month, $day] = self::toJalali((int) substr($mysql, 0, 4), (int) substr($mysql, 5, 2), (int) substr($mysql, 8, 2));
        return [
            'jy' => $year,
            'jm' => $month,
            'jd' => $day,
            'hour' => (int) substr($mysql, 11, 2),
            'minute' => (int) substr($mysql, 14, 2),
        ];
    }

    public static function faDigits(string $value): string
    {
        return str_replace(['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], [__('۰', 'omniseller-hub'), __('۱', 'omniseller-hub'), __('۲', 'omniseller-hub'), __('۳', 'omniseller-hub'), __('۴', 'omniseller-hub'), __('۵', 'omniseller-hub'), __('۶', 'omniseller-hub'), __('۷', 'omniseller-hub'), __('۸', 'omniseller-hub'), __('۹', 'omniseller-hub')], $value);
    }

    /**
     * Prime WordPress post, meta and term caches for a bounded ID list.
     * WooCommerce then builds product objects without one query per item.
     *
     * @param int[] $ids
     */
    public static function primeProductCaches(array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        foreach (array_chunk($ids, 500) as $chunk) {
            _prime_post_caches($chunk, true, true);
        }
    }

    /**
     * Variation children for a bounded page of products in one query.
     * Mirrors WooCommerce read_children(): publish/private variations only,
     * ordered by menu_order then ID.
     *
     * @param int[] $productIds
     * @return array<int, int[]>
     */
    public static function variationChildren(array $productIds): array
    {
        global $wpdb;
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        $out = [];
        foreach (array_chunk($productIds, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_parent FROM {$wpdb->posts}
                 WHERE post_type = 'product_variation' AND post_status IN ('publish','private')
                   AND post_parent IN ({$placeholders})
                 ORDER BY menu_order ASC, ID ASC",
                ...$chunk
            )) ?: [];
            foreach ($rows as $row) {
                $out[(int) $row->post_parent][] = (int) $row->ID;
            }
        }
        return $out;
    }

    /**
     * Site-local MySQL datetime to a Unix timestamp.
     * WordPress stores local dates in these columns, so plain strtotime()
     * would interpret them as UTC.
     */
    public static function toTimestamp(?string $mysql, ?DateTimeZone $timezone = null): ?int
    {
        if (!$mysql || $mysql === '0000-00-00 00:00:00') {
            return null;
        }
        $timezone = $timezone ?? (function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC'));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $mysql, $timezone);
        if (!$date) {
            try {
                $date = new DateTimeImmutable($mysql, $timezone);
            } catch (Throwable $error) {
                return null;
            }
        }
        return $date->getTimestamp();
    }

    /**
     * Site-local MySQL datetime -> Jalali display string.
     * Uses the site timezone explicitly instead of PHP's default timezone so
     * stored local datetimes are never shifted when PHP runs in UTC.
     *
     * "2026-12-13 06:00:00" -> "۲۲ آذر ۱۴۰۵ · ۰۶:۰۰"
     */
    public static function jdate(?string $mysql, bool $withTime = true, ?DateTimeZone $timezone = null): string
    {
        if (!$mysql || $mysql === '0000-00-00 00:00:00') {
            return '—';
        }
        $timezone = $timezone ?? (function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC'));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $mysql, $timezone);
        if (!$date) {
            try {
                $date = new DateTimeImmutable($mysql, $timezone);
            } catch (Throwable $error) {
                return '—';
            }
        }
        [$year, $month, $day] = self::toJalali((int) $date->format('Y'), (int) $date->format('n'), (int) $date->format('j'));
        $text = self::faDigits($day . ' ' . self::months()[$month - 1] . ' ' . $year);
        if ($withTime) {
            $text .= ' · ' . self::faDigits($date->format('H:i'));
        }
        return $text;
    }
}
