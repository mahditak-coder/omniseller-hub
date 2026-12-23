<?php
/**
 * Per product/channel publication state with drift detection.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Channel_State
{
    public const STATES = ['draft', 'queued', 'published', 'unpublished', 'blocked', 'failed', 'unknown'];
    public const TABLE = 'channel_product_state';

    /** @param array{remote_id?:string, fingerprint?:string, error?:string|null} $extra */
    public static function record(int $productId, int $variationId, string $channel, string $state, array $extra = []): bool
    {
        global $wpdb;
        if ($productId < 1 || !in_array($state, self::STATES, true) || !OSH_Connector_Registry::get($channel)) {
            return false;
        }
        $table = OSH_Plugin::table(self::TABLE);
        $existing = self::get($productId, $variationId, $channel);
        $data = ['state' => $state, 'updated_at' => current_time('mysql')];
        if (array_key_exists('remote_id', $extra)) {
            $data['remote_id'] = substr((string) $extra['remote_id'], 0, 190);
        }
        if (array_key_exists('fingerprint', $extra)) {
            $data['fingerprint'] = substr((string) $extra['fingerprint'], 0, 32);
        }
        if (array_key_exists('error', $extra)) {
            $data['error'] = $extra['error'] === null || $extra['error'] === '' ? null : mb_substr((string) $extra['error'], 0, 300);
        }
        if (array_key_exists('remote_kind', $extra)) {
            $data['remote_kind'] = in_array($extra['remote_kind'], ['text', 'photo', 'video'], true) ? $extra['remote_kind'] : '';
        }
        if ($state === 'published') {
            $data['last_confirmed_at'] = current_time('mysql');
        }
        $previousState = $existing ? (string) $existing->state : '';
        if ($existing) {
            $saved = $wpdb->update($table, $data, ['id' => (int) $existing->id]) !== false;
        } else {
            $data += [
                'product_id' => $productId,
                'variation_id' => $variationId,
                'channel_key' => $channel,
                'created_at' => current_time('mysql'),
            ];
            $saved = $wpdb->insert($table, $data) !== false;
        }
        if ($saved && $previousState !== $state && class_exists('OSH_Plugin')) {
            OSH_Plugin::audit('channel_state_changed', 'product', $productId, [
                'channel' => $channel,
                'variation_id' => $variationId,
                'from' => $previousState !== '' ? $previousState : 'none',
                'to' => $state,
            ]);
        }
        return $saved;
    }

    public static function get(int $productId, int $variationId, string $channel): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . OSH_Plugin::table(self::TABLE) . ' WHERE product_id = %d AND variation_id = %d AND channel_key = %s',
            $productId,
            $variationId,
            $channel
        )) ?: null;
    }

    public static function recent(int $limit = 50): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table(self::TABLE) . ' ORDER BY updated_at DESC, id DESC LIMIT %d', max(1, $limit)));
    }

    public static function summary(): array
    {
        global $wpdb;
        return $wpdb->get_results('SELECT channel_key, state, COUNT(*) n FROM ' . OSH_Plugin::table(self::TABLE) . ' GROUP BY channel_key, state ORDER BY channel_key, state');
    }

    /**
     * Channel-level coordination summary for operation dashboards:
     * coordinated / pending / failed / needs_review, with reason, last
     * confirmed publication and the allowed next action. Drift means the site
     * changed while the channel post has not been updated yet.
     *
     * @return array{status:string,label:string,reason:string,last_success:string,next_action:array{key:string,label:string},counts:array<string,int>,drift:int,active_jobs:int}
     */
    public static function coordination(string $channel): array
    {
        global $wpdb;
        $counts = ['published' => 0, 'pending' => 0, 'failed' => 0, 'needs_review' => 0, 'unpublished' => 0];
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . OSH_Plugin::table(self::TABLE) . ' WHERE channel_key = %s AND variation_id = 0',
            $channel
        )) ?: [];
        $lastSuccess = '';
        $drift = 0;
        $reviewReason = '';
        $failureReason = '';
        $priceMap = [];
        if ($rows) {
            $productIds = array_values(array_unique(array_map(static fn ($row) => (int) ($row->variation_id ?: $row->product_id), $rows)));
            if (class_exists('OSH_Utils')) {
                OSH_Utils::primeProductCaches($productIds);
            }
            $productPlaceholders = implode(',', array_fill(0, count($productIds), '%d'));
            $priceRows = $wpdb->get_results($wpdb->prepare(
                'SELECT product_id, variation_id, price FROM ' . OSH_Plugin::table('channel_prices') . " WHERE channel_key = %s AND product_id IN ({$productPlaceholders})",
                ...array_merge([$channel], $productIds)
            )) ?: [];
            foreach ($priceRows as $priceRow) {
                $priceMap[(int) $priceRow->product_id . ':' . (int) $priceRow->variation_id] = (float) $priceRow->price;
            }
        }
        foreach ($rows as $row) {
            $state = (string) $row->state;
            $error = trim((string) $row->error);
            $confirmed = (string) ($row->last_confirmed_at ?? '');
            if ($state === 'published') {
                if (trim((string) $row->remote_id) !== '' && $confirmed > $lastSuccess) {
                    $lastSuccess = $confirmed;
                }
                if (trim((string) $row->remote_id) === '') {
                    $counts['needs_review']++;
                    if ($reviewReason === '') {
                        $reviewReason = __('شناسهٔ پیام کانال ذخیره نشده است', 'omniseller-hub');
                    }
                } elseif (self::drifted($row, null, $priceMap)) {
                    $counts['needs_review']++;
                    $drift++;
                    if ($reviewReason === '') {
                        $reviewReason = __('تغییر سایت بدون به‌روزرسانی آگهی کانال', 'omniseller-hub');
                    }
                } elseif ($error !== '') {
                    $counts['needs_review']++;
                    if ($reviewReason === '') {
                        $reviewReason = $error;
                    }
                } else {
                    $counts['published']++;
                }
            } elseif ($state === 'failed') {
                $counts['failed']++;
                if ($failureReason === '' && $error !== '') {
                    $failureReason = $error;
                }
            } elseif (in_array($state, ['unknown', 'blocked'], true)) {
                $counts['needs_review']++;
                if ($reviewReason === '' && $error !== '') {
                    $reviewReason = $error;
                }
            } elseif ($state === 'queued') {
                $counts['pending']++;
            } else {
                $counts['unpublished']++;
            }
        }
        $jobsTable = OSH_Plugin::table('jobs');
        $activeJobs = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$jobsTable} WHERE channel_key = %s AND action IN ('publish_product','sync_product','unpublish_product') AND status IN ('pending','running')",
            $channel
        ));
        $latestErrorRow = $wpdb->get_row($wpdb->prepare(
            "SELECT error, updated_at FROM {$jobsTable} WHERE channel_key = %s AND action IN ('publish_product','sync_product','unpublish_product') AND status IN ('failed','unknown') AND error IS NOT NULL AND error <> '' ORDER BY updated_at DESC, id DESC LIMIT 1",
            $channel
        ));
        $latestError = $latestErrorRow ? (string) $latestErrorRow->error : '';
        $latestErrorFresh = $latestErrorRow && ($lastSuccess === '' || (string) $latestErrorRow->updated_at >= $lastSuccess);
        // Needs-review reasons (drift / unknown / blocked) are the primary
        // explanation; a failed item is the fallback. A stale job error older
        // than the last confirmed success is never shown.
        $reason = $reviewReason !== '' ? $reviewReason : $failureReason;
        if ($counts['needs_review'] > 0) {
            $status = 'needs_review';
            $next = ['key' => 'review', 'label' => __('علت خطا یا تغییر سایت را بررسی و آگهی نیازمند بررسی را همگام‌سازی یا تطبیق کنید.', 'omniseller-hub')];
        } elseif ($counts['failed'] > 0) {
            $status = 'failed';
            $next = ['key' => 'retry', 'label' => __('ارسال‌های ناموفق را از صفحهٔ «بررسی و تعمیر» بررسی و پس از رفع علت دوباره تلاش کنید.', 'omniseller-hub')];
        } elseif ($counts['pending'] > 0 || $activeJobs > 0) {
            $status = 'pending';
            $next = ['key' => 'wait', 'label' => __('صبر کنید تا صف تمام شود؛ در صورت طولانی شدن، لاک‌های کهنه را بازیابی کنید.', 'omniseller-hub')];
        } else {
            $status = 'coordinated';
            $next = ['key' => 'none', 'label' => __('هماهنگ است؛ تغییری نیاز نیست.', 'omniseller-hub')];
        }
        if ($reason === '' && $latestErrorFresh && in_array($status, ['failed', 'needs_review'], true)) {
            $reason = $latestError;
        }
        $labels = [
            'coordinated' => __('هماهنگ', 'omniseller-hub'),
            'pending' => __('در انتظار', 'omniseller-hub'),
            'failed' => __('ناموفق', 'omniseller-hub'),
            'needs_review' => __('نیازمند بررسی', 'omniseller-hub'),
        ];
        return [
            'status' => $status,
            'label' => $labels[$status],
            'reason' => $reason,
            'last_success' => $lastSuccess,
            'next_action' => $next,
            'counts' => $counts,
            'drift' => $drift,
            'active_jobs' => $activeJobs,
        ];
    }

    /** Stable fingerprint of what a channel post represents, including price, template and media. */
    public static function fingerprint($product, string $channel = '', ?array $channelPriceMap = null): string
    {
        if (!$product instanceof WC_Product) {
            return '';
        }
        $productId = (int) $product->get_id();
        $channelPrice = $channel !== '' ? ($channelPriceMap !== null ? ($channelPriceMap[$productId . ':0'] ?? null) : OSH_Plugin::channelPrice($productId, $channel)) : null;
        $template = $channel !== '' ? (int) get_post_meta((int) $product->get_id(), '_osh_template_' . $channel, true) : 0;
        $caption = $channel !== '' ? (string) get_post_meta((int) $product->get_id(), '_osh_caption_' . $channel, true) : '';
        $media = class_exists('OSH_Media') ? OSH_Media::identity($product) : 'text';
        $parts = [
            $product->get_id(),
            $product->get_regular_price(),
            $product->get_sale_price(),
            $product->get_stock_quantity(),
            $product->get_stock_status(),
            $product->get_date_modified() ? $product->get_date_modified()->getTimestamp() : 0,
            $channelPrice === null ? '' : $channelPrice,
            $template,
            $caption,
            $media,
        ];
        // Variable products represent a variation price/stock range, so a
        // variation edit must make the published parent post visibly stale.
        if ($product->is_type('variable')) {
            $children = array_map('intval', $product->get_children());
            sort($children);
            foreach ($children as $variationId) {
                $variation = wc_get_product($variationId);
                if (!$variation) {
                    $parts[] = 'v' . $variationId . ':missing';
                    continue;
                }
                $variationChannel = $channel !== '' ? ($channelPriceMap !== null ? ($channelPriceMap[$productId . ':' . $variationId] ?? null) : OSH_Plugin::channelPrice($productId, $channel, $variationId)) : null;
                $parts[] = implode(':', [
                    'v' . $variationId,
                    $variation->get_regular_price(),
                    $variation->get_sale_price(),
                    $variation->get_price(),
                    $variation->get_stock_quantity(),
                    $variation->get_stock_status(),
                    $variation->get_date_modified() ? $variation->get_date_modified()->getTimestamp() : 0,
                    $variationChannel === null ? '' : $variationChannel,
                ]);
            }
        }
        return md5(implode('|', $parts));
    }

    /** The product changed after the channel last confirmed this state. */
    public static function drifted(object $row, $product = null, ?array $channelPriceMap = null): bool
    {
        if (!is_object($product)) {
            $product = wc_get_product((int) ($row->variation_id ?: $row->product_id));
        }
        if (!$product) {
            return true;
        }
        return (string) $row->fingerprint !== '' && (string) $row->fingerprint !== self::fingerprint($product, (string) $row->channel_key, $channelPriceMap);
    }
}
