<?php
/**
 * Standalone campaign announcements: independent from product ads, with one
 * durable status row per channel/message part.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Campaign_Announcements
{
    public const TEMPLATES = ['price_only', 'before_after', 'before_after_percent'];
    public const LINK_MODES = ['channel', 'site'];
    public const STATUSES = ['pending', 'done', 'failed', 'unknown', 'needs_review'];
    private const MAX_BUTTONS_PER_PART = 50;

    private static function endMarker(): string
    {
        return __('⏹ پایان کمپین', 'omniseller-hub');
    }
    private const CHUNK_RESERVE = 20;

    public static function table(): string
    {
        return OSH_Plugin::table('campaign_announcements');
    }

    public static function partsTable(): string
    {
        return OSH_Plugin::table('campaign_announcement_parts');
    }

    public static function templateLabel(string $template): string
    {
        return match ($template) {
            'price_only' => __('فقط قیمت جدید', 'omniseller-hub'),
            'before_after' => __('قیمت قبل و بعد', 'omniseller-hub'),
            'before_after_percent' => __('قیمت قبل و بعد + درصد', 'omniseller-hub'),
            default => $template,
        };
    }

    public static function linkModeLabel(string $mode): string
    {
        return match ($mode) {
            'site' => __('لینک عمومی سایت محصول (به‌جای لینک پیام کانال)', 'omniseller-hub'),
            default => __('لینک پیام قبلی محصول در همان کانال', 'omniseller-hub'),
        };
    }

    private static function normalizeLinkMode(string $linkMode): string
    {
        $linkMode = sanitize_key($linkMode);
        return in_array($linkMode, self::LINK_MODES, true) ? $linkMode : 'channel';
    }

    private static function shortLabel(string $label): string
    {
        $label = trim($label);
        if (mb_strlen($label) <= 30) {
            return $label;
        }
        return mb_substr($label, 0, 29) . '…';
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'done' => __('منتشرشده', 'omniseller-hub'),
            'failed' => __('ناموفق', 'omniseller-hub'),
            'unknown' => __('نامشخص', 'omniseller-hub'),
            'needs_review' => __('نیازمند بررسی', 'omniseller-hub'),
            'pending' => __('در انتظار', 'omniseller-hub'),
            default => $status,
        };
    }

    public static function policy(): string
    {
        $policy = (string) get_option('osh_campaign_announcement_policy', 'keep');
        return in_array($policy, ['keep', 'notice'], true) ? $policy : 'keep';
    }

    private static function appliedPrices(int $campaignId): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT product_id, variation_id, channel_key, old_price, new_price FROM ' . OSH_Plugin::table('price_history') . " WHERE rule_id = %d AND batch_id LIKE %s AND status = 'applied' ORDER BY id ASC",
            $campaignId,
            $wpdb->esc_like('cmp_') . '%'
        )) ?: [];
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->product_id . ':' . (int) $row->variation_id . ':' . (string) $row->channel_key] = $row;
        }
        return $map;
    }

    /**
     * Builds per-channel announcement entries from real campaign prices and
     * links without writing anything. Shared by preview() and create().
     *
     * @param string[] $channels
     * @return array{ok:bool,error?:string,campaign?:object,channels?:string[],entries?:array<string,array<int,array{line:string,button:?array{text:string,url:string},status:string}>>,warnings?:string[],warnings_by_channel?:array<string,string[]>,link_mode?:string,template?:string}
     */
    private static function buildPlan(int $campaignId, string $template, array $channels, string $linkMode): array
    {
        global $wpdb;
        if (!OSH_Plugin::wooActive()) {
            return ['ok' => false, 'error' => __('ووکامرس فعال نیست.', 'omniseller-hub')];
        }
        if (!in_array($template, self::TEMPLATES, true)) {
            return ['ok' => false, 'error' => __('قالب اطلاعیه نامعتبر است.', 'omniseller-hub')];
        }
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $campaignId));
        if (!$campaign) {
            return ['ok' => false, 'error' => __('کمپین پیدا نشد.', 'omniseller-hub')];
        }
        if (OSH_Campaigns::normalizeStatus((string) $campaign->status) !== 'ACTIVE') {
            return ['ok' => false, 'error' => __('فقط کمپین فعال قابل ارسال اطلاعیه است.', 'omniseller-hub')];
        }
        $allowed = OSH_Plugin::messagingChannelKeys();
        $channels = array_values(array_unique(array_intersect(array_map('sanitize_key', $channels), $allowed)));
        if (!$channels) {
            return ['ok' => false, 'error' => __('حداقل یک کانال پیام‌رسان فعال برای این کمپین انتخاب کنید.', 'omniseller-hub')];
        }
        $linkMode = self::normalizeLinkMode($linkMode);
        $entries = array_fill_keys($channels, []);
        $warnings = [];
        $warningsByChannel = array_fill_keys($channels, []);
        $warn = static function (string $message, string $channel = '') use (&$warnings, &$warningsByChannel): void {
            if (count($warnings) < 100) {
                $warnings[] = $message;
            }
            if ($channel !== '' && isset($warningsByChannel[$channel]) && count($warningsByChannel[$channel]) < 100) {
                $warningsByChannel[$channel][] = $message;
            }
        };
        $history = self::appliedPrices($campaignId);
        OSH_Campaigns::streamTargets($campaign, static function (array $target) use (&$entries, $warn, $channels, $template, $history, $linkMode, $campaignId): void {
            $productId = (int) $target['product_id'];
            $variationId = (int) $target['variation_id'];
            $label = (string) $target['label'];
            foreach ($channels as $channel) {
                $base = 0.0;
                $new = 0.0;
                $channelHistory = $history[$productId . ':' . $variationId . ':' . $channel] ?? null;
                if ($channelHistory && (float) $channelHistory->old_price > 0 && (float) $channelHistory->new_price > 0) {
                    $base = (float) $channelHistory->old_price;
                    $new = (float) $channelHistory->new_price;
                } else {
                    // Site-price campaign: only an ad that follows the site price (no
                    // explicit channel price row) reflects this campaign. A channel
                    // override that the campaign did not touch is never announced
                    // with site prices.
                    $channelRow = OSH_Plugin::channelPriceRow($productId, $channel, $variationId);
                    $explicitChannelPrice = $channelRow && (float) $channelRow->price > 0;
                    $siteHistory = $explicitChannelPrice ? null : ($history[$productId . ':' . $variationId . ':woocommerce'] ?? null);
                    if ($siteHistory && (float) $siteHistory->new_price > 0) {
                        $new = (float) $siteHistory->new_price;
                        $base = (float) $siteHistory->old_price;
                        if ($base <= 0) {
                            $base = (float) $target['item']->get_regular_price();
                        }
                    }
                }
                if ($base <= 0 || $new <= 0 || abs($base - $new) <= 0.009) {
                    $warn(sprintf(__('قیمت اعمال‌شدهٔ کمپین برای «%1$s» در %2$s پیدا نشد؛ در اطلاعیه نیامد.', 'omniseller-hub'), $label, OSH_Plugin::channelLabel($channel)), $channel);
                    continue;
                }
                $percent = (int) round(OSH_Pricing::deltaPercent($base, $new));
                $line = match ($template) {
                    'price_only' => sprintf('%s — %s: %s', $label, __('قیمت جدید', 'omniseller-hub'), self::money($new)),
                    'before_after_percent' => sprintf('%s — %s: %s · %s: %s (%d%%)', $label, __('قبل', 'omniseller-hub'), self::money($base), __('بعد', 'omniseller-hub'), self::money($new), $percent),
                    default => sprintf('%s — %s: %s · %s: %s', $label, __('قبل', 'omniseller-hub'), self::money($base), __('بعد', 'omniseller-hub'), self::money($new)),
                };
                $button = null;
                if ($linkMode === 'site') {
                    $url = self::publicProductLink($productId, $channel, $campaignId);
                    if ($url !== '') {
                        $button = ['text' => sprintf(__('مشاهده محصول «%s» در سایت', 'omniseller-hub'), self::shortLabel($label)), 'url' => $url];
                    } else {
                        $line .= "\n⚠️ " . __('نشانی عمومی محصول معتبر نیست؛ لینک سایت برای این محصول ساخته نشد.', 'omniseller-hub');
                        $warn(sprintf(__('نشانی عمومی محصول «%1$s» در %2$s معتبر نیست؛ بدون دکمه نمایش داده شد.', 'omniseller-hub'), $label, OSH_Plugin::channelLabel($channel)), $channel);
                    }
                } else {
                    $url = self::confirmedLink($productId, $channel);
                    if ($url !== '') {
                        $button = ['text' => sprintf(__('مشاهده آگهی «%s» در کانال', 'omniseller-hub'), self::shortLabel($label)), 'url' => $url];
                    } else {
                        $line .= "\n⚠️ " . sprintf(__('وضعیت: لینک پیام قبلی این محصول در کانال %s موجود نیست؛ لینک سایت استفاده نشد.', 'omniseller-hub'), OSH_Plugin::channelLabel($channel));
                        $warn(sprintf(__('برای «%1$s» در %2$s لینک پیام کانال موجود نیست؛ محصول با وضعیت مشخص نمایش داده شد.', 'omniseller-hub'), $label, OSH_Plugin::channelLabel($channel)), $channel);
                    }
                }
                $entries[$channel][] = ['line' => $line, 'button' => $button, 'status' => $button ? $linkMode : 'missing'];
            }
        });
        return [
            'ok' => true,
            'campaign' => $campaign,
            'channels' => $channels,
            'entries' => $entries,
            'warnings' => $warnings,
            'warnings_by_channel' => $warningsByChannel,
            'link_mode' => $linkMode,
            'template' => $template,
        ];
    }

    /**
     * Server-side preview of the exact text and inline buttons per channel.
     * Writes nothing and never sends.
     *
     * @param string[] $channels
     * @return array{ok:bool,error?:string,campaign?:array{id:int,name:string},template?:string,link_mode?:string,channels?:array<string,array<string,mixed>>,warnings?:string[],has_ready?:bool}
     */
    public static function preview(int $campaignId, string $template, array $channels, string $linkMode = 'channel'): array
    {
        $plan = self::buildPlan($campaignId, $template, $channels, $linkMode);
        if (empty($plan['ok'])) {
            return ['ok' => false, 'error' => (string) ($plan['error'] ?? __('پیش‌نمایش اعلان ممکن نشد.', 'omniseller-hub'))];
        }
        $channelPreviews = [];
        foreach ($plan['channels'] as $channel) {
            $entries = $plan['entries'][$channel] ?? [];
            $chunks = $entries ? self::splitParts((string) $plan['campaign']->name, $entries) : [];
            $total = count($chunks);
            $parts = [];
            $buttonsCount = 0;
            foreach ($chunks as $index => $chunk) {
                $parts[] = [
                    'part_no' => $index + 1,
                    'parts_total' => $total,
                    'text' => (string) $chunk['text'],
                    'length' => mb_strlen((string) $chunk['text']),
                    'buttons' => $chunk['buttons'],
                ];
                $buttonsCount += count($chunk['buttons']);
            }
            $channelPreviews[$channel] = [
                'label' => OSH_Plugin::channelLabel($channel),
                'parts' => $parts,
                'lines' => count($entries),
                'buttons' => $buttonsCount,
                'warnings' => $plan['warnings_by_channel'][$channel] ?? [],
                'status' => $parts ? 'ready' : 'empty',
                'empty_reason' => $parts ? '' : __('هیچ محصولی با قیمت اعمال‌شدهٔ کمپین برای این کانال پیدا نشد.', 'omniseller-hub'),
            ];
        }
        $hasReady = false;
        foreach ($channelPreviews as $channelPreview) {
            if (!empty($channelPreview['parts'])) {
                $hasReady = true;
                break;
            }
        }
        return [
            'ok' => true,
            'campaign' => ['id' => (int) $plan['campaign']->id, 'name' => (string) $plan['campaign']->name],
            'template' => (string) $plan['template'],
            'link_mode' => (string) $plan['link_mode'],
            'channels' => $channelPreviews,
            'warnings' => $plan['warnings'],
            'has_ready' => $hasReady,
        ];
    }

    /**
     * Creates one announcement and its per-channel parts, then queues one job
     * per part. Nothing is sent directly in the request.
     *
     * @param string[] $channels
     * @return array{ok:bool, id?:int, parts?:int, queued?:int, warnings?:string[], error?:string, link_mode?:string}
     */
    public static function create(int $campaignId, string $template, array $channels, string $linkMode = 'channel'): array
    {
        global $wpdb;
        $plan = self::buildPlan($campaignId, $template, $channels, $linkMode);
        if (empty($plan['ok'])) {
            return ['ok' => false, 'error' => (string) ($plan['error'] ?? __('ساخت اطلاعیه ممکن نشد.', 'omniseller-hub'))];
        }
        $campaign = $plan['campaign'];
        $channels = $plan['channels'];
        $linkMode = (string) $plan['link_mode'];
        $warnings = $plan['warnings'];
        $now = current_time('mysql');
        $inserted = $wpdb->insert(self::table(), [
            'campaign_id' => $campaignId,
            'template' => $template,
            'channels' => implode(',', $channels),
            'link_mode' => $linkMode,
            'status' => 'pending',
            'created_by' => get_current_user_id(),
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s']);
        if (!$inserted) {
            return ['ok' => false, 'error' => __('ثبت اطلاعیه ناموفق بود.', 'omniseller-hub')];
        }
        $announcementId = (int) $wpdb->insert_id;
        $partCount = 0;
        $queuedCount = 0;
        foreach ($channels as $channel) {
            $entries = $plan['entries'][$channel] ?? [];
            if (!$entries) {
                $reason = __('هیچ محصولی با قیمت اعمال‌شدهٔ کمپین برای این کانال پیدا نشد.', 'omniseller-hub');
                $warnings[] = OSH_Plugin::channelLabel($channel) . ': ' . $reason;
                self::insertPart($announcementId, $channel, 1, 1, '', [], 'failed', $reason);
                $partCount++;
                continue;
            }
            $chunks = self::splitParts((string) $campaign->name, $entries);
            $total = count($chunks);
            foreach ($chunks as $index => $chunk) {
                $partNo = $index + 1;
                $partId = self::insertPart($announcementId, $channel, $partNo, $total, (string) $chunk['text'], $chunk['buttons'], 'pending', '');
                $partCount++;
                if ($partId > 0 && self::enqueuePart($announcementId, $channel, $partNo, (string) $chunk['text'], $partId, $chunk['buttons'])) {
                    $queuedCount++;
                }
            }
        }
        self::refreshStatus($announcementId);
        OSH_Plugin::audit('campaign_announcement_created', 'campaign', $campaignId, [
            'announcement_id' => $announcementId,
            'template' => $template,
            'link_mode' => $linkMode,
            'channels' => $channels,
            'parts' => $partCount,
            'queued' => $queuedCount,
            'warnings' => count($warnings),
        ]);
        return ['ok' => true, 'id' => $announcementId, 'parts' => $partCount, 'queued' => $queuedCount, 'warnings' => $warnings, 'link_mode' => $linkMode];
    }

    private static function insertPart(int $announcementId, string $channel, int $partNo, int $total, string $text, array $buttons, string $status, string $error): int
    {
        global $wpdb;
        $now = current_time('mysql');
        $inserted = $wpdb->replace(self::partsTable(), [
            'announcement_id' => $announcementId,
            'channel_key' => $channel,
            'part_no' => $partNo,
            'parts_total' => $total,
            'text' => $text,
            'buttons' => $buttons ? wp_json_encode($buttons, JSON_UNESCAPED_UNICODE) : null,
            'status' => $status,
            'remote_id' => '',
            'job_id' => 0,
            'error' => $error !== '' ? mb_substr($error, 0, 300) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']);
        return $inserted ? (int) $wpdb->insert_id : 0;
    }

    /** Queues one part unless a done row with a remote id already exists. */
    public static function enqueuePart(int $announcementId, string $channel, int $partNo, string $text, int $partId = 0, array $buttons = []): bool
    {
        global $wpdb;
        if ($partId < 1) {
            $part = self::part($announcementId, $channel, $partNo);
            $partId = $part ? (int) $part->id : 0;
        }
        if ($partId < 1) {
            return false;
        }
        $part = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::partsTable() . ' WHERE id = %d', $partId));
        if (!$part || ((string) $part->status === 'done' && (string) $part->remote_id !== '')) {
            return false;
        }
        if (in_array((string) $part->status, ['unknown', 'needs_review'], true)) {
            return false;
        }
        // Write the pending state before enqueueing so a fast worker that
        // finishes the job immediately can never be overwritten as pending.
        $wpdb->update(self::partsTable(), [
            'status' => 'pending',
            'error' => null,
            'updated_at' => current_time('mysql'),
        ], ['id' => $partId], ['%s', '%s', '%s'], ['%d']);
        $payload = [
            'announcement_id' => $announcementId,
            'part_no' => $partNo,
            'channel' => $channel,
            'text' => $text,
        ];
        if ($buttons) {
            $payload['buttons'] = array_values($buttons);
        }
        $jobId = OSH_Queue::enqueue($channel, 'announce_campaign', $payload, 'announce:' . $announcementId . ':' . $channel . ':' . $partNo);
        if ($jobId < 1) {
            $wpdb->update(self::partsTable(), ['status' => 'failed', 'error' => __('صف‌بندی اطلاعیه ناموفق بود.', 'omniseller-hub'), 'updated_at' => current_time('mysql')], ['id' => $partId], ['%s', '%s', '%s'], ['%d']);
            return false;
        }
        // Only attach the job id; never touch the status a worker may already have set.
        $wpdb->update(self::partsTable(), [
            'job_id' => $jobId,
            'updated_at' => current_time('mysql'),
        ], ['id' => $partId], ['%d', '%s'], ['%d']);
        return true;
    }

    /** Sends one already built message part; called by the connector job. */
    public static function jobFinalized(object $job, array $result, string $finalStatus): void
    {
        global $wpdb;
        $payload = json_decode((string) $job->payload, true) ?: [];
        $announcementId = (int) ($payload['announcement_id'] ?? 0);
        $partNo = (int) ($payload['part_no'] ?? 0);
        $channel = (string) $job->channel_key;
        if ($announcementId < 1 || $partNo < 1) {
            return;
        }
        $part = self::part($announcementId, $channel, $partNo);
        if (!$part) {
            return;
        }
        $isEdit = (string) $job->action === 'announce_campaign_edit';
        $status = match ($finalStatus) {
            'done' => 'done',
            'pending' => 'pending',
            'unknown' => 'unknown',
            default => $isEdit ? 'needs_review' : 'failed',
        };
        $update = [
            'status' => $status,
            'updated_at' => current_time('mysql'),
        ];
        if ($finalStatus === 'done') {
            $remoteId = trim((string) ($result['external_id'] ?? ''));
            $update['remote_id'] = $remoteId !== '' ? substr($remoteId, 0, 190) : (string) $part->remote_id;
            $update['error'] = null;
        } else {
            $update['error'] = mb_substr((string) ($result['error'] ?? __('خطای نامشخص', 'omniseller-hub')), 0, 300);
        }
        $wpdb->update(self::partsTable(), $update, ['id' => (int) $part->id], null, ['%d']);
        self::refreshStatus($announcementId);
    }

    /** Derives the header status atomically from the current part rows. */
    public static function refreshStatus(int $announcementId): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . ' a SET a.status = (SELECT CASE '
            . "WHEN COUNT(*) = 0 THEN 'failed' "
            . "WHEN SUM(p.status = 'pending') > 0 THEN 'pending' "
            . "WHEN SUM(p.status IN ('unknown','needs_review')) > 0 THEN 'needs_review' "
            . "WHEN SUM(p.status = 'failed') > 0 THEN 'failed' "
            . "ELSE 'done' END FROM " . self::partsTable() . ' p WHERE p.announcement_id = a.id), a.updated_at = %s WHERE a.id = %d',
            current_time('mysql'),
            $announcementId
        ));
    }

    /** Persian label for a campaign status (used by the announcement form). */
    public static function campaignStatusLabel(string $status): string
    {
        return match (OSH_Campaigns::normalizeStatus($status)) {
            'DRAFT' => __('پیش‌نویس', 'omniseller-hub'),
            'SCHEDULED' => __('زمان‌بندی‌شده', 'omniseller-hub'),
            'ACTIVE' => __('فعال', 'omniseller-hub'),
            'FAILED' => __('ناموفق', 'omniseller-hub'),
            'COMPLETED' => __('پایان‌یافته', 'omniseller-hub'),
            'CANCELLED' => __('لغوشده', 'omniseller-hub'),
            default => $status,
        };
    }

    public static function part(int $announcementId, string $channel, int $partNo): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . self::partsTable() . ' WHERE announcement_id = %d AND channel_key = %s AND part_no = %d',
            $announcementId,
            $channel,
            $partNo
        )) ?: null;
    }

    /** Retries a failed first send only; unknown or edit failures need operator review. */
    public static function retryPart(int $partId): array
    {
        global $wpdb;
        $part = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::partsTable() . ' WHERE id = %d', $partId));
        if (!$part) {
            return ['ok' => false, 'error' => __('بخش اطلاعیه پیدا نشد.', 'omniseller-hub')];
        }
        if ((string) $part->status !== 'failed' || (string) $part->remote_id !== '') {
            return ['ok' => false, 'error' => __('فقط بخش ناموفقِ بدون پیام ارسال‌شده قابل تلاش مجدد است.', 'omniseller-hub')];
        }
        $buttons = json_decode((string) ($part->buttons ?? ''), true);
        $buttons = is_array($buttons) ? $buttons : [];
        $ok = self::enqueuePart((int) $part->announcement_id, (string) $part->channel_key, (int) $part->part_no, (string) $part->text, (int) $part->id, $buttons);
        self::refreshStatus((int) $part->announcement_id);
        OSH_Plugin::audit('campaign_announcement_retry', 'campaign', (int) $part->announcement_id, ['part_id' => $partId, 'channel' => (string) $part->channel_key, 'ok' => $ok]);
        return $ok ? ['ok' => true] : ['ok' => false, 'error' => __('تلاش مجدد این بخش ممکن نشد.', 'omniseller-hub')];
    }

    /**
     * Applies the configured end policy. With "notice", existing messages are
     * edited once; no new message is created.
     */
    public static function onCampaignEnd(int $campaignId): void
    {
        if (self::policy() !== 'notice') {
            return;
        }
        global $wpdb;
        $announcements = $wpdb->get_col($wpdb->prepare('SELECT id FROM ' . self::table() . ' WHERE campaign_id = %d', $campaignId)) ?: [];
        foreach ($announcements as $announcementId) {
            $parts = $wpdb->get_results($wpdb->prepare(
                'SELECT * FROM ' . self::partsTable() . " WHERE announcement_id = %d AND status = 'done' AND remote_id <> ''",
                (int) $announcementId
            )) ?: [];
            foreach ($parts as $part) {
                if (str_contains((string) $part->text, self::endMarker())) {
                    continue;
                }
                $text = rtrim((string) $part->text) . "\n\n" . self::endMarker();
                $wpdb->update(self::partsTable(), [
                    'text' => $text,
                    'status' => 'pending',
                    'updated_at' => current_time('mysql'),
                ], ['id' => (int) $part->id], ['%s', '%s', '%s'], ['%d']);
                $buttons = json_decode((string) ($part->buttons ?? ''), true);
                $jobId = OSH_Queue::enqueue((string) $part->channel_key, 'announce_campaign_edit', [
                    'announcement_id' => (int) $announcementId,
                    'part_no' => (int) $part->part_no,
                    'channel' => (string) $part->channel_key,
                    'text' => $text,
                    'remote_id' => (string) $part->remote_id,
                    'buttons' => is_array($buttons) ? array_values($buttons) : [],
                ], 'announce-end:' . (int) $announcementId . ':' . (string) $part->channel_key . ':' . (int) $part->part_no);
                if ($jobId > 0) {
                    $wpdb->update(self::partsTable(), ['job_id' => $jobId], ['id' => (int) $part->id], ['%d'], ['%d']);
                } else {
                    $wpdb->update(self::partsTable(), [
                        'status' => 'needs_review',
                        'error' => __('ثبت ویرایش پایان کمپین ناموفق بود.', 'omniseller-hub'),
                        'updated_at' => current_time('mysql'),
                    ], ['id' => (int) $part->id], ['%s', '%s', '%s'], ['%d']);
                }
            }
            self::refreshStatus((int) $announcementId);
        }
        OSH_Plugin::audit('campaign_announcement_end_policy', 'campaign', $campaignId, ['policy' => 'notice', 'announcements' => count($announcements)]);
    }

    /**
     * Builds a channel post URL only from a real @username and stored message id.
     * Never falls back to the site product URL; that requires an explicit choice.
     */
    public static function confirmedLink(int $productId, string $channel): string
    {
        global $wpdb;
        $state = OSH_Channel_State::get($productId, 0, $channel);
        if (!$state || (string) $state->state !== 'published' || trim((string) $state->remote_id) === '') {
            return '';
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT settings FROM ' . OSH_Plugin::table('channels') . ' WHERE channel_key = %s', $channel));
        $settings = $row ? (json_decode((string) $row->settings, true) ?: []) : [];
        $chat = trim((string) ($settings['chat_id'] ?? ''));
        $remoteId = trim((string) $state->remote_id);
        if (!str_starts_with($chat, '@') || $remoteId === '') {
            return '';
        }
        $username = ltrim($chat, '@');
        $base = $channel === 'bale' ? 'https://ble.ir/' : 'https://t.me/';
        $url = $base . rawurlencode($username) . '/' . rawurlencode($remoteId);
        return OSH_Tracking::isPublicUrl($url) ? $url : '';
    }

    /** Explicit public site link for a product, with the same channel attribution. */
    public static function publicProductLink(int $productId, string $channel, int $campaignId = 0): string
    {
        $product = wc_get_product($productId);
        if (!$product) {
            return '';
        }
        return OSH_Tracking::publicLink($product, $channel, $campaignId > 0 ? ['campaign' => $campaignId] : []);
    }

    /** @param string[] $lines @return string[] */
    public static function splitMessage(string $campaignName, array $lines): array
    {
        $entries = [];
        foreach ($lines as $line) {
            $entries[] = ['line' => (string) $line, 'button' => null];
        }
        return array_map(static fn (array $part): string => (string) $part['text'], self::splitParts($campaignName, $entries));
    }

    /**
     * Splits announcement entries (text + optional inline button) into numbered
     * parts under the API limit, reserving room for the numbering and the
     * campaign-end marker.
     *
     * @param array<int, array{line:string, button:?array{text:string,url:string}}> $entries
     * @return array<int, array{text:string, buttons:array<int, array{text:string,url:string}>}>
     */
    public static function splitParts(string $campaignName, array $entries): array
    {
        $reserve = self::CHUNK_RESERVE + 2 + mb_strlen(self::endMarker());
        $limit = OSH_Templates::TEXT_LIMIT - $reserve;
        $name = trim($campaignName);
        if (mb_strlen($name) > 80) {
            $name = mb_substr($name, 0, 79) . '…';
        }
        $header = sprintf(__('📣 اطلاعیه کمپین «%s»', 'omniseller-hub'), $name);
        $headerLen = mb_strlen($header) + 2;
        $lineLimit = max(40, $limit - $headerLen);
        $parts = [];
        $current = $header;
        $buttons = [];
        $hasLine = false;
        foreach ($entries as $entry) {
            $line = trim(str_replace("\r\n", "\n", (string) ($entry['line'] ?? '')));
            if ($line === '') {
                continue;
            }
            if (mb_strlen($line) > $lineLimit) {
                $line = mb_substr($line, 0, max(1, $lineLimit - 1)) . '…';
            }
            $button = is_array($entry['button'] ?? null)
                && trim((string) ($entry['button']['text'] ?? '')) !== ''
                && trim((string) ($entry['button']['url'] ?? '')) !== ''
                ? $entry['button']
                : null;
            $candidate = $current . "\n\n" . $line;
            $overButtons = $button !== null && count($buttons) >= self::MAX_BUTTONS_PER_PART;
            if ($hasLine && (mb_strlen($candidate) > $limit || $overButtons)) {
                $parts[] = ['text' => $current, 'buttons' => $buttons];
                $current = $header . "\n\n" . $line;
                $buttons = [];
            } else {
                $current = $candidate;
            }
            if ($button !== null) {
                $buttons[] = $button;
            }
            $hasLine = true;
        }
        if ($hasLine) {
            $parts[] = ['text' => $current, 'buttons' => $buttons];
        }
        $total = count($parts);
        if ($total === 0) {
            return [];
        }
        foreach ($parts as $index => $part) {
            $parts[$index]['text'] = $part['text'] . "\n\n(" . ($index + 1) . '/' . $total . ')';
        }
        return $parts;
    }

    private static function money(float $value): string
    {
        return html_entity_decode(wp_strip_all_tags(wc_price($value)), ENT_QUOTES, 'UTF-8');
    }

    public static function recent(int $limit = 10): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT a.*, c.name campaign_name FROM ' . self::table() . ' a LEFT JOIN ' . OSH_Plugin::table('campaigns') . ' c ON c.id = a.campaign_id ORDER BY a.id DESC LIMIT %d',
            max(1, min(50, $limit))
        )) ?: [];
    }

    public static function parts(int $announcementId): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::partsTable() . ' WHERE announcement_id = %d ORDER BY channel_key, part_no',
            $announcementId
        )) ?: [];
    }

    public static function page(): void
    {
        OSH_Admin_UI::shell(__('اطلاعیه کمپین', 'omniseller-hub'), __('اطلاعیهٔ مستقل از آگهی محصول، با وضعیت مستقل هر کانال و هر بخش', 'omniseller-hub'), static function (): void {
            global $wpdb;
            if (!OSH_Plugin::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            $campaigns = $wpdb->get_results('SELECT id, name, status, channels FROM ' . OSH_Plugin::table('campaigns') . ' ORDER BY id DESC LIMIT 100') ?: [];
            $campaigns = array_values(array_filter($campaigns, static fn ($campaign) => OSH_Campaigns::normalizeStatus((string) $campaign->status) === 'ACTIVE'));
            $announcements = self::recent(10);
            $channelKeys = OSH_Plugin::messagingChannelKeys();
            $previewStored = get_transient('osh_announcement_preview_' . get_current_user_id());
            $previewStored = is_array($previewStored) && isset($previewStored['preview']) && is_array($previewStored['preview']) ? $previewStored : null;
            ?>
            <?php if ($previewStored) : $preview = $previewStored['preview']; ?>
                <section class="osh-panel" id="osh-announcement-preview">
                    <h2><?php echo esc_html__('پیش‌نمایش اعلان کمپین قبل از ارسال', 'omniseller-hub'); ?></h2>
                    <p class="osh-help"><?php echo esc_html(sprintf(
                        __('کمپین «%1$s» · قالب: %2$s · لینک: %3$s', 'omniseller-hub'),
                        (string) ($preview['campaign']['name'] ?? ''),
                        self::templateLabel((string) ($preview['template'] ?? 'before_after')),
                        self::linkModeLabel((string) ($preview['link_mode'] ?? 'channel'))
                    )); ?></p>
                    <p class="osh-help"><?php echo esc_html__('این پیش‌نمایش چیزی ارسال نمی‌کند؛ فقط پس از دکمهٔ تأیید، بخش‌ها در صف قرار می‌گیرند.', 'omniseller-hub'); ?></p>
                    <?php if (!empty($preview['warnings'])) : $previewWarnings = (array) $preview['warnings']; ?>
                        <?php if (count($previewWarnings) <= 5) : ?>
                            <div class="osh-state is-warning"><strong><?php echo esc_html__('هشدارهای پیش‌نمایش', 'omniseller-hub'); ?></strong>
                                <ul>
                                    <?php foreach ($previewWarnings as $warning) : ?><li><?php echo esc_html((string) $warning); ?></li><?php endforeach; ?>
                                </ul>
                            </div>
                        <?php else : ?>
                            <details class="osh-advanced">
                                <summary><?php echo esc_html(sprintf(__('هشدارهای پیش‌نمایش (%d مورد)', 'omniseller-hub'), count($previewWarnings))); ?></summary>
                                <ul class="osh-list">
                                    <?php foreach ($previewWarnings as $warning) : ?><li><?php echo esc_html((string) $warning); ?></li><?php endforeach; ?>
                                </ul>
                            </details>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php foreach ((array) ($preview['channels'] ?? []) as $channelKey => $channelPreview) : ?>
                        <div class="osh-subpanel">
                            <div class="osh-inline">
                                <strong><?php echo esc_html((string) ($channelPreview['label'] ?? $channelKey)); ?></strong>
                                <?php if ((string) ($channelPreview['status'] ?? '') === 'empty') : ?>
                                    <span class="osh-pill danger"><?php echo esc_html((string) ($channelPreview['empty_reason'] ?? __('هیچ موردی برای این کانال نیست.', 'omniseller-hub'))); ?></span>
                                <?php else : ?>
                                    <span class="osh-pill ok"><?php echo esc_html(sprintf(__('%1$d محصول · %2$d بخش · %3$d دکمه', 'omniseller-hub'), (int) $channelPreview['lines'], count((array) $channelPreview['parts']), (int) $channelPreview['buttons'])); ?></span>
                                <?php endif; ?>
                            </div>
                            <?php foreach ((array) ($channelPreview['parts'] ?? []) as $part) : ?>
                                <div class="osh-subpanel">
                                    <div class="osh-help"><?php echo esc_html(sprintf(__('بخش %1$d از %2$d — %3$d کاراکتر', 'omniseller-hub'), (int) $part['part_no'], (int) $part['parts_total'], (int) $part['length'])); ?></div>
                                    <pre class="osh-preview-text"><?php echo esc_html((string) $part['text']); ?></pre>
                                    <?php if (!empty($part['buttons'])) : ?>
                                        <ul class="osh-preview-buttons">
                                            <?php foreach ((array) $part['buttons'] as $button) : ?>
                                                <li><strong><?php echo esc_html((string) $button['text']); ?></strong> — <a href="<?php echo esc_url((string) $button['url']); ?>" target="_blank" rel="noopener"><?php echo esc_html((string) $button['url']); ?></a></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <?php if (!empty($channelPreview['warnings'])) : ?>
                                <ul class="osh-help"><?php foreach ((array) $channelPreview['warnings'] as $warning) : ?><li><?php echo esc_html((string) $warning); ?></li><?php endforeach; ?></ul>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <?php if (!empty($preview['has_ready'])) : ?>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                            <?php OSH_Plugin::nonceField('osh_announcement_publish'); ?>
                            <input type="hidden" name="action" value="osh_announcement_publish">
                            <input type="hidden" name="preview_token" value="<?php echo esc_attr((string) ($previewStored['token'] ?? '')); ?>">
                            <button class="button button-primary"><?php echo esc_html__('تأیید و ارسال اعلان', 'omniseller-hub'); ?></button>
                        </form>
                    <?php else : ?>
                        <div class="osh-state is-warning"><strong><?php echo esc_html__('هیچ بخشی برای ارسال آماده نیست؛ لینک پیام کانال یا قیمت‌های اعمال‌شده را بررسی کنید.', 'omniseller-hub'); ?></strong></div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <section class="osh-panel">
                <h2><?php echo esc_html__('ساخت و انتشار اطلاعیه', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('اطلاعیه از «اعمال تخفیف سایت» و «هماهنگی آگهی‌ها» مستقل است و شکست هر بخش، بخش دیگر را برنمی‌گرداند. ابتدا پیش‌نمایش متن و دکمه‌ها را ببینید و سپس تأیید کنید.', 'omniseller-hub'); ?></p>
                <?php if (!$campaigns) : ?>
                    <div class="osh-empty"><?php echo esc_html__('هیچ کمپین فعالی برای ارسال اطلاعیه وجود ندارد.', 'omniseller-hub'); ?></div>
                <?php else : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                        <?php OSH_Plugin::nonceField('osh_announcement_preview'); ?>
                        <input type="hidden" name="action" value="osh_announcement_preview">
                        <label><?php echo esc_html__('کمپین', 'omniseller-hub'); ?>
                            <select name="campaign_id" required>
                                <?php foreach ($campaigns as $campaign) : ?>
                                    <option value="<?php echo esc_attr((int) $campaign->id); ?>"><?php echo esc_html((string) $campaign->name . ' (' . self::campaignStatusLabel((string) $campaign->status) . ')'); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label><?php echo esc_html__('قالب اطلاعیه', 'omniseller-hub'); ?>
                            <select name="template">
                                <?php foreach (self::TEMPLATES as $template) : ?><option value="<?php echo esc_attr($template); ?>"><?php echo esc_html(self::templateLabel($template)); ?></option><?php endforeach; ?>
                            </select>
                        </label>
                        <label><?php echo esc_html__('لینک محصول در اعلان', 'omniseller-hub'); ?>
                            <select name="link_mode">
                                <?php foreach (self::LINK_MODES as $mode) : ?><option value="<?php echo esc_attr($mode); ?>"><?php echo esc_html(self::linkModeLabel($mode)); ?></option><?php endforeach; ?>
                            </select>
                        </label>
                        <p class="osh-help"><?php echo esc_html__('پیش‌فرض، هر محصول به پیام قبلی همان محصول در همان کانال لینک می‌شود و در صورت نبود لینک، محصول با وضعیت مشخص نمایش داده می‌شود. استفاده از لینک عمومی سایت به‌جای لینک پیام کانال فقط با انتخاب صریح گزینهٔ «لینک عمومی سایت محصول» انجام می‌شود و لینک هر محصول به‌صورت دکمهٔ Inline زیر پیام قرار می‌گیرد.', 'omniseller-hub'); ?></p>
                        <fieldset class="osh-fields"><legend><?php echo esc_html__('کانال‌ها', 'omniseller-hub'); ?></legend>
                            <?php foreach ($channelKeys as $channelKey) : ?><label class="osh-check"><input type="checkbox" name="channels[]" value="<?php echo esc_attr($channelKey); ?>"> <?php echo esc_html(OSH_Plugin::channelLabel($channelKey)); ?></label><?php endforeach; ?>
                        </fieldset>
                        <button class="button button-primary"><?php echo esc_html__('پیش‌نمایش اعلان', 'omniseller-hub'); ?></button>
                    </form>
                <?php endif; ?>
            </section>

            <section class="osh-panel">
                <h2><?php echo esc_html__('سیاست پایان کمپین', 'omniseller-hub'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php OSH_Plugin::nonceField('osh_announcement_policy'); ?>
                    <input type="hidden" name="action" value="osh_announcement_policy">
                    <label><?php echo esc_html__('هنگام پایان کمپین', 'omniseller-hub'); ?>
                        <select name="policy">
                            <option value="keep" <?php selected(self::policy(), 'keep'); ?>><?php echo esc_html__('اطلاعیه بدون تغییر بماند', 'omniseller-hub'); ?></option>
                            <option value="notice" <?php selected(self::policy(), 'notice'); ?>><?php echo esc_html__('همان پیام با «پایان کمپین» ویرایش شود (بدون پیام جدید)', 'omniseller-hub'); ?></option>
                        </select>
                    </label>
                    <button class="button"><?php echo esc_html__('ذخیره سیاست', 'omniseller-hub'); ?></button>
                </form>
            </section>

            <section class="osh-panel">
                <h2><?php echo esc_html__('اطلاعیه‌های اخیر', 'omniseller-hub'); ?></h2>
                <?php if (!$announcements) : ?><div class="osh-empty"><?php echo esc_html__('هنوز اطلاعیه‌ای ثبت نشده است.', 'omniseller-hub'); ?></div><?php endif; ?>
                <?php foreach ($announcements as $announcement) : $parts = self::parts((int) $announcement->id); ?>
                    <div class="osh-subpanel">
                        <div class="osh-inline">
                            <strong>#<?php echo esc_html((string) $announcement->id); ?> · <?php echo esc_html((string) ($announcement->campaign_name ?? '')); ?></strong>
                            <span class="osh-pill muted"><?php echo esc_html(self::templateLabel((string) $announcement->template)); ?></span>
                            <span class="osh-pill muted"><?php echo esc_html(self::linkModeLabel((string) ($announcement->link_mode ?? 'channel'))); ?></span>
                            <span class="osh-pill <?php echo $announcement->status === 'done' ? 'ok' : ($announcement->status === 'pending' ? 'muted' : 'danger'); ?>"><?php echo esc_html(self::statusLabel((string) $announcement->status)); ?></span>
                            <span class="osh-help"><?php echo esc_html(OSH_Utils::jdate((string) $announcement->created_at)); ?></span>
                        </div>
                        <table class="osh-table">
                            <thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('بخش', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('شناسه پیام', 'omniseller-hub'); ?></th><th><?php echo esc_html__('خطا / اقدام', 'omniseller-hub'); ?></th></tr></thead>
                            <tbody>
                            <?php foreach ($parts as $part) : $partButtons = json_decode((string) ($part->buttons ?? ''), true); ?>
                                <tr>
                                    <td><?php echo esc_html(OSH_Plugin::channelLabel((string) $part->channel_key)); ?></td>
                                    <td><?php echo esc_html((int) $part->part_no . ' / ' . (int) $part->parts_total . (is_array($partButtons) && $partButtons ? ' · ' . count($partButtons) . ' ' . __('دکمه', 'omniseller-hub') : '')); ?></td>
                                    <td><span class="osh-pill <?php echo $part->status === 'done' ? 'ok' : ($part->status === 'pending' ? 'muted' : 'danger'); ?>"><?php echo esc_html(self::statusLabel((string) $part->status)); ?></span></td>
                                    <td><?php echo esc_html((string) $part->remote_id !== '' ? (string) $part->remote_id : '—'); ?></td>
                                    <td>
                                        <?php echo esc_html((string) ($part->error ?? '')); ?>
                                        <?php if ((string) $part->status === 'failed' && (string) $part->remote_id === '') : ?>
                                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline">
                                                <?php OSH_Plugin::nonceField('osh_announcement_retry'); ?>
                                                <input type="hidden" name="action" value="osh_announcement_retry">
                                                <input type="hidden" name="part_id" value="<?php echo esc_attr((int) $part->id); ?>">
                                                <button class="button button-small"><?php echo esc_html__('تلاش مجدد', 'omniseller-hub'); ?></button>
                                            </form>
                                        <?php elseif ((string) $part->status === 'unknown') : ?>
                                            <span class="osh-pill danger"><?php echo esc_html__('تطبیق دستی لازم است؛ پیام جدید ساخته نمی‌شود', 'omniseller-hub'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endforeach; ?>
            </section>
            <?php
        });
    }

    public static function previewHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_announcement_preview');
        $campaignId = OSH_Plugin::postInt('campaign_id', 0);
        $template = OSH_Plugin::postKey('template');
        $linkMode = OSH_Plugin::postKey('link_mode', 'channel');
        $channels = isset($_POST['channels']) && is_array($_POST['channels'])
            ? array_values(array_unique(array_map('sanitize_key', wp_unslash($_POST['channels']))))
            : [];
        $preview = self::preview($campaignId, $template, $channels, $linkMode);
        if (empty($preview['ok'])) {
            OSH_Plugin::redirect('osh-announcements', (string) ($preview['error'] ?? __('پیش‌نمایش اعلان ممکن نشد.', 'omniseller-hub')), 'error');
        }
        $token = wp_generate_password(20, false);
        set_transient('osh_announcement_preview_' . get_current_user_id(), [
            'token' => $token,
            'campaign_id' => $campaignId,
            'template' => $template,
            'channels' => $channels,
            'link_mode' => self::normalizeLinkMode($linkMode),
            'preview' => $preview,
            'fingerprint' => md5((string) wp_json_encode($preview)),
            'created' => time(),
        ], 10 * MINUTE_IN_SECONDS);
        OSH_Plugin::redirect('osh-announcements', __('پیش‌نمایش اعلان آماده شد؛ متن و دکمه‌ها را بررسی و سپس تأیید کنید.', 'omniseller-hub'));
    }

    public static function publishHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_announcement_publish');
        $token = OSH_Plugin::postText('preview_token');
        $stored = get_transient('osh_announcement_preview_' . get_current_user_id());
        if (!is_array($stored) || $token === '' || !hash_equals((string) ($stored['token'] ?? ''), $token)) {
            OSH_Plugin::redirect('osh-announcements', __('پیش‌نمایش منقضی یا نامعتبر است؛ دوباره پیش‌نمایش بگیرید.', 'omniseller-hub'), 'error');
        }
        if (empty($stored['preview']['has_ready'])) {
            delete_transient('osh_announcement_preview_' . get_current_user_id());
            OSH_Plugin::redirect('osh-announcements', __('هیچ بخشی برای ارسال آماده نیست؛ لینک پیام کانال یا قیمت‌های اعمال‌شده را بررسی کنید.', 'omniseller-hub'), 'error');
        }
        $campaignId = (int) ($stored['campaign_id'] ?? 0);
        $template = (string) ($stored['template'] ?? '');
        $channels = array_values(array_map('strval', (array) ($stored['channels'] ?? [])));
        $linkMode = (string) ($stored['link_mode'] ?? 'channel');
        $freshPreview = self::preview($campaignId, $template, $channels, $linkMode);
        if (empty($freshPreview['ok']) || !hash_equals((string) ($stored['fingerprint'] ?? ''), md5((string) wp_json_encode($freshPreview)))) {
            delete_transient('osh_announcement_preview_' . get_current_user_id());
            OSH_Plugin::redirect('osh-announcements', __('پیش‌نمایش منقضی یا تغییر کرده است؛ دوباره پیش‌نمایش بگیرید.', 'omniseller-hub'), 'error');
        }
        delete_transient('osh_announcement_preview_' . get_current_user_id());
        $result = self::create($campaignId, $template, $channels, $linkMode);
        if (empty($result['ok'])) {
            OSH_Plugin::redirect('osh-announcements', (string) ($result['error'] ?? __('ثبت اطلاعیه ناموفق بود.', 'omniseller-hub')), 'error');
        }
        $message = sprintf(__('اطلاعیه #%1$d با %2$d بخش ثبت شد و در صف قرار گرفت.', 'omniseller-hub'), (int) $result['id'], (int) $result['parts']);
        if (!empty($result['warnings'])) {
            $message .= ' ' . implode(' ', array_slice((array) $result['warnings'], 0, 5));
        }
        OSH_Plugin::redirect('osh-announcements', $message);
    }

    public static function retryHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_announcement_retry');
        $result = self::retryPart(OSH_Plugin::postInt('part_id', 0));
        OSH_Plugin::redirect(
            'osh-announcements',
            !empty($result['ok']) ? __('بخش اطلاعیه برای تلاش مجدد در صف قرار گرفت.', 'omniseller-hub') : (string) ($result['error'] ?? __('تلاش مجدد ناموفق بود.', 'omniseller-hub')),
            !empty($result['ok']) ? 'success' : 'error'
        );
    }

    public static function policyHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_announcement_policy');
        $policy = OSH_Plugin::postKey('policy', 'keep');
        update_option('osh_campaign_announcement_policy', in_array($policy, ['keep', 'notice'], true) ? $policy : 'keep', false);
        OSH_Plugin::audit('campaign_announcement_policy', 'settings', 0, ['policy' => self::policy()]);
        OSH_Plugin::redirect('osh-announcements', __('سیاست پایان کمپین ذخیره شد.', 'omniseller-hub'));
    }
}
