<?php
/**
 * Per-product/channel publication status, bulk publication and automatic
 * publication of newly published products.
 *
 * All sends go through the existing publish gate and job queue.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Publication
{
    public const STATUSES = ['published', 'unpublished', 'pending', 'failed', 'needs_review'];

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'published' => __('منتشرشده', 'omniseller-hub'),
            'pending' => __('در انتظار', 'omniseller-hub'),
            'failed' => __('ناموفق', 'omniseller-hub'),
            'needs_review' => __('نیازمند بررسی', 'omniseller-hub'),
            default => __('منتشرنشده', 'omniseller-hub'),
        };
    }

    public static function taskStatusLabel(string $status): string
    {
        return match ($status) {
            'pending' => __('در انتظار', 'omniseller-hub'),
            'running' => __('در حال اجرا', 'omniseller-hub'),
            'paused' => __('متوقف‌شده', 'omniseller-hub'),
            'done' => __('انجام‌شده', 'omniseller-hub'),
            'failed' => __('ناموفق', 'omniseller-hub'),
            'cancelled' => __('لغوشده', 'omniseller-hub'),
            default => $status,
        };
    }

    /** @return string[] */
    public static function channels(?string $only = null): array
    {
        $channels = OSH_Plugin::messagingChannelKeys();
        if ($only !== null && $only !== '') {
            return in_array($only, $channels, true) ? [$only] : [];
        }
        return $channels;
    }

    /** Classifies one product/channel pair from persisted state and active jobs. */
    public static function statusFor(int $productId, string $channel, $product = null): array
    {
        global $wpdb;
        $state = OSH_Channel_State::get($productId, 0, $channel);
        $jobsTable = OSH_Plugin::table('jobs');
        $latest = $wpdb->get_row($wpdb->prepare(
            "SELECT id, action, status, error, updated_at FROM {$jobsTable} WHERE channel_key = %s AND dedupe_key IN (%s, %s, %s) ORDER BY id DESC LIMIT 1",
            $channel,
            'publish:' . $channel . ':' . $productId,
            'sync:' . $channel . ':' . $productId,
            'unpublish:' . $channel . ':' . $productId
        ));
        return self::classify($productId, $channel, $state, $latest, $product);
    }

    /** Classifies a pair from already-loaded state/latest-job rows (or fresh ones). */
    private static function classify(int $productId, string $channel, ?object $state, ?object $latest, $product = null): array
    {
        $stateName = $state ? (string) $state->state : '';
        $remoteId = $state ? trim((string) $state->remote_id) : '';
        $error = $state ? trim((string) $state->error) : '';
        $drift = (bool) ($state && $stateName === 'published' && OSH_Channel_State::drifted($state, $product));
        $activeJob = $latest && in_array((string) $latest->status, ['pending', 'running'], true);
        $staleQueued = $stateName === 'queued' && !$activeJob;
        if ($activeJob) {
            $status = 'pending';
        } elseif ($staleQueued) {
            $status = 'needs_review';
        } elseif ($stateName === 'published' && $remoteId === '') {
            $status = 'needs_review';
        } elseif ($stateName === 'unknown' || $stateName === 'blocked' || $drift || ($stateName === 'published' && $error !== '')) {
            $status = 'needs_review';
        } elseif ($stateName === 'failed' || ($latest && (string) $latest->status === 'failed')) {
            $status = 'failed';
        } elseif ($stateName === 'published') {
            $status = 'published';
        } else {
            $status = 'unpublished';
        }
        $reason = '';
        if ($status === 'needs_review') {
            if ($staleQueued) {
                $reason = __('کار صف برای وضعیت «در صف» این محصول پیدا نشد؛ وضعیت را بررسی یا دوباره همگام‌سازی کنید.', 'omniseller-hub');
            } elseif ($stateName === 'published' && $remoteId === '') {
                $reason = __('شناسهٔ پیام کانال ذخیره نشده است', 'omniseller-hub');
            } elseif ($drift) {
                $reason = __('محصول در سایت تغییر کرده اما پیام کانال هنوز به‌روز نشده است.', 'omniseller-hub');
            } elseif ($stateName === 'unknown') {
                $reason = $error !== '' ? $error : __('نتیجه آخرین ارسال نامشخص است؛ با بررسی کانال تطبیق دهید.', 'omniseller-hub');
            } elseif ($stateName === 'blocked') {
                $reason = $error !== '' ? $error : __('ارسال با قاعده خودکار مسدود شده است.', 'omniseller-hub');
            } else {
                $reason = $error;
            }
        } elseif ($status === 'failed') {
            $reason = $error !== '' ? $error : (string) ($latest->error ?? '');
        } elseif ($status === 'pending') {
            $reason = __('در صف یا در حال ارسال', 'omniseller-hub');
        } elseif ($status === 'unpublished' && $stateName === 'unpublished') {
            $reason = __('آگهی قبلاً برداشته شده است', 'omniseller-hub');
        }
        return [
            'status' => $status,
            'state' => $stateName,
            'remote_id' => $remoteId,
            'error' => $reason,
            'drift' => $drift,
            'updated_at' => $state ? (string) $state->updated_at : '',
            'last_confirmed_at' => $state ? (string) $state->last_confirmed_at : '',
            'job_id' => $latest ? (int) $latest->id : 0,
            'job_status' => $latest ? (string) $latest->status : '',
            'next_action' => self::nextAction($status, $stateName, $drift),
            'coordination' => self::coordinationLabel($status),
        ];
    }

    private static function nextAction(string $status, string $stateName, bool $drift): array
    {
        return match ($status) {
            'published' => ['key' => 'sync', 'label' => __('هماهنگ است؛ در صورت تغییر سایت، همگام‌سازی خودکار انجام می‌شود.', 'omniseller-hub')],
            'pending' => ['key' => 'wait', 'label' => __('صبر کنید تا صف تمام شود یا در صفحهٔ «بررسی و تعمیر» وضعیت را ببینید.', 'omniseller-hub')],
            'failed' => ['key' => 'retry', 'label' => __('خطا را بررسی و از صفحهٔ «بررسی و تعمیر» ارسال ناموفق را دوباره تلاش کنید.', 'omniseller-hub')],
            'needs_review' => ['key' => $stateName === 'unknown' ? 'reconcile' : 'sync', 'label' => $stateName === 'unknown'
                ? __('از صفحهٔ «بررسی و تعمیر» نتیجه واقعی کانال را تطبیق دهید.', 'omniseller-hub')
                : ($drift ? __('آگهی را همگام‌سازی کنید تا تغییر سایت اعمال شود.', 'omniseller-hub') : __('دلیل خطا را بررسی و سپس اقدام مجاز را انجام دهید.', 'omniseller-hub'))],
            default => ['key' => 'publish', 'label' => __('از همین صفحه برای انتشار گروهی یا صفحه کانال‌ها برای انتشار تکی استفاده کنید.', 'omniseller-hub')],
        };
    }

    private static function coordinationLabel(string $status): string
    {
        return match ($status) {
            'published' => __('هماهنگ', 'omniseller-hub'),
            'pending' => __('در انتظار', 'omniseller-hub'),
            'failed' => __('ناموفق', 'omniseller-hub'),
            'needs_review' => __('نیازمند بررسی', 'omniseller-hub'),
            default => __('منتشرنشده', 'omniseller-hub'),
        };
    }

    /**
     * Bulk loads channel states and latest channel jobs for one product page so
     * listing does not run two queries per product/channel pair.
     *
     * @param int[] $productIds
     * @param string[] $channels
     * @return array{states:array<string,object>,jobs:array<string,object>}
     */
    private static function preload(array $productIds, array $channels): array
    {
        global $wpdb;
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        $channels = array_values(array_unique(array_map('strval', $channels)));
        if (!$productIds || !$channels) {
            return ['states' => [], 'jobs' => []];
        }
        $statesTable = OSH_Plugin::table('channel_product_state');
        $jobsTable = OSH_Plugin::table('jobs');
        $productPlaceholders = implode(',', array_fill(0, count($productIds), '%d'));
        $channelPlaceholders = implode(',', array_fill(0, count($channels), '%s'));
        $stateRows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$statesTable} WHERE variation_id = 0 AND product_id IN ({$productPlaceholders}) AND channel_key IN ({$channelPlaceholders})",
            ...array_merge($productIds, $channels)
        )) ?: [];
        $states = [];
        foreach ($stateRows as $row) {
            $states[(int) $row->product_id . ':' . (string) $row->channel_key] = $row;
        }
        $keys = [];
        foreach ($productIds as $productId) {
            foreach ($channels as $channel) {
                foreach (['publish', 'sync', 'unpublish'] as $action) {
                    $keys[] = $action . ':' . $channel . ':' . $productId;
                }
            }
        }
        $jobs = [];
        foreach (array_chunk($keys, 400) as $keyChunk) {
            $keyPlaceholders = implode(',', array_fill(0, count($keyChunk), '%s'));
            $jobRows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, action, status, error, updated_at, dedupe_key FROM {$jobsTable} WHERE dedupe_key IN ({$keyPlaceholders}) ORDER BY id DESC",
                ...$keyChunk
            )) ?: [];
            foreach ($jobRows as $row) {
                $parts = explode(':', (string) $row->dedupe_key);
                if (count($parts) !== 3) {
                    continue;
                }
                $mapKey = $parts[2] . ':' . $parts[1];
                if (!isset($jobs[$mapKey]) || (int) $row->id > (int) $jobs[$mapKey]->id) {
                    $jobs[$mapKey] = $row;
                }
            }
        }
        return ['states' => $states, 'jobs' => $jobs];
    }

    /**
     * Lists product/channel rows with filters and pagination.
     *
     * @param array{channel?:string,status?:string,category?:int,search?:string,page?:int,per_page?:int} $filters
     * @return array{rows:array<int,array<string,mixed>>,total:int,page:int,pages:int}
     */
    public static function statuses(array $filters = []): array
    {
        $status = sanitize_key((string) ($filters['status'] ?? ''));
        if (!in_array($status, self::STATUSES, true)) {
            $status = '';
        }
        $channelFilter = sanitize_key((string) ($filters['channel'] ?? ''));
        $channels = self::channels($channelFilter !== '' ? $channelFilter : null);
        $category = max(0, (int) ($filters['category'] ?? 0));
        $search = sanitize_text_field((string) ($filters['search'] ?? ''));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25)));
        $args = [
            'post_type' => 'product',
            'post_status' => 'publish',
            'posts_per_page' => $perPage,
            'paged' => $page,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'DESC',
        ];
        if ($category > 0) {
            $args['tax_query'] = [[
                'taxonomy' => 'product_cat',
                'field' => 'term_id',
                'terms' => [$category],
            ]];
        }
        if ($search !== '') {
            $args['s'] = $search;
        }
        $rows = [];
        $total = 0;
        if ($status === '') {
            $wpQuery = new WP_Query($args);
            $total = (int) $wpQuery->found_posts * max(1, count($channels));
            $pageIds = array_map('intval', (array) $wpQuery->posts);
            $preloaded = self::preload($pageIds, $channels);
            foreach ($pageIds as $productId) {
                $product = wc_get_product($productId);
                if (!$product) {
                    continue;
                }
                foreach ($channels as $channel) {
                    $rows[] = self::row($product, $channel, $preloaded);
                }
            }
            $pages = (int) $wpQuery->max_num_pages;
        } else {
            // Scan every matching product in bounded ID pages so an older match
            // can never be hidden behind a fixed scan window. Only rows in the
            // requested slice are kept in memory.
            $offset = ($page - 1) * $perPage;
            $matched = 0;
            $scanArgs = $args;
            $scanArgs['posts_per_page'] = 200;
            $scanArgs['paged'] = 1;
            $scanArgs['no_found_rows'] = true;
            do {
                $query = new WP_Query($scanArgs);
                $ids = (array) $query->posts;
                if (!$ids) {
                    break;
                }
                $pageIds = array_map('intval', (array) $ids);
                $preloaded = self::preload($pageIds, $channels);
                foreach ($pageIds as $productId) {
                    $product = wc_get_product($productId);
                    if (!$product) {
                        continue;
                    }
                    foreach ($channels as $channel) {
                        $row = self::row($product, $channel, $preloaded);
                        if ($row['status'] !== $status) {
                            continue;
                        }
                        $matched++;
                        if ($matched > $offset && count($rows) < $perPage) {
                            $rows[] = $row;
                        }
                    }
                }
                if (count($ids) < 200) {
                    break;
                }
                $scanArgs['paged']++;
            } while (true);
            $total = $matched;
            $pages = max(1, (int) ceil($matched / $perPage));
        }
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => max(1, $pages)];
    }

    private static function row($product, string $channel, ?array $preloaded = null): array
    {
        $productId = (int) $product->get_id();
        if ($preloaded !== null) {
            $info = self::classify(
                $productId,
                $channel,
                $preloaded['states'][$productId . ':' . $channel] ?? null,
                $preloaded['jobs'][$productId . ':' . $channel] ?? null,
                $product
            );
        } else {
            $info = self::statusFor($productId, $channel, $product);
        }
        $connector = OSH_Connector_Registry::get($channel);
        return $info + [
            'product_id' => (int) $product->get_id(),
            'product_name' => (string) $product->get_name(),
            'channel' => $channel,
            'channel_label' => $connector ? $connector->label() : $channel,
        ];
    }

    /**
     * Server-side preview for a list of "product:channel" pairs.
     *
     * @param string[] $pairs
     * @return array{items:array<int,array<string,mixed>>,counts:array{new:int,edit:int,blocked:int}}
     */
    public static function preview(array $pairs): array
    {
        if (!OSH_Plugin::wooActive()) {
            return ['items' => [], 'counts' => ['new' => 0, 'edit' => 0, 'blocked' => 0]];
        }
        $items = [];
        $counts = ['new' => 0, 'edit' => 0, 'blocked' => 0];
        foreach (self::normalizePairs($pairs) as $pair) {
            [$productId, $channel] = $pair;
            $product = wc_get_product($productId);
            $connector = OSH_Connector_Registry::get($channel);
            $label = $connector ? $connector->label() : $channel;
            if (!$product) {
                $items[] = ['pair' => $productId . ':' . $channel, 'product_id' => $productId, 'product_name' => '#' . $productId, 'channel' => $channel, 'channel_label' => $label, 'action' => 'blocked', 'reason' => __('محصول پیدا نشد', 'omniseller-hub')];
                $counts['blocked']++;
                continue;
            }
            $state = OSH_Channel_State::get($productId, 0, $channel);
            $isPublished = $state && (string) $state->state === 'published' && trim((string) $state->remote_id) !== '';
            $action = $isPublished ? 'edit' : 'new';
            $reason = '';
            $active = self::hasActiveJob($productId, $channel);
            if ($active) {
                $action = 'blocked';
                $reason = __('این محصول/کانال همین حالا در صف ارسال است.', 'omniseller-hub');
            } elseif (!$isPublished) {
                $gate = OSH_Admin_Channels::publishGate($channel, $productId);
                if (empty($gate['ok'])) {
                    $action = 'blocked';
                    $reason = (string) ($gate['reason'] ?? __('انتشار مجاز نیست', 'omniseller-hub'));
                }
            }
            if ($action !== 'blocked') {
                $check = OSH_Admin_Channels::canPublish($productId, $channel);
                if (empty($check['ok'])) {
                    $action = 'blocked';
                    $reason = (string) ($check['reason'] ?? __('آماده انتشار نیست', 'omniseller-hub'));
                } else {
                    $actionLabel = $action === 'edit' ? __('ویرایش پیام موجود', 'omniseller-hub') : __('ارسال پیام جدید', 'omniseller-hub');
                    $reason = $actionLabel . ' · ' . (string) ($check['price_source'] ?? '');
                }
            }
            if ($action === 'new') {
                $counts['new']++;
            } elseif ($action === 'edit') {
                $counts['edit']++;
            } else {
                $counts['blocked']++;
            }
            $items[] = [
                'pair' => $productId . ':' . $channel,
                'product_id' => $productId,
                'product_name' => (string) $product->get_name(),
                'channel' => $channel,
                'channel_label' => $label,
                'action' => $action,
                'reason' => $reason,
            ];
        }
        return ['items' => $items, 'counts' => $counts];
    }

    /**
     * Normalizes and validates pair strings. Unknown channels and bad ids are dropped.
     *
     * @param string[] $pairs
     * @return array<int, array{0:int,1:string}>
     */
    public static function normalizePairs(array $pairs): array
    {
        $out = [];
        $seen = [];
        $channels = OSH_Plugin::messagingChannelKeys();
        foreach ($pairs as $pair) {
            $pair = trim((string) $pair);
            if (!preg_match('/^(\d+):([a-z0-9_]+)$/', $pair, $match)) {
                continue;
            }
            $productId = (int) $match[1];
            $channel = $match[2];
            if ($productId < 1 || !in_array($channel, $channels, true)) {
                continue;
            }
            $key = $productId . ':' . $channel;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = [$productId, $channel];
        }
        return $out;
    }

    private static function hasActiveJob(int $productId, string $channel): bool
    {
        global $wpdb;
        $jobsTable = OSH_Plugin::table('jobs');
        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$jobsTable} WHERE channel_key = %s AND status IN ('pending','running') AND dedupe_key IN (%s, %s, %s) LIMIT 1",
            $channel,
            'publish:' . $channel . ':' . $productId,
            'sync:' . $channel . ':' . $productId,
            'unpublish:' . $channel . ':' . $productId
        ));
        return !empty($found);
    }

    /** Creates a durable bulk publication task from already validated pairs. */
    public static function start(array $pairs): array
    {
        $preview = self::preview($pairs);
        $items = [];
        $skipped = [];
        foreach ($preview['items'] as $item) {
            if ($item['action'] === 'new' || $item['action'] === 'edit') {
                $items[] = ['pair' => $item['pair'], 'product_id' => (int) $item['product_id'], 'channel' => (string) $item['channel'], 'action' => $item['action']];
            } else {
                $skipped[] = ['pair' => $item['pair'], 'reason' => (string) $item['reason']];
            }
        }
        if (!$items) {
            return ['ok' => false, 'error' => __('هیچ موردی برای انتشار یا همگام‌سازی مجاز نیست.', 'omniseller-hub'), 'preview' => $preview];
        }
        $taskId = OSH_Tasks::enqueue('bulk_publish', [
            'items' => $items,
            'total_items' => count($items),
            'queued' => 0,
            'failed' => 0,
            'skipped' => $skipped,
            'failed_items' => [],
        ], 0);
        if ($taskId === '') {
            return ['ok' => false, 'error' => __('ثبت کار انتشار گروهی ناموفق بود.', 'omniseller-hub'), 'preview' => $preview];
        }
        OSH_Plugin::audit('publication_bulk_queued', 'task', 0, [
            'task' => $taskId,
            'items' => count($items),
            'skipped' => count($skipped),
            'new' => (int) $preview['counts']['new'],
            'edit' => (int) $preview['counts']['edit'],
        ]);
        return ['ok' => true, 'task' => $taskId, 'preview' => $preview];
    }

    /** Task chunk handler: enqueues each item through the same gates as single publish. */
    public static function processTask(array $payload, int $cursor, int $limit): array
    {
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $total = count($items);
        $limit = max(1, min(100, $limit));
        $queued = 0;
        $failed = 0;
        $processed = 0;
        $failedItems = is_array($payload['failed_items'] ?? null) ? $payload['failed_items'] : [];
        $index = max(0, $cursor);
        while ($index < $total && $processed < $limit) {
            $item = $items[$index];
            $productId = (int) ($item['product_id'] ?? 0);
            $channel = sanitize_key((string) ($item['channel'] ?? ''));
            $action = (string) ($item['action'] ?? 'new');
            $processed++;
            $jobId = self::enqueueItem($productId, $channel, $action);
            if ($jobId > 0) {
                $queued++;
            } else {
                $failed++;
                $failedItems[] = ['pair' => $productId . ':' . $channel, 'reason' => __('صف‌بندی مجدد ناموفق بود یا وضعیت تغییر کرده است.', 'omniseller-hub')];
            }
            $index++;
        }
        $done = $index >= $total;
        $state = $payload;
        $state['queued'] = (int) ($payload['queued'] ?? 0) + $queued;
        $state['failed'] = (int) ($payload['failed'] ?? 0) + $failed;
        $state['failed_items'] = array_slice($failedItems, 0, 500);
        $state['cursor'] = $index;
        return [
            'done' => $done,
            'cursor' => $index,
            'processed' => $processed,
            'success' => $queued,
            'failed' => $failed,
            'state' => $state,
            'total' => $total,
        ];
    }

    /**
     * Enqueues one item using the existing publish gate and queue. Returns job id or 0.
     */
    public static function enqueueItem(int $productId, string $channel, string $action = 'new'): int
    {
        if ($productId < 1 || !in_array($channel, OSH_Plugin::messagingChannelKeys(), true)) {
            return 0;
        }
        $product = wc_get_product($productId);
        if (!$product) {
            return 0;
        }
        $state = OSH_Channel_State::get($productId, 0, $channel);
        $isPublished = $state && (string) $state->state === 'published' && trim((string) $state->remote_id) !== '';
        if ($action === 'edit' || $isPublished) {
            if (!$isPublished) {
                return 0;
            }
            $check = OSH_Admin_Channels::canPublish($productId, $channel);
            if (empty($check['ok'])) {
                return 0;
            }
            if (self::hasActiveJob($productId, $channel)) {
                return 0;
            }
            return OSH_Queue::enqueue($channel, 'sync_product', ['product_id' => $productId], 'sync:' . $channel . ':' . $productId);
        }
        $gate = OSH_Admin_Channels::publishGate($channel, $productId);
        if (empty($gate['ok'])) {
            return 0;
        }
        $check = OSH_Admin_Channels::canPublish($productId, $channel);
        if (empty($check['ok'])) {
            return 0;
        }
        // Write queued state before enqueueing so a fast worker result is never overwritten.
        OSH_Channel_State::record($productId, 0, $channel, 'queued', ['fingerprint' => OSH_Channel_State::fingerprint($product, $channel)]);
        $jobId = OSH_Queue::enqueue($channel, 'publish_product', ['product_id' => $productId], 'publish:' . $channel . ':' . $productId);
        if ($jobId > 0) {
            OSH_Plugin::audit($channel . '_publish_queued', 'product', $productId, ['channel' => $channel, 'product_id' => $productId, 'job' => $jobId, 'source' => 'bulk']);
        } else {
            OSH_Channel_State::record($productId, 0, $channel, 'failed', ['remote_id' => '', 'error' => __('صف‌بندی مجدد ناموفق بود یا وضعیت تغییر کرده است.', 'omniseller-hub')]);
        }
        return $jobId;
    }

    public static function pauseTask(string $taskId): array
    {
        $task = OSH_Tasks::get($taskId);
        if (!$task || (string) $task->type !== 'bulk_publish') {
            return ['ok' => false, 'error' => __('فقط کارهای انتشار گروهی قابل توقف هستند.', 'omniseller-hub')];
        }
        return OSH_Tasks::pause($taskId);
    }

    public static function resumeTask(string $taskId): array
    {
        $task = OSH_Tasks::get($taskId);
        if (!$task || (string) $task->type !== 'bulk_publish') {
            return ['ok' => false, 'error' => __('فقط کارهای انتشار گروهی قابل ادامه هستند.', 'omniseller-hub')];
        }
        return OSH_Tasks::resume($taskId);
    }

    /** Retries only previously failed-to-enqueue items from a bulk task (never sent messages). */
    public static function retryFailed(string $taskId): array
    {
        $task = OSH_Tasks::get($taskId);
        if (!$task || (string) $task->type !== 'bulk_publish') {
            return ['ok' => false, 'error' => __('کار انتشار گروهی پیدا نشد.', 'omniseller-hub')];
        }
        $payload = json_decode((string) $task->payload, true) ?: [];
        $items = [];
        foreach ((array) ($payload['failed_items'] ?? []) as $failed) {
            $pair = (string) ($failed['pair'] ?? '');
            if (preg_match('/^(\d+):([a-z0-9_]+)$/', $pair, $match)) {
                $productId = (int) $match[1];
                $channel = $match[2];
                $state = OSH_Channel_State::get($productId, 0, $channel);
                $action = ($state && (string) $state->state === 'published') ? 'edit' : 'new';
                $items[] = ['pair' => $pair, 'product_id' => $productId, 'channel' => $channel, 'action' => $action];
            }
        }
        if (!$items) {
            return ['ok' => false, 'error' => __('آیتم ناموفقی برای تلاش مجدد وجود ندارد.', 'omniseller-hub')];
        }
        $newId = OSH_Tasks::enqueue('bulk_publish', [
            'items' => $items,
            'total_items' => count($items),
            'queued' => 0,
            'failed' => 0,
            'skipped' => [],
            'failed_items' => [],
        ], 0);
        return $newId !== '' ? ['ok' => true, 'task' => $newId] : ['ok' => false, 'error' => __('ثبت کار جدید ناموفق بود.', 'omniseller-hub')];
    }

    public static function recentTasks(int $limit = 10): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . OSH_Plugin::table('tasks') . " WHERE type = 'bulk_publish' ORDER BY created_at DESC, id DESC LIMIT %d",
            max(1, min(50, $limit))
        )) ?: [];
    }

    /**
     * Automatically publishes a newly published product to channels whose
     * explicit option is enabled. Default is off for every channel.
     */
    public static function autoPublishNewProduct(int $productId): array
    {
        $product = wc_get_product($productId);
        if (!$product || $product->get_status() !== 'publish') {
            return [];
        }
        $results = [];
        foreach (OSH_Plugin::messagingChannelKeys() as $channel) {
            $enabled = (string) get_option('osh_auto_publish_new_' . $channel, 'no') === 'yes';
            if (!$enabled) {
                continue;
            }
            $state = OSH_Channel_State::get($productId, 0, $channel);
            if ($state && in_array((string) $state->state, ['published', 'queued', 'unknown'], true)) {
                $results[$channel] = 0;
                continue;
            }
            $jobId = self::enqueueItem($productId, $channel, 'new');
            $results[$channel] = $jobId;
        }
        return $results;
    }

    /** transition_post_status hook: only a real transition into publish is auto-published. */
    public static function transitionPostStatus($newStatus, $oldStatus, $post): void
    {
        if ((string) $newStatus !== 'publish' || (string) $oldStatus === 'publish') {
            return;
        }
        if (!$post instanceof WP_Post || $post->post_type !== 'product') {
            return;
        }
        self::autoPublishNewProduct((int) $post->ID);
    }

    /** Hook target for newly created products saved through the WooCommerce CRUD API. */
    public static function autoPublishNewProductHook($productId, $product = null): void
    {
        self::autoPublishNewProduct((int) $productId);
    }

    /** Hook target for new products and transitions to publish. */
    public static function maybeAutoPublish($postId, $post = null, $oldStatus = ''): void
    {
        $post = $post instanceof WP_Post ? $post : get_post($postId);
        if (!$post || $post->post_type !== 'product' || $post->post_status !== 'publish') {
            return;
        }
        if ($oldStatus === 'publish') {
            return;
        }
        self::autoPublishNewProduct((int) $post->ID);
    }

    public static function page(): void
    {
        OSH_Admin_UI::shell(__('وضعیت انتشار', 'omniseller-hub'), __('وضعیت هر محصول در هر کانال، انتشار گروهی با پیش‌نمایش و ادامه پس از قطع ارتباط', 'omniseller-hub'), static function (): void {
            if (!OSH_Plugin::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            $channelFilter = OSH_Plugin::getKey('channel');
            $statusFilter = OSH_Plugin::getKey('status');
            $category = OSH_Plugin::getInt('category', 0);
            $search = OSH_Plugin::getText('s');
            $page = max(1, OSH_Plugin::getInt('page_number', 1));
            $result = self::statuses([
                'channel' => $channelFilter,
                'status' => $statusFilter,
                'category' => $category,
                'search' => $search,
                'page' => $page,
                'per_page' => 25,
            ]);
            $preview = get_transient('osh_pub_preview_' . get_current_user_id());
            if (!is_array($preview)) {
                $preview = null;
            }
            $channels = OSH_Plugin::messagingChannelKeys();
            $cats = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]) ?: [];
            $tasks = self::recentTasks(10);
            ?>
            <?php if ($preview) : ?>
                <section class="osh-panel" id="osh-publication-preview">
                    <h2><?php echo esc_html__('پیش‌نمایش انتشار گروهی', 'omniseller-hub'); ?></h2>
                    <div class="osh-inline">
                        <span class="osh-pill ok"><?php echo esc_html(sprintf(__('%d پیام جدید', 'omniseller-hub'), (int) $preview['counts']['new'])); ?></span>
                        <span class="osh-pill muted"><?php echo esc_html(sprintf(__('%d مورد قابل ویرایش', 'omniseller-hub'), (int) $preview['counts']['edit'])); ?></span>
                        <span class="osh-pill <?php echo (int) $preview['counts']['blocked'] > 0 ? 'danger' : 'muted'; ?>"><?php echo esc_html(sprintf(__('%d مورد مسدود/نیازمند بررسی', 'omniseller-hub'), (int) $preview['counts']['blocked'])); ?></span>
                    </div>
                    <table class="osh-table">
                        <thead><tr><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اقدام', 'omniseller-hub'); ?></th><th><?php echo esc_html__('توضیح', 'omniseller-hub'); ?></th></tr></thead>
                        <tbody>
                        <?php foreach ((array) $preview['items'] as $item) : ?>
                            <tr>
                                <td><?php echo esc_html((string) $item['product_name']); ?></td>
                                <td><?php echo esc_html((string) $item['channel_label']); ?></td>
                                <td><span class="osh-pill <?php echo $item['action'] === 'blocked' ? 'danger' : ($item['action'] === 'edit' ? 'muted' : 'ok'); ?>"><?php echo esc_html($item['action'] === 'new' ? __('پیام جدید', 'omniseller-hub') : ($item['action'] === 'edit' ? __('ویرایش پیام موجود', 'omniseller-hub') : __('مسدود', 'omniseller-hub'))); ?></span></td>
                                <td><?php echo esc_html((string) $item['reason']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php if ((int) $preview['counts']['new'] + (int) $preview['counts']['edit'] > 0) : ?>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                            <?php OSH_Plugin::nonceField('osh_publication_start'); ?>
                            <input type="hidden" name="action" value="osh_publication_start">
                            <input type="hidden" name="preview_token" value="<?php echo esc_attr((string) $preview['token']); ?>">
                            <?php foreach ((array) $preview['pairs'] as $pair) : ?>
                                <input type="hidden" name="pairs[]" value="<?php echo esc_attr((string) $pair); ?>">
                            <?php endforeach; ?>
                            <button class="button button-primary"><?php echo esc_html__('تأیید مدیر و شروع انتشار گروهی', 'omniseller-hub'); ?></button>
                        </form>
                    <?php endif; ?>
                    <p class="osh-help"><?php echo esc_html__('موارد مسدود با دلیل نمایش داده می‌شوند و هرگز بی‌صدا ارسال نمی‌شوند. هر مورد از همان مسیر انتشار تکی و صف موجود عبور می‌کند.', 'omniseller-hub'); ?></p>
                </section>
            <?php endif; ?>

            <section class="osh-panel">
                <h2><?php echo esc_html__('وضعیت محصولات در کانال‌ها', 'omniseller-hub'); ?></h2>
                <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="osh-inline">
                    <input type="hidden" name="page" value="osh-publication">
                    <label><?php echo esc_html__('کانال', 'omniseller-hub'); ?>
                        <select name="channel">
                            <option value=""><?php echo esc_html__('همه کانال‌ها', 'omniseller-hub'); ?></option>
                            <?php foreach ($channels as $channelKey) : ?><option value="<?php echo esc_attr($channelKey); ?>" <?php selected($channelFilter, $channelKey); ?>><?php echo esc_html(OSH_Plugin::channelLabel($channelKey)); ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label><?php echo esc_html__('دسته', 'omniseller-hub'); ?>
                        <select name="category">
                            <option value="0"><?php echo esc_html__('همه دسته‌ها', 'omniseller-hub'); ?></option>
                            <?php foreach ($cats as $term) : ?><option value="<?php echo esc_attr((int) $term->term_id); ?>" <?php selected($category, (int) $term->term_id); ?>><?php echo esc_html((string) $term->name); ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?>
                        <select name="status">
                            <option value=""><?php echo esc_html__('همه وضعیت‌ها', 'omniseller-hub'); ?></option>
                            <?php foreach (self::STATUSES as $statusKey) : ?><option value="<?php echo esc_attr($statusKey); ?>" <?php selected($statusFilter, $statusKey); ?>><?php echo esc_html(self::statusLabel($statusKey)); ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label><?php echo esc_html__('جست‌وجوی محصول', 'omniseller-hub'); ?><input type="search" name="s" value="<?php echo esc_attr($search); ?>"></label>
                    <input type="hidden" name="page_number" value="1">
                    <button class="button"><?php echo esc_html__('اعمال فیلتر', 'omniseller-hub'); ?></button>
                </form>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php OSH_Plugin::nonceField('osh_publication_preview'); ?>
                    <input type="hidden" name="action" value="osh_publication_preview">
                    <table class="osh-table">
                        <thead><tr><th><input type="checkbox" aria-label="<?php echo esc_attr__('انتخاب همه', 'omniseller-hub'); ?>" data-osh-check-all="osh-publication-items"></th><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('هماهنگی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('آخرین موفقیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('علت / اقدام بعدی', 'omniseller-hub'); ?></th></tr></thead>
                        <tbody>
                        <?php if (!$result['rows']) : ?><tr class="osh-empty-row"><td colspan="7"><div class="osh-empty is-compact"><?php echo esc_html__('موردی با این فیلترها پیدا نشد.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                        <?php foreach ($result['rows'] as $row) : ?>
                            <tr>
                                <td><input type="checkbox" name="pairs[]" value="<?php echo esc_attr($row['product_id'] . ':' . $row['channel']); ?>" data-osh-check-group="osh-publication-items" aria-label="<?php echo esc_attr(sprintf(__('انتخاب %1$s در %2$s', 'omniseller-hub'), (string) $row['product_name'], (string) $row['channel_label'])); ?>"></td>
                                <td><a href="<?php echo esc_url((string) get_edit_post_link($row['product_id'])); ?>"><?php echo esc_html($row['product_name']); ?></a></td>
                                <td><?php echo esc_html($row['channel_label']); ?></td>
                                <td><span class="osh-pill <?php echo $row['status'] === 'published' ? 'ok' : ($row['status'] === 'unpublished' ? 'muted' : ($row['status'] === 'pending' ? 'muted' : 'danger')); ?>"><?php echo esc_html(self::statusLabel($row['status'])); ?></span></td>
                                <td><?php echo esc_html($row['coordination']); ?><?php if (!empty($row['drift'])) : ?> <span class="osh-pill danger"><?php echo esc_html__('تغییر سایت', 'omniseller-hub'); ?></span><?php endif; ?></td>
                                <td><?php echo esc_html($row['last_confirmed_at'] !== '' ? OSH_Utils::jdate($row['last_confirmed_at']) : '—'); ?></td>
                                <td><?php echo esc_html(($row['error'] !== '' ? $row['error'] . ' — ' : '') . (string) $row['next_action']['label']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <button class="button button-secondary"><?php echo esc_html__('پیش‌نمایش موارد انتخاب‌شده', 'omniseller-hub'); ?></button>
                    <span class="osh-help"><?php echo esc_html(sprintf(__('صفحه %1$d از %2$d', 'omniseller-hub'), $result['page'], $result['pages'])); ?></span>
                    <?php if ($result['pages'] > 1) : ?>
                        <?php if ($result['page'] > 1) : ?><a class="button" href="<?php echo esc_url(add_query_arg('page_number', $result['page'] - 1)); ?>"><?php echo esc_html__('قبلی', 'omniseller-hub'); ?></a><?php endif; ?>
                        <?php if ($result['page'] < $result['pages']) : ?><a class="button" href="<?php echo esc_url(add_query_arg('page_number', $result['page'] + 1)); ?>"><?php echo esc_html__('بعدی', 'omniseller-hub'); ?></a><?php endif; ?>
                    <?php endif; ?>
                </form>
            </section>

            <section class="osh-panel">
                <h2><?php echo esc_html__('انتشار خودکار محصول جدید', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('پیش‌فرض برای همه کانال‌ها خاموش است. فقط با فعال‌سازی صریح هر کانال، محصول تازه‌منتشرشده از همان مسیر گیت و صف ارسال می‌شود.', 'omniseller-hub'); ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php OSH_Plugin::nonceField('osh_publication_auto'); ?>
                    <input type="hidden" name="action" value="osh_publication_auto">
                    <?php foreach ($channels as $channelKey) : ?>
                        <label class="osh-check"><input type="checkbox" name="auto[<?php echo esc_attr($channelKey); ?>]" value="yes" <?php checked(get_option('osh_auto_publish_new_' . $channelKey, 'no'), 'yes'); ?>> <?php echo esc_html(sprintf(__('انتشار خودکار محصول جدید در %s', 'omniseller-hub'), OSH_Plugin::channelLabel($channelKey))); ?></label>
                    <?php endforeach; ?>
                    <button class="button"><?php echo esc_html__('ذخیره گزینه‌های انتشار خودکار', 'omniseller-hub'); ?></button>
                </form>
            </section>

            <section class="osh-panel">
                <h2><?php echo esc_html__('وضعیت مستقل سه عملیات هماهنگ', 'omniseller-hub'); ?></h2>
                <?php
                global $wpdb;
                $latestCampaign = $wpdb->get_row('SELECT id, name, status, updated_at FROM ' . OSH_Plugin::table('campaigns') . ' ORDER BY updated_at DESC, id DESC LIMIT 1');
                $latestApply = $wpdb->get_row("SELECT action, created_at, object_id FROM " . OSH_Plugin::table('audit') . " WHERE action IN ('campaign_applied','campaign_ended','campaign_failed') ORDER BY id DESC LIMIT 1");
                $latestSync = $wpdb->get_row("SELECT id, type, status, updated_at, error FROM " . OSH_Plugin::table('tasks') . " WHERE type IN ('campaign_sync','bulk_publish') ORDER BY updated_at DESC, id DESC LIMIT 1");
                $latestAnnouncement = $wpdb->get_row('SELECT id, status, updated_at FROM ' . OSH_Plugin::table('campaign_announcements') . ' ORDER BY id DESC LIMIT 1');
                $applyLabels = ['campaign_applied' => __('اعمال‌شده', 'omniseller-hub'), 'campaign_ended' => __('پایان‌یافته', 'omniseller-hub'), 'campaign_failed' => __('ناموفق', 'omniseller-hub')];
                $applyStatusLabel = $latestApply && isset($applyLabels[(string) $latestApply->action]) ? $applyLabels[(string) $latestApply->action] : ($latestCampaign ? OSH_Campaign_Announcements::campaignStatusLabel((string) $latestCampaign->status) : __('بدون عملیات', 'omniseller-hub'));
                $applyUpdatedAt = $latestApply ? (string) $latestApply->created_at : ($latestCampaign ? (string) $latestCampaign->updated_at : '');
                ?>
                <table class="osh-table">
                    <thead><tr><th><?php echo esc_html__('عملیات', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('آخرین به‌روزرسانی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('مسیر مستقل', 'omniseller-hub'); ?></th></tr></thead>
                    <tbody>
                        <tr>
                            <td><?php echo esc_html__('اعمال تخفیف سایت', 'omniseller-hub'); ?></td>
                            <td><span class="osh-pill muted"><?php echo esc_html($applyStatusLabel); ?></span></td>
                            <td><?php echo esc_html($applyUpdatedAt !== '' ? OSH_Utils::jdate($applyUpdatedAt) : '—'); ?></td>
                            <td><a href="<?php echo esc_url(admin_url('admin.php?page=osh-campaigns')); ?>"><?php echo esc_html__('تخفیف‌ها', 'omniseller-hub'); ?></a></td>
                        </tr>
                        <tr>
                            <td><?php echo esc_html__('هماهنگی آگهی‌ها', 'omniseller-hub'); ?></td>
                            <td><span class="osh-pill muted"><?php echo esc_html($latestSync ? self::taskStatusLabel((string) $latestSync->status) : __('بدون عملیات', 'omniseller-hub')); ?></span><?php if ($latestSync) : ?> <span class="osh-help"><?php echo esc_html($latestSync->type === 'bulk_publish' ? __('انتشار گروهی', 'omniseller-hub') : __('همگام‌سازی کمپین', 'omniseller-hub')); ?></span><?php endif; ?></td>
                            <td><?php echo esc_html($latestSync ? OSH_Utils::jdate((string) $latestSync->updated_at) : '—'); ?></td>
                            <td><a href="<?php echo esc_url(admin_url('admin.php?page=osh-sync')); ?>"><?php echo esc_html__('بررسی و تعمیر', 'omniseller-hub'); ?></a></td>
                        </tr>
                        <tr>
                            <td><?php echo esc_html__('انتشار اطلاعیه', 'omniseller-hub'); ?></td>
                            <td><span class="osh-pill muted"><?php echo esc_html($latestAnnouncement ? OSH_Campaign_Announcements::statusLabel((string) $latestAnnouncement->status) : __('بدون عملیات', 'omniseller-hub')); ?></span></td>
                            <td><?php echo esc_html($latestAnnouncement ? OSH_Utils::jdate((string) $latestAnnouncement->updated_at) : '—'); ?></td>
                            <td><a href="<?php echo esc_url(admin_url('admin.php?page=osh-announcements')); ?>"><?php echo esc_html__('اطلاعیه کمپین', 'omniseller-hub'); ?></a></td>
                        </tr>
                    </tbody>
                </table>
                <p class="osh-help"><?php echo esc_html__('شکست هر یک از این سه عملیات، وضعیت و ارسال دو عملیات دیگر را برنمی‌گرداند؛ هر کدام صف و وضعیت مستقل خود را دارند.', 'omniseller-hub'); ?></p>
            </section>

            <section class="osh-panel">
                <h2><?php echo esc_html__('کارهای انتشار گروهی اخیر', 'omniseller-hub'); ?></h2>
                <table class="osh-table">
                    <thead><tr><th><?php echo esc_html__('شناسه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('پیشرفت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('نتیجه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اقدام', 'omniseller-hub'); ?></th></tr></thead>
                    <tbody>
                    <?php if (!$tasks) : ?><tr class="osh-empty-row"><td colspan="5"><div class="osh-empty is-compact"><?php echo esc_html__('هنوز کار انتشار گروهی ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($tasks as $task) :
                        $taskPayload = json_decode((string) $task->payload, true) ?: [];
                        $failedItems = (array) ($taskPayload['failed_items'] ?? []);
                        ?>
                        <tr>
                            <td><code><?php echo esc_html((string) $task->id); ?></code></td>
                            <td><span class="osh-pill <?php echo in_array($task->status, ['done'], true) ? 'ok' : ($task->status === 'failed' ? 'danger' : 'muted'); ?>"><?php echo esc_html(self::taskStatusLabel((string) $task->status)); ?></span></td>
                            <td><?php echo esc_html((int) $task->processed . ' / ' . max((int) $task->total, (int) ($taskPayload['total_items'] ?? 0))); ?></td>
                            <td><?php echo esc_html(sprintf(__('%1$d در صف · %2$d ناموفق', 'omniseller-hub'), (int) ($taskPayload['queued'] ?? $task->success), (int) ($taskPayload['failed'] ?? $task->failed))); ?> <?php echo $task->error ? ' — ' . esc_html((string) $task->error) : ''; ?></td>
                            <td>
                                <?php foreach (['pause' => __('توقف', 'omniseller-hub'), 'resume' => __('ادامه', 'omniseller-hub'), 'cancel' => __('لغو', 'omniseller-hub'), 'retry' => __('تلاش مجدد ناموفق‌ها', 'omniseller-hub')] as $op => $label) :
                                    $visible = ($op === 'pause' && $task->status === 'pending')
                                        || ($op === 'resume' && $task->status === 'paused')
                                        || ($op === 'cancel' && in_array($task->status, ['pending', 'running', 'paused'], true))
                                        || ($op === 'retry' && $failedItems && in_array($task->status, ['done', 'failed', 'cancelled'], true));
                                    if (!$visible) {
                                        continue;
                                    }
                                    ?>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline" data-osh-confirm="<?php echo esc_attr(sprintf(__('عملیات «%s» روی این کار انتشار گروهی اجرا شود؟', 'omniseller-hub'), $label)); ?>">
                                        <?php OSH_Plugin::nonceField('osh_publication_task'); ?>
                                        <input type="hidden" name="action" value="osh_publication_task">
                                        <input type="hidden" name="task_id" value="<?php echo esc_attr((string) $task->id); ?>">
                                        <input type="hidden" name="op" value="<?php echo esc_attr($op); ?>">
                                        <button class="button button-small"><?php echo esc_html($label); ?></button>
                                    </form>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
            <?php
        });
    }

    public static function previewHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_publication_preview');
        $raw = isset($_POST['pairs']) && is_array($_POST['pairs']) ? wp_unslash($_POST['pairs']) : [];
        $pairs = array_values(array_filter(array_map('sanitize_text_field', $raw)));
        if (!$pairs) {
            OSH_Plugin::redirect('osh-publication', __('هیچ موردی انتخاب نشده است.', 'omniseller-hub'), 'error');
        }
        $preview = self::preview($pairs);
        $token = wp_generate_password(20, false);
        // Only items shown as publishable/editable are approved by this preview;
        // blocked items are displayed for explanation but can never be started.
        $approved = [];
        foreach ($preview['items'] as $item) {
            if (in_array((string) $item['action'], ['new', 'edit'], true)) {
                $approved[] = (string) $item['pair'];
            }
        }
        set_transient('osh_pub_preview_' . get_current_user_id(), [
            'token' => $token,
            'pairs' => $approved,
            'items' => $preview['items'],
            'counts' => $preview['counts'],
            'created' => time(),
        ], 10 * MINUTE_IN_SECONDS);
        OSH_Plugin::redirect('osh-publication', __('پیش‌نمایش آماده شد؛ برای شروع، تأیید مدیر لازم است.', 'omniseller-hub'));
    }

    public static function startHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_publication_start');
        $stored = get_transient('osh_pub_preview_' . get_current_user_id());
        $token = OSH_Plugin::postText('preview_token');
        $raw = isset($_POST['pairs']) && is_array($_POST['pairs']) ? wp_unslash($_POST['pairs']) : [];
        $pairs = array_values(array_unique(array_filter(array_map('sanitize_text_field', $raw))));
        $approved = array_values(array_map('strval', (array) ($stored['pairs'] ?? [])));
        if (!is_array($stored) || !hash_equals((string) ($stored['token'] ?? ''), $token) || count($pairs) !== count($approved) || array_diff($pairs, $approved) || array_diff($approved, $pairs)) {
            OSH_Plugin::redirect('osh-publication', __('پیش‌نمایش منقضی یا نامعتبر است؛ دوباره پیش‌نمایش بگیرید.', 'omniseller-hub'), 'error');
        }
        delete_transient('osh_pub_preview_' . get_current_user_id());
        $result = self::start($pairs);
        OSH_Plugin::redirect(
            'osh-publication',
            !empty($result['ok'])
                ? sprintf(__('کار انتشار گروهی ثبت شد (شناسه %s) و در پس‌زمینه ادامه می‌یابد.', 'omniseller-hub'), (string) $result['task'])
                : (string) ($result['error'] ?? __('شروع انتشار گروهی ناموفق بود.', 'omniseller-hub')),
            !empty($result['ok']) ? 'success' : 'error'
        );
    }

    public static function autoHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_publication_auto');
        $auto = isset($_POST['auto']) && is_array($_POST['auto']) ? wp_unslash($_POST['auto']) : [];
        foreach (OSH_Plugin::messagingChannelKeys() as $channelKey) {
            $enabled = isset($auto[$channelKey]) && is_scalar($auto[$channelKey]) && (string) $auto[$channelKey] === 'yes';
            update_option('osh_auto_publish_new_' . $channelKey, $enabled ? 'yes' : 'no', false);
        }
        OSH_Plugin::audit('publication_auto_saved', 'settings', 0, [
            'telegram' => get_option('osh_auto_publish_new_telegram', 'no'),
            'bale' => get_option('osh_auto_publish_new_bale', 'no'),
        ]);
        OSH_Plugin::redirect('osh-publication', __('گزینه‌های انتشار خودکار ذخیره شد.', 'omniseller-hub'));
    }

    public static function taskHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_publication_task');
        $taskId = OSH_Plugin::postText('task_id');
        $op = OSH_Plugin::postKey('op');
        $result = match ($op) {
            'pause' => self::pauseTask($taskId),
            'resume' => self::resumeTask($taskId),
            'cancel' => (static function () use ($taskId) {
                $task = OSH_Tasks::get($taskId);
                if (!$task || (string) $task->type !== 'bulk_publish' || !in_array($task->status, ['pending', 'running', 'paused'], true)) {
                    return ['ok' => false, 'error' => __('این کار قابل لغو نیست.', 'omniseller-hub')];
                }
                OSH_Tasks::cancel($taskId);
                return ['ok' => true];
            })(),
            'retry' => self::retryFailed($taskId),
            default => ['ok' => false, 'error' => __('عملیات نامعتبر است.', 'omniseller-hub')],
        };
        OSH_Plugin::audit('publication_task_action', 'task', 0, ['task' => $taskId, 'op' => $op, 'ok' => !empty($result['ok'])]);
        OSH_Plugin::redirect(
            'osh-publication',
            !empty($result['ok']) ? __('وضعیت کار انتشار گروهی به‌روز شد.', 'omniseller-hub') : (string) ($result['error'] ?? __('عملیات ناموفق بود.', 'omniseller-hub')),
            !empty($result['ok']) ? 'success' : 'error'
        );
    }
}
