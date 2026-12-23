<?php
/**
 * Read-only sales, campaign lifecycle and notification reporting.
 *
 * Uses WooCommerce order CRUD/data-store APIs for sales and existing plugin
 * tables for operational visibility. No schema is owned by this class.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH') && !defined('OSH_TESTING')) {
    exit;
}

final class OSH_Reports
{
    public const INCLUDED_ORDER_STATUSES = ['processing', 'completed', 'refunded'];
    public const EXCLUDED_ORDER_STATUSES = ['pending', 'on-hold', 'failed', 'cancelled', 'checkout-draft', 'draft', 'auto-draft', 'trash'];
    public const ORDER_PAGE_SIZE = 100;
    public const MAX_ORDER_PAGES = 100;
    public const MAX_CAMPAIGNS = 100;
    public const MAX_NOTIFICATION_ROWS = 200;

    public const NOTIFICATION_STATES = ['queued', 'attempted', 'accepted', 'failed', 'delivery_confirmed', 'unknown'];

    /** Whether an order status contributes to the canonical WooCommerce sales report. */
    public static function salesStatusIncluded(string $status): bool
    {
        $status = strtolower(preg_replace('/^wc-/', '', trim($status)) ?? '');
        return in_array($status, self::INCLUDED_ORDER_STATUSES, true);
    }

    /** Exact site-local calendar-day bounds as UTC Unix timestamps [start, end). */
    public static function localDayBounds(string $from, string $to, DateTimeZone $timezone): array
    {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $endDay = DateTimeImmutable::createFromFormat('!Y-m-d', $to, $timezone);
        if (!$start || !$endDay || $start->format('Y-m-d') !== $from || $endDay->format('Y-m-d') !== $to) {
            throw new InvalidArgumentException('Invalid report date range.');
        }
        $end = $endDay->modify('+1 day')->setTime(0, 0, 0);
        if ($end <= $start) {
            throw new InvalidArgumentException('Report end must not precede start.');
        }
        return [$start->getTimestamp(), $end->getTimestamp()];
    }

    /**
     * Normalizes notification audit details into one truthful transport state.
     * Legacy 'sent'/'delivered' values only prove transport acceptance in 1.9;
     * only an explicit delivery_confirmed=true can prove delivery.
     */
    public static function notificationState(array $details): string
    {
        if (($details['delivery_confirmed'] ?? false) === true) {
            return 'delivery_confirmed';
        }
        $state = trim((string) ($details['state'] ?? ''));
        if ($state === '') {
            $state = trim((string) ($details['status'] ?? ''));
        }
        $state = strtolower($state);
        if ($state === 'queued') {
            return 'queued';
        }
        if ($state === 'attempted') {
            return 'attempted';
        }
        if ($state === 'failed') {
            return 'failed';
        }
        // Legacy "sent"/"delivered" values (including the old delivered boolean) only prove transport acceptance.
        if (in_array($state, ['accepted', 'sent', 'delivered'], true)
            || ($state === '' && ($details['delivered'] ?? false) === true)) {
            return 'accepted';
        }
        if ($state === 'delivery_confirmed') {
            // A bare label is not delivery evidence; explicit boolean evidence is required above.
            return 'unknown';
        }
        return 'unknown';
    }

    public static function notificationStateLabel(string $state): string
    {
        return match ($state) {
            'queued' => __('در صف', 'omniseller-hub'),
            'attempted' => __('تلاش‌شده (نتیجه نامشخص)', 'omniseller-hub'),
            'accepted' => __('پذیرفته‌شده توسط انتقال‌دهنده ایمیل', 'omniseller-hub'),
            'failed' => __('ناموفق', 'omniseller-hub'),
            'delivery_confirmed' => __('تحویل تأییدشده', 'omniseller-hub'),
            default => __('نامشخص (ثبت قدیمی)', 'omniseller-hub'),
        };
    }

    public static function notificationStateClass(string $state): string
    {
        return match ($state) {
            'accepted', 'delivery_confirmed' => 'ok',
            'failed' => 'danger',
            'attempted' => 'warn',
            default => 'muted',
        };
    }

    public static function historyStatusLabel(string $status): string
    {
        return match ($status) {
            'applied' => __('اعمال‌شده', 'omniseller-hub'),
            'undone' => __('بازگردانده‌شده', 'omniseller-hub'),
            'skipped' => __('ردشده', 'omniseller-hub'),
            'failed' => __('ناموفق', 'omniseller-hub'),
            'pending' => __('در انتظار', 'omniseller-hub'),
            'ending' => __('در حال پایان', 'omniseller-hub'),
            'missing' => __('محصول حذف‌شده', 'omniseller-hub'),
            default => __('نامشخص', 'omniseller-hub'),
        };
    }

    /** Shared color pill class for price history statuses across all screens. */
    public static function historyStatusClass(string $status): string
    {
        return match ($status) {
            'applied', 'undone' => 'ok',
            'failed' => 'danger',
            'skipped', 'pending', 'ending' => 'warn',
            default => 'muted',
        };
    }

    /**
     * Canonical WooCommerce sales report, paginated through wc_get_orders().
     * Refunds are those recorded against included orders in the same creation window.
     */
    public static function salesReport(string $from, string $to): array
    {
        $timezone = wp_timezone();
        $boundsError = '';
        $startTs = 0;
        $endTs = 0;
        try {
            [$startTs, $endTs] = self::localDayBounds($from, $to, $timezone);
        } catch (InvalidArgumentException $error) {
            $boundsError = __('بازه تاریخ گزارش نامعتبر است.', 'omniseller-hub');
        }
        $report = [
            'ok' => false,
            'from' => $from,
            'to' => $to,
            'timezone' => wp_timezone_string(),
            'start_utc' => $boundsError === '' ? gmdate('c', $startTs) : '',
            'end_exclusive_utc' => $boundsError === '' ? gmdate('c', $endTs) : '',
            'included_statuses' => self::INCLUDED_ORDER_STATUSES,
            'excluded_statuses' => self::EXCLUDED_ORDER_STATUSES,
            'orders' => 0,
            'status_counts' => [],
            'currencies' => [],
            'sources' => [],
            'scanned_pages' => 0,
            'scanned_orders' => 0,
            'truncated' => false,
            'page_size' => self::ORDER_PAGE_SIZE,
            'max_orders' => self::ORDER_PAGE_SIZE * self::MAX_ORDER_PAGES,
            'error' => $boundsError,
        ];
        if ($boundsError !== '') {
            return $report;
        }
        if (!function_exists('wc_get_orders')) {
            $report['error'] = __('ووکامرس فعال نیست.', 'omniseller-hub');
            return $report;
        }

        $baseArgs = [
            'type' => 'shop_order',
            'status' => self::INCLUDED_ORDER_STATUSES,
            // Numeric timestamps are UTC in both HPOS and CPT order stores; inclusive bounds cover [start, end).
            'date_created' => $startTs . '...' . ($endTs - 1),
            'limit' => self::ORDER_PAGE_SIZE,
            'paginate' => true,
            // Uppercase ID keeps the legacy WP_Query order store compatible; HPOS maps ID as well.
            'orderby' => 'ID',
            'order' => 'ASC',
            'return' => 'objects',
        ];

        $seen = [];
        try {
            for ($page = 1; $page <= self::MAX_ORDER_PAGES; $page++) {
                $args = $baseArgs;
                $args['page'] = $page;
                $result = wc_get_orders($args);
                if (!is_object($result) || !isset($result->orders) || !is_array($result->orders)) {
                    $report['error'] = __('پاسخ کوئری سفارش ووکامرس نامعتبر بود.', 'omniseller-hub');
                    return $report;
                }
                $report['scanned_pages'] = $page;
                $orders = $result->orders;
                foreach ($orders as $order) {
                    if (!$order instanceof WC_Order) {
                        continue;
                    }
                    $orderId = (int) $order->get_id();
                    if ($orderId > 0) {
                        if (isset($seen[$orderId])) {
                            continue;
                        }
                        $seen[$orderId] = true;
                    }
                    $status = strtolower((string) $order->get_status());
                    if (!self::salesStatusIncluded($status)) {
                        continue;
                    }
                    $currency = strtoupper((string) $order->get_currency());
                    if ($currency === '') {
                        $currency = function_exists('get_woocommerce_currency') ? strtoupper((string) get_woocommerce_currency()) : 'IRR';
                    }
                    if (!isset($report['currencies'][$currency])) {
                        $report['currencies'][$currency] = ['gross' => 0.0, 'refunds' => 0.0, 'net' => 0.0, 'orders' => 0];
                    }
                    $gross = (float) $order->get_total();
                    $refunds = max(0.0, (float) $order->get_total_refunded());
                    $report['orders']++;
                    $report['scanned_orders']++;
                    $report['status_counts'][$status] = (int) ($report['status_counts'][$status] ?? 0) + 1;
                    $report['currencies'][$currency]['gross'] += $gross;
                    $report['currencies'][$currency]['refunds'] += $refunds;
                    $report['currencies'][$currency]['net'] += ($gross - $refunds);
                    $report['currencies'][$currency]['orders']++;
                    // First-party landing attribution stored on the order; missing stays unknown.
                    $source = class_exists('OSH_Orders') ? OSH_Orders::source($order) : '';
                    $sourceKey = $source !== '' ? $source : 'unknown';
                    if (!isset($report['sources'][$sourceKey])) {
                        $report['sources'][$sourceKey] = ['orders' => 0, 'gross' => 0.0, 'refunds' => 0.0, 'net' => 0.0, 'currencies' => []];
                    }
                    if (!isset($report['sources'][$sourceKey]['currencies'][$currency])) {
                        $report['sources'][$sourceKey]['currencies'][$currency] = ['gross' => 0.0, 'refunds' => 0.0, 'net' => 0.0, 'orders' => 0];
                    }
                    $report['sources'][$sourceKey]['orders']++;
                    $report['sources'][$sourceKey]['gross'] += $gross;
                    $report['sources'][$sourceKey]['refunds'] += $refunds;
                    $report['sources'][$sourceKey]['net'] += ($gross - $refunds);
                    $report['sources'][$sourceKey]['currencies'][$currency]['gross'] += $gross;
                    $report['sources'][$sourceKey]['currencies'][$currency]['refunds'] += $refunds;
                    $report['sources'][$sourceKey]['currencies'][$currency]['net'] += ($gross - $refunds);
                    $report['sources'][$sourceKey]['currencies'][$currency]['orders']++;
                }

                if (isset($result->max_num_pages)) {
                    $maxPages = max(1, (int) $result->max_num_pages);
                } elseif (isset($result->total)) {
                    $maxPages = max(1, (int) ceil(((int) $result->total) / self::ORDER_PAGE_SIZE));
                } else {
                    $maxPages = null;
                }
                if ($maxPages !== null) {
                    if ($maxPages > self::MAX_ORDER_PAGES) {
                        $report['truncated'] = true;
                    }
                    if (count($orders) < self::ORDER_PAGE_SIZE || $page >= $maxPages) {
                        break;
                    }
                } else {
                    if (count($orders) < self::ORDER_PAGE_SIZE) {
                        break;
                    }
                    if ($page >= self::MAX_ORDER_PAGES) {
                        $report['truncated'] = true;
                        break;
                    }
                }
            }
            ksort($report['currencies']);
            ksort($report['status_counts']);
            ksort($report['sources']);
            $report['ok'] = true;
        } catch (Throwable $error) {
            $message = function_exists('sanitize_text_field') ? sanitize_text_field($error->getMessage()) : strip_tags($error->getMessage());
            $report['error'] = __('خطا در خواندن سفارش‌ها: ', 'omniseller-hub') . mb_substr($message, 0, 160);
        }
        return $report;
    }

    /**
     * Campaign outcomes from explicit history, ownership and audit evidence.
     * Missing end/restoration evidence is never converted into a restored count.
     */
    public static function campaignReport(string $from, string $to, string $channel = '', int $limit = self::MAX_CAMPAIGNS): array
    {
        global $wpdb;
        $limit = max(1, min($limit, self::MAX_CAMPAIGNS));
        $report = ['ok' => true, 'from' => $from, 'to' => $to, 'channel' => $channel, 'campaigns' => [], 'truncated' => false, 'error' => ''];
        try {
            self::localDayBounds($from, $to, wp_timezone());
        } catch (InvalidArgumentException $error) {
            $report['ok'] = false;
            $report['error'] = __('بازه تاریخ گزارش نامعتبر است.', 'omniseller-hub');
            return $report;
        }
        $rangeStart = $from . ' 00:00:00';
        $rangeEnd = $to . ' 23:59:59';
        $campaignsTable = OSH_Plugin::table('campaigns');
        $historyTable = OSH_Plugin::table('price_history');
        $pricesTable = OSH_Plugin::table('channel_prices');
        $auditTable = OSH_Plugin::table('audit');

        $where = 'start_at <= %s AND end_at >= %s';
        $args = [$rangeEnd, $rangeStart];
        if ($channel !== '') {
            $where .= ' AND FIND_IN_SET(%s, channels) > 0';
            $args[] = $channel;
        }
        $args[] = $limit + 1;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$campaignsTable} WHERE {$where} ORDER BY start_at DESC, id DESC LIMIT %d",
            ...$args
        )) ?: [];
        $truncated = count($rows) > $limit;
        if ($truncated) {
            $rows = array_slice($rows, 0, $limit);
        }
        if (!$rows) {
            return $report;
        }

        $ids = array_map(static fn ($row) => (int) $row->id, $rows);
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        // Fetch evidence for every channel of the selected campaigns once; apply the channel
        // filter to displayed counts in PHP, while unresolved checks always inspect all channels.
        $history = [];
        $filteredHistory = [];
        $historyRows = $wpdb->get_results($wpdb->prepare(
            "SELECT rule_id, channel_key, status, COUNT(*) n FROM {$historyTable} WHERE rule_id IN ({$placeholders}) AND batch_id LIKE %s GROUP BY rule_id, channel_key, status",
            ...array_merge($ids, [$wpdb->esc_like('cmp_') . '%'])
        )) ?: [];
        foreach ($historyRows as $row) {
            $ruleId = (int) $row->rule_id;
            $status = (string) $row->status;
            $count = (int) $row->n;
            $history[$ruleId][$status] = (int) ($history[$ruleId][$status] ?? 0) + $count;
            if ($channel === '' || (string) $row->channel_key === $channel) {
                $filteredHistory[$ruleId][$status] = (int) ($filteredHistory[$ruleId][$status] ?? 0) + $count;
            }
        }

        $owned = [];
        $filteredOwned = [];
        $ownedRows = $wpdb->get_results($wpdb->prepare(
            "SELECT owner_id, channel_key, COUNT(*) n FROM {$pricesTable} WHERE owner_type = 'campaign' AND owner_id IN ({$placeholders}) GROUP BY owner_id, channel_key",
            ...$ids
        )) ?: [];
        foreach ($ownedRows as $row) {
            $ownerId = (int) $row->owner_id;
            $count = (int) $row->n;
            $owned[$ownerId] = (int) ($owned[$ownerId] ?? 0) + $count;
            if ($channel === '' || (string) $row->channel_key === $channel) {
                $filteredOwned[$ownerId] = (int) ($filteredOwned[$ownerId] ?? 0) + $count;
            }
        }

        // Groupwise maximum returns at most one applied/ended audit row per selected campaign,
        // so heavy audit traffic on one campaign cannot crowd out evidence for older campaigns.
        $latestAudit = [];
        $auditRows = $wpdb->get_results($wpdb->prepare(
            "SELECT a.object_id, a.action, a.details
             FROM {$auditTable} a
             INNER JOIN (
                 SELECT object_id, action, MAX(id) AS max_id
                 FROM {$auditTable}
                 WHERE object_type = 'campaign'
                   AND action IN ('campaign_applied','campaign_ended')
                   AND object_id IN ({$placeholders})
                 GROUP BY object_id, action
             ) latest ON latest.max_id = a.id",
            ...$ids
        )) ?: [];
        foreach ($auditRows as $row) {
            $key = (int) $row->object_id . ':' . $row->action;
            $latestAudit[$key] = json_decode((string) $row->details, true) ?: [];
        }

        $failedAudit = [];
        $failedRows = $wpdb->get_results($wpdb->prepare(
            "SELECT object_id, COUNT(*) n FROM {$auditTable} WHERE object_type = 'campaign' AND action = 'campaign_failed' AND object_id IN ({$placeholders}) GROUP BY object_id",
            ...$ids
        )) ?: [];
        foreach ($failedRows as $row) {
            $failedAudit[(int) $row->object_id] = (int) $row->n;
        }

        $campaigns = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $fullCounts = $history[$id] ?? [];
            $counts = $channel === '' ? $fullCounts : ($filteredHistory[$id] ?? []);
            $appliedOpen = (int) ($counts['applied'] ?? 0);
            $restored = (int) ($counts['undone'] ?? 0);
            $skipped = (int) ($counts['skipped'] ?? 0);
            $failedHistory = (int) ($counts['failed'] ?? 0);
            $known = $appliedOpen + $restored + $skipped + $failedHistory;
            $unknownHistory = max(0, array_sum($counts) - $known);
            $fullAppliedOpen = (int) ($fullCounts['applied'] ?? 0);
            $fullRestored = (int) ($fullCounts['undone'] ?? 0);
            $fullSkipped = (int) ($fullCounts['skipped'] ?? 0);
            $fullFailedHistory = (int) ($fullCounts['failed'] ?? 0);
            $fullUnknownHistory = max(0, array_sum($fullCounts) - ($fullAppliedOpen + $fullRestored + $fullSkipped + $fullFailedHistory));
            $fullHistoryTotal = array_sum($fullCounts);
            $applyDetails = $latestAudit[$id . ':campaign_applied'] ?? null;
            $endDetails = $latestAudit[$id . ':campaign_ended'] ?? null;
            $applySkipped = $applyDetails !== null && isset($applyDetails['skipped']) ? (int) $applyDetails['skipped'] : null;
            $applyAuditApplied = $applyDetails !== null && isset($applyDetails['applied']) ? max(0, (int) $applyDetails['applied']) : null;
            $endRestoredClaim = $endDetails !== null ? max(0, (int) ($endDetails['restored'] ?? 0)) : 0;
            $ownedCount = (int) (($channel === '' ? $owned[$id] ?? 0 : $filteredOwned[$id] ?? 0));
            $fullOwnedCount = (int) ($owned[$id] ?? 0);
            $failed = $failedHistory + (int) ($failedAudit[$id] ?? 0);
            $status = OSH_Campaigns::normalizeStatus((string) $row->status);
            $reasons = [];
            if ($status !== 'ACTIVE' && $fullAppliedOpen > 0) {
                $reasons[] = __('ردیف‌های اعمال‌شده بدون وضعیت فعال', 'omniseller-hub');
            }
            if ($status !== 'ACTIVE' && $fullOwnedCount > 0) {
                $reasons[] = __('مالکیت کانال باقی‌مانده', 'omniseller-hub');
            }
            if ($fullUnknownHistory > 0) {
                $reasons[] = __('وضعیت تاریخچه نامشخص (', 'omniseller-hub') . $fullUnknownHistory . ')';
            }
            if (in_array($status, ['COMPLETED', 'CANCELLED'], true) && $fullHistoryTotal === 0 && $endDetails === null) {
                $reasons[] = __('شاهد پایان/بازگردانی ثبت نشده', 'omniseller-hub');
            }
            if ($endRestoredClaim > $fullRestored) {
                $reasons[] = __('تاریخچه با شاهد پایان همخوانی ندارد', 'omniseller-hub');
            }
            if ($applyAuditApplied !== null && $applyAuditApplied > $fullHistoryTotal) {
                $reasons[] = __('تاریخچه اعمال ناقص است', 'omniseller-hub');
            }
            $campaigns[] = [
                'id' => $id,
                'name' => (string) $row->name,
                'status' => $status,
                'channels' => (string) $row->channels,
                'start_at' => (string) $row->start_at,
                'end_at' => (string) $row->end_at,
                'applied_open' => $appliedOpen,
                'restored' => $restored,
                'skipped' => $skipped,
                'apply_skipped' => $applySkipped,
                'failed' => $failed,
                'owned' => $ownedCount,
                'unknown_history' => $unknownHistory,
                'unresolved' => count($reasons) > 0,
                'unresolved_reasons' => $reasons,
                'end_evidence' => $endDetails !== null || $fullHistoryTotal > 0,
            ];
        }
        $report['campaigns'] = $campaigns;
        $report['truncated'] = $truncated;
        return $report;
    }

    /** Bounded recent notification states with legacy-safe normalization. */
    public static function notificationReport(int $limit = self::MAX_NOTIFICATION_ROWS): array
    {
        global $wpdb;
        $limit = max(1, min($limit, self::MAX_NOTIFICATION_ROWS));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . OSH_Plugin::table('audit') . " WHERE action = 'automation_notify' ORDER BY id DESC LIMIT %d",
            $limit
        )) ?: [];
        $counts = array_fill_keys(self::NOTIFICATION_STATES, 0);
        $items = [];
        foreach ($rows as $row) {
            $details = json_decode((string) $row->details, true);
            $details = is_array($details) ? $details : [];
            $state = self::notificationState($details);
            $counts[$state]++;
            $items[] = [
                'id' => (int) $row->id,
                'created_at' => (string) $row->created_at,
                'object_id' => (int) $row->object_id,
                'rule' => isset($details['rule']) ? (int) $details['rule'] : 0,
                'recipient' => sanitize_email((string) ($details['recipient'] ?? '')),
                'state' => $state,
                'label' => self::notificationStateLabel($state),
                'class' => self::notificationStateClass($state),
                'error' => mb_substr(sanitize_text_field((string) ($details['error'] ?? '')), 0, 200),
                'legacy' => !isset($details['status']) && !isset($details['state']),
            ];
        }
        return ['items' => $items, 'counts' => $counts, 'scanned' => count($items), 'limit' => $limit];
    }
}
