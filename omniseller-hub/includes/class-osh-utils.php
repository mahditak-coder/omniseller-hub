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
