<?php
/**
 * Campaign discount engine: schedule, apply, end and safely restore.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Campaigns
{
    /** @var array{product_ids:int[], variations:array<int,int[]>}|null */
    private static ?array $targetOverride = null;
    private static ?string $ownershipOverride = null;
    public const TYPES = ['percent', 'fixed', 'set'];
    public const STATUSES = ['DRAFT', 'SCHEDULED', 'ACTIVE', 'COMPLETED', 'CANCELLED', 'FAILED'];

    /** Legacy lowercase statuses stored by earlier releases, mapped to canonical states. */
    public const LEGACY_STATUS_MAP = [
        'draft' => 'DRAFT',
        'scheduled' => 'SCHEDULED',
        'running' => 'ACTIVE',
        'blocked' => 'FAILED',
        'ended' => 'COMPLETED',
        'cancelled' => 'CANCELLED',
    ];

    /** Explicit lifecycle transitions; retries are only allowed from FAILED/SCHEDULED/DRAFT. */
    public const TRANSITIONS = [
        'DRAFT' => ['DRAFT', 'SCHEDULED', 'ACTIVE', 'CANCELLED', 'FAILED'],
        'SCHEDULED' => ['SCHEDULED', 'ACTIVE', 'COMPLETED', 'CANCELLED', 'FAILED'],
        'ACTIVE' => ['ACTIVE', 'COMPLETED', 'CANCELLED', 'FAILED'],
        'FAILED' => ['FAILED', 'SCHEDULED', 'ACTIVE', 'COMPLETED', 'CANCELLED'],
        'COMPLETED' => ['COMPLETED', 'DRAFT', 'SCHEDULED'],
        'CANCELLED' => ['CANCELLED', 'DRAFT', 'SCHEDULED'],
    ];

    public static function normalizeStatus($status): string
    {
        $raw = strtolower(trim((string) $status));
        if (isset(self::LEGACY_STATUS_MAP[$raw])) {
            return self::LEGACY_STATUS_MAP[$raw];
        }
        $upper = strtoupper($raw);
        return in_array($upper, self::STATUSES, true) ? $upper : $upper;
    }

    public static function isTerminalStatus($status): bool
    {
        return in_array(self::normalizeStatus($status), ['COMPLETED', 'CANCELLED'], true);
    }

    public static function canTransition($from, $to): bool
    {
        $from = self::normalizeStatus($from);
        $to = self::normalizeStatus($to);
        if (!isset(self::TRANSITIONS[$from]) || !in_array($to, self::STATUSES, true)) {
            return false;
        }
        return in_array($to, self::TRANSITIONS[$from], true);
    }

    /** Persists a status change only when the explicit transition table allows it. */
    public static function transition(int $campaignId, $to, array $extra = []): bool
    {
        global $wpdb;
        $table = OSH_Plugin::table('campaigns');
        $current = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $campaignId));
        if (!$current) {
            return false;
        }
        $target = self::normalizeStatus($to);
        if (!self::canTransition($current->status, $target)) {
            return false;
        }
        $data = array_merge($extra, ['status' => $target, 'updated_at' => current_time('mysql')]);
        return $wpdb->update($table, $data, ['id' => $campaignId]) !== false;
    }

    /** @var array<string, array<string, array{0:int,1:int}>> */
    private static array $targetCache = [];

    public static function flushTargetCache(): void
    {
        self::$targetCache = [];
    }

    public const OWNERSHIP_POLICIES = ['skip', 'overwrite'];

    /** Explicit per-campaign policy for non-campaign-owned channel prices (default: preserve). */
    public static function ownershipPolicy(int $campaignId): string
    {
        if (self::$ownershipOverride !== null) {
            return self::$ownershipOverride;
        }
        $map = get_option('osh_campaign_ownership_policies', []);
        $policy = is_array($map) ? sanitize_key((string) ($map[$campaignId] ?? 'skip')) : 'skip';
        if (!in_array($policy, self::OWNERSHIP_POLICIES, true)) {
            $policy = 'skip';
        }
        return (string) apply_filters('osh_campaign_ownership_policy', $policy, $campaignId);
    }

    public static function setOwnershipPolicy(int $campaignId, string $policy): void
    {
        if ($campaignId <= 0) {
            return;
        }
        $policy = in_array($policy, self::OWNERSHIP_POLICIES, true) ? $policy : 'skip';
        $map = get_option('osh_campaign_ownership_policies', []);
        $map = is_array($map) ? $map : [];
        $map[$campaignId] = $policy;
        update_option('osh_campaign_ownership_policies', $map, false);
    }

    /**
     * Returns a user-facing ownership conflict reason when a channel price row
     * belongs to a different owner and the campaign policy does not overwrite it.
     */
    public static function ownershipConflict(?object $row, int $campaignId, string $policy): string
    {
        if (!$row) {
            return '';
        }
        $ownerType = (string) ($row->owner_type ?? '');
        $ownerId = (int) ($row->owner_id ?? 0);
        if ($ownerType === 'campaign') {
            return $ownerId === $campaignId ? '' : __('قیمت کانال متعلق به کمپین #', 'omniseller-hub') . $ownerId . __(' است', 'omniseller-hub');
        }
        if ($ownerType === '' ) {
            return $policy === 'overwrite' ? '' : __('قیمت کانال مالکیت مشخصی ندارد؛ سیاست کمپین حفظ مالکیت است', 'omniseller-hub');
        }
        if ($policy === 'overwrite') {
            return '';
        }
        $label = $ownerType === 'rule' ? __('قاعده #', 'omniseller-hub') . $ownerId : ($ownerType === 'manual' ? __('تنظیم دستی', 'omniseller-hub') : $ownerType . ' #' . $ownerId);
        return __('قیمت کانال متعلق به ', 'omniseller-hub') . $label . __(' است؛ سیاست کمپین حفظ مالکیت است', 'omniseller-hub');
    }

    /** Campaign selling price from a base price. Amount is a discount for percent/fixed. */
    public static function price(float $base, string $type, float $amount, int $round = 1000): float
    {
        if ($base <= 0) {
            return 0.0;
        }
        return match ($type) {
            'set' => OSH_Pricing::target($amount, $round),
            'fixed' => OSH_Pricing::compute($base, 'fixed', -abs($amount), $round),
            default => OSH_Pricing::compute($base, 'percent', -abs($amount), $round)
        };
    }

    /** @return array{ok: bool, errors: string[]} */
    public static function validate(array $data): array
    {
        $errors = [];
        if (trim((string) ($data['name'] ?? '')) === '') {
            $errors[] = __('نام کمپین لازم است', 'omniseller-hub');
        }
        $startRaw = (string) ($data['start_at'] ?? '');
        $endRaw = (string) ($data['end_at'] ?? '');
        $start = OSH_Utils::isValidMysqlDatetime($startRaw) ? OSH_Utils::toTimestamp($startRaw) : null;
        $end = OSH_Utils::isValidMysqlDatetime($endRaw) ? OSH_Utils::toTimestamp($endRaw) : null;
        if ($start === null || $end === null) {
            $errors[] = __('تاریخ شروع و پایان معتبر لازم است', 'omniseller-hub');
        } elseif ($end <= $start) {
            $errors[] = __('پایان کمپین باید بعد از شروع باشد', 'omniseller-hub');
        }
        if (!in_array($data['type'] ?? '', self::TYPES, true)) {
            $errors[] = __('نوع تخفیف نامعتبر است', 'omniseller-hub');
        }
        $amount = (float) ($data['amount'] ?? 0);
        if (!is_finite($amount) || $amount <= 0) {
            $errors[] = __('مقدار تخفیف باید عددی متناهی و مثبت باشد', 'omniseller-hub');
        }
        if (($data['type'] ?? '') === 'percent' && $amount > 95) {
            $errors[] = __('تخفیف درصدی بیش از ۹۵٪ مجاز نیست', 'omniseller-hub');
        }
        if (empty($data['channels'])) {
            $errors[] = __('حداقل یک کانال انتخاب کن', 'omniseller-hub');
        }
        return ['ok' => !$errors, 'errors' => $errors];
    }

    /** Channel price rows for a product/variation tuple. */
    public static function channelPrice(int $productId, string $channel, int $variationId = 0): ?float
    {
        return OSH_Plugin::channelPrice($productId, $channel, $variationId);
    }

    /**
     * Effective item keys, using the same rules as targets(): a category
     * filters the selection and a selected variation overrides its parent.
     *
     * @return array<string, array{0:int,1:int}> keyed by "product:variation"
     */
    /** All product_cat term IDs a campaign targets (category_ids CSV, legacy category_id fallback). */
    public static function categoryIds(object $campaign): array
    {
        $ids = [];
        if (!empty($campaign->category_ids)) {
            foreach (explode(',', (string) $campaign->category_ids) as $part) {
                $id = (int) trim($part);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }
        if (!$ids && !empty($campaign->category_id)) {
            $ids[] = (int) $campaign->category_id;
        }
        return array_values(array_unique($ids));
    }

    public static function targetKeys(object $campaign): array
    {
        $categoryIds = self::categoryIds($campaign);
        $cacheKey = (int) $campaign->id . '|' . md5(implode(',', $categoryIds) . '|' . (string) ($campaign->updated_at ?? ''));
        if (array_key_exists($cacheKey, self::$targetCache)) {
            return self::$targetCache[$cacheKey];
        }
        global $wpdb;
        $selection = $wpdb->get_results($wpdb->prepare('SELECT product_id, variation_id FROM ' . OSH_Plugin::table('campaign_products') . ' WHERE campaign_id = %d', (int) $campaign->id));
        $specific = [];
        $parents = [];
        foreach ($selection as $selectedRow) {
            if ((int) $selectedRow->variation_id > 0) {
                $specific[(int) $selectedRow->product_id][] = (int) $selectedRow->variation_id;
            } else {
                $parents[(int) $selectedRow->product_id] = true;
            }
        }
        $productIds = array_values(array_unique(array_merge(array_keys($parents), array_keys($specific))));
        // A deterministic order keeps page boundaries stable; without it a large
        // catalog can repeat or skip products across pages and miss conflicts.
        $args = ['limit' => 100, 'page' => 1, 'return' => 'ids', 'status' => 'publish', 'paginate' => true, 'orderby' => 'ID', 'order' => 'ASC'];
        if ($categoryIds) {
            $slugs = [];
            foreach ($categoryIds as $categoryId) {
                $term = get_term($categoryId, 'product_cat');
                if (!$term || is_wp_error($term)) {
                    return self::$targetCache[$cacheKey] = [];
                }
                $slugs[] = $term->slug;
            }
            $args['category'] = $slugs;
        }
        if ($productIds) {
            $args['include'] = array_map('intval', $productIds);
        } elseif (!$categoryIds) {
            return self::$targetCache[$cacheKey] = [];
        }
        $keys = [];
        $maxPages = max(1, (int) apply_filters('osh_campaign_max_target_pages', 100));
        $page = 1;
        do {
            $args['page'] = $page;
            $result = wc_get_products($args);
            $productPage = is_object($result) && isset($result->products) ? (array) $result->products : (is_array($result) ? $result : []);
            $totalPages = is_object($result) && isset($result->max_num_pages) ? max(1, (int) $result->max_num_pages) : 1;
            $children = OSH_Utils::variationChildren(array_map('intval', $productPage));
            foreach ($productPage as $productId) {
                $productId = (int) $productId;
                if (!empty($specific[$productId])) {
                    foreach ($specific[$productId] as $variationId) {
                        $keys[$productId . ':' . $variationId] = [$productId, $variationId];
                    }
                    continue;
                }
                $keys[$productId . ':0'] = [$productId, 0];
                foreach ($children[$productId] ?? [] as $variationId) {
                    $keys[$productId . ':' . $variationId] = [$productId, $variationId];
                }
            }
            $page++;
        } while ($page <= $totalPages && $page <= $maxPages && count($productPage) === 100);
        return self::$targetCache[$cacheKey] = $keys;
    }

    /** Expands a campaign into concrete [item, product_id, variation_id, label] targets. */
    public static function targets(object $campaign): array
    {
        $targets = [];
        $keys = self::targetKeys($campaign);
        $prime = [];
        foreach ($keys as [$productId, $variationId]) {
            $prime[] = $variationId ?: $productId;
            if ($variationId) {
                $prime[] = $productId;
            }
        }
        OSH_Utils::primeProductCaches($prime);
        foreach ($keys as [$productId, $variationId]) {
            $item = wc_get_product($variationId ?: $productId);
            if (!$item) {
                continue;
            }
            $label = $item->get_name();
            if ($variationId) {
                $parent = wc_get_product($productId);
                $label = ($parent ? $parent->get_name() : '#' . $productId) . ' / ' . $item->get_name();
            }
            $targets[] = [$item, $productId, $variationId, $label];
        }
        return $targets;
    }

    public static function channels(object $campaign): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $campaign->channels))));
    }

    /**
     * Preview rows are streamed page by page and only the requested number
     * of rows is retained; a large catalog/campaign never materializes all
     * targets just to render a short preview.
     *
     * @return array<int, array{label: string, variation: int, channel: string, base: float, new: float, delta: float, old_sale: string, skip: string}>
     */
    public static function preview(object $campaign, int $limit = 40): array
    {
        $rows = [];
        self::streamPreview($campaign, static function (array $row) use (&$rows): void {
            $rows[] = $row;
        }, max(1, min(200, $limit)));
        return $rows;
    }

    /**
     * In-memory preview for an unsaved campaign/selection. Does not write
     * campaign rows, selections, schedules or prices.
     *
     * @param int[] $productIds
     * @param array<int, array{0:int,1:int}> $variationPairs
     */
    public static function previewSelection(object $campaign, array $productIds, array $variationPairs = [], int $limit = 40, ?string $ownershipPolicy = null): array
    {
        $previousTargets = self::$targetOverride;
        $previousOwnership = self::$ownershipOverride;
        $specific = [];
        foreach ($variationPairs as $pair) {
            $specific[(int) $pair[0]][] = (int) $pair[1];
        }
        self::$targetOverride = [
            'product_ids' => array_values(array_unique(array_map('intval', $productIds))),
            'variations' => $specific,
        ];
        if ($ownershipPolicy !== null) {
            self::$ownershipOverride = $ownershipPolicy;
        }
        try {
            return self::preview($campaign, $limit);
        } finally {
            self::$targetOverride = $previousTargets;
            self::$ownershipOverride = $previousOwnership;
        }
    }

    /**
     * Streams campaign target products/variations (id, variation, label,
     * product) without computing channel prices. Used by independent campaign
     * announcements which resolve their own per-channel price history.
     */
    public static function streamTargets(object $campaign, callable $callback): int
    {
        $count = 0;
        $pageSize = max(1, min(500, (int) apply_filters('osh_campaign_preview_page_size', 100)));
        $cursor = 0;
        do {
            $page = self::chunkTargetProductIds($campaign, $cursor, $pageSize);
            $cursor = (int) $page['cursor'];
            $keys = self::expandTargetKeys($campaign, $page['ids']);
            $prime = [];
            foreach ($keys as [$productId, $variationId]) {
                $prime[] = $variationId ?: $productId;
                if ($variationId) {
                    $prime[] = $productId;
                }
            }
            OSH_Utils::primeProductCaches($prime);
            foreach ($keys as [$productId, $variationId]) {
                $item = wc_get_product($variationId ?: $productId);
                if (!$item) {
                    continue;
                }
                if ($variationId === 0 && $item->is_type('variable') && $item->get_children()) {
                    // Variable products are represented by their variation keys;
                    // the parent placeholder has no own price history to announce.
                    continue;
                }
                $label = $item->get_name();
                if ($variationId) {
                    $parent = wc_get_product($productId);
                    $label = ($parent ? $parent->get_name() : '#' . $productId) . ' / ' . $label;
                }
                $callback([
                    'product_id' => $productId,
                    'variation_id' => $variationId,
                    'label' => $label,
                    'item' => $item,
                ]);
                $count++;
            }
            if (!$page['more']) {
                break;
            }
        } while (true);
        return $count;
    }

    /**
     * Streams preview rows page by page without materializing the whole
     * catalog. A zero $limit streams every row (used by campaign announcements).
     */
    public static function streamPreview(object $campaign, callable $callback, int $limit = 0): int
    {
        $count = 0;
        $limit = max(0, $limit);
        $channels = self::channels($campaign);
        $ownershipPolicy = self::ownershipPolicy((int) $campaign->id);
        $pageSize = max(1, min(500, (int) apply_filters('osh_campaign_preview_page_size', 100)));
        $cursor = 0;
        do {
            $page = self::chunkTargetProductIds($campaign, $cursor, $pageSize);
            $cursor = (int) $page['cursor'];
            $keys = self::expandTargetKeys($campaign, $page['ids']);
            $priceMap = self::channelPriceMap($page['ids'], $channels);
            $prime = [];
            foreach ($keys as [$productId, $variationId]) {
                $prime[] = $variationId ?: $productId;
                if ($variationId) {
                    $prime[] = $productId;
                }
            }
            OSH_Utils::primeProductCaches($prime);
            foreach ($keys as [$productId, $variationId]) {
                $item = wc_get_product($variationId ?: $productId);
                if (!$item) {
                    continue;
                }
                $label = $item->get_name();
                if ($variationId) {
                    $parent = wc_get_product($productId);
                    $label = ($parent ? $parent->get_name() : '#' . $productId) . ' / ' . $label;
                }
                $regular = (float) $item->get_regular_price();
                if ($regular <= 0) {
                    continue;
                }
                foreach ($channels as $channel) {
                    $skip = '';
                    $oldSale = '';
                    if ($channel === 'woocommerce') {
                        $base = $regular;
                        $oldSale = (string) $item->get_sale_price();
                        $ownerMeta = (int) $item->get_meta('_osh_campaign_id');
                        if ($oldSale !== '' && $ownerMeta !== (int) $campaign->id) {
                            $skip = __('محصول از قبل قیمت حراج دارد', 'omniseller-hub');
                        }
                    } else {
                        $existingRow = $priceMap[$productId . ':' . $variationId . ':' . $channel] ?? null;
                        $existing = $existingRow ? (float) $existingRow->price : null;
                        if ($existing === null || $existing <= 0) {
                            continue; // never fall back to the WooCommerce price for a channel
                        }
                        $base = $existing;
                        $oldSale = (string) $existing;
                        $skip = self::ownershipConflict($existingRow, (int) $campaign->id, $ownershipPolicy);
                    }
                    $new = self::price($base, $campaign->type, (float) $campaign->amount, (int) $campaign->round_to);
                    if ($new <= 0) {
                        continue;
                    }
                    $callback([
                        'product_id' => $productId,
                        'variation_id' => $variationId,
                        'label' => $label,
                        'variation' => $variationId,
                        'channel' => $channel,
                        'base' => $base,
                        'new' => $new,
                        'delta' => $base > 0 ? round((($new - $base) / $base) * 100, 2) : 0.0,
                        'old_sale' => $oldSale,
                        'skip' => $skip,
                    ]);
                    $count++;
                    if ($limit > 0 && $count >= $limit) {
                        return $count;
                    }
                }
            }
            if (!$page['more']) {
                break;
            }
        } while (true);
        return $count;
    }

    /**
     * Channel price rows for one bounded product page, keyed by product:variation:channel.
     *
     * @param int[] $productIds
     * @param string[] $channels
     * @return array<string, object>
     */
    private static function channelPriceMap(array $productIds, array $channels): array
    {
        global $wpdb;
        $channels = array_values(array_filter($channels, static fn ($channel) => $channel !== 'woocommerce'));
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        if (!$productIds || !$channels) {
            return [];
        }
        $map = [];
        $channelPlaceholders = implode(',', array_fill(0, count($channels), '%s'));
        foreach (array_chunk($productIds, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT * FROM ' . OSH_Plugin::table('channel_prices') . " WHERE product_id IN ({$placeholders}) AND channel_key IN ({$channelPlaceholders})",
                ...array_merge($chunk, $channels)
            )) ?: [];
            foreach ($rows as $row) {
                $map[(int) $row->product_id . ':' . (int) $row->variation_id . ':' . (string) $row->channel_key] = $row;
            }
        }
        return $map;
    }

    /** Do two campaigns overlap in time and share at least one channel? */
    public static function overlaps(object $a, object $b): bool
    {
        return $a->start_at <= $b->end_at
            && $b->start_at <= $a->end_at
            && (bool) array_intersect(self::channels($a), self::channels($b));
    }

    /**
     * Overlapping campaigns that touch the same product/variation and channel.
     * Category-only campaigns participate through targetKeys().
     *
     * @return array<int, array{id:int,name:string,items:int}>
     */
    public static function conflicts(object $campaign, ?array $campaigns = null): array
    {
        global $wpdb;
        if ($campaigns === null) {
            $campaigns = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . " WHERE id <> %d AND status IN ('ACTIVE','SCHEDULED','running','scheduled')", (int) $campaign->id));
        }
        $mine = self::targetKeys($campaign);
        if (!$mine) {
            return [];
        }
        $out = [];
        foreach ($campaigns as $other) {
            if ((int) $other->id === (int) $campaign->id
                || !in_array(self::normalizeStatus($other->status), ['ACTIVE', 'SCHEDULED'], true)
                || !self::overlaps($campaign, $other)) {
                continue;
            }
            $items = count(array_intersect_key($mine, self::targetKeys($other)));
            if ($items) {
                $out[(int) $other->id] = ['id' => (int) $other->id, 'name' => $other->name, 'items' => $items];
            }
        }
        return array_values($out);
    }

    /** A conflicting running/scheduled campaign, as a user-facing message. */
    public static function conflict(object $campaign): ?string
    {
        $conflicts = self::conflicts($campaign);
        if (!$conflicts) {
            return null;
        }
        $first = $conflicts[0];
        return sprintf(__('با کمپین «%s» (#%d) در %d مورد تداخل دارد', 'omniseller-hub'), $first['name'], $first['id'], $first['items']);
    }

    /** Pairwise conflict map for the campaign table. */
    public static function conflictMap(array $campaigns): array
    {
        $map = [];
        $active = [];
        foreach ($campaigns as $campaign) {
            if (in_array(self::normalizeStatus($campaign->status), ['ACTIVE', 'SCHEDULED'], true)) {
                $active[(int) $campaign->id] = $campaign;
            }
        }
        $active = array_values($active);
        for ($i = 0; $i < count($active); $i++) {
            for ($j = $i + 1; $j < count($active); $j++) {
                $a = $active[$i];
                $b = $active[$j];
                if ((int) $a->id === (int) $b->id || !self::overlaps($a, $b)) {
                    continue;
                }
                $items = count(array_intersect_key(self::targetKeys($a), self::targetKeys($b)));
                if (!$items) {
                    continue;
                }
                $map[(int) $a->id][] = ['id' => (int) $b->id, 'name' => $b->name, 'items' => $items];
                $map[(int) $b->id][] = ['id' => (int) $a->id, 'name' => $a->name, 'items' => $items];
            }
        }
        return $map;
    }

    /** Public engine lock used by campaign save/delete to serialize with apply/end. */
    public static function acquireEngineLock(int $timeout = 5): string
    {
        return self::acquireLock('campaign_engine', $timeout);
    }

    public static function releaseEngineLock(string $lock): void
    {
        self::releaseLock($lock);
    }

    /** Acquires a named MySQL advisory lock on this site's connection. */
    private static function acquireLock(string $name, int $timeout = 10): string
    {
        global $wpdb;
        $lock = 'osh_c_' . substr(md5((defined('DB_NAME') ? DB_NAME : '') . '|' . $name), 0, 40);
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, $timeout));
        return (int) $got === 1 ? $lock : '';
    }

    private static function releaseLock(string $lock): void
    {
        if ($lock === '') {
            return;
        }
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }

    /** Whether a campaign still owns or has unresolved applied state. */
    public static function hasAppliedState(int $campaignId): bool
    {
        global $wpdb;
        $cmpLike = $wpdb->esc_like('cmp_') . '%';
        $open = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . OSH_Plugin::table('price_history') . " WHERE rule_id = %d AND batch_id LIKE %s AND status IN ('applied','pending','ending')",
            $campaignId,
            $cmpLike
        ));
        if ($open > 0) {
            return true;
        }
        $owned = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . OSH_Plugin::table('channel_prices') . " WHERE owner_type = 'campaign' AND owner_id = %d",
            $campaignId
        ));
        return $owned > 0;
    }

    /** @return array{ok:bool, reason:string} */
    public static function canDelete(int $campaignId): array
    {
        global $wpdb;
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $campaignId));
        if (!$campaign) {
            return ['ok' => false, 'reason' => __('کمپین پیدا نشد.', 'omniseller-hub')];
        }
        if (self::normalizeStatus($campaign->status) === 'ACTIVE') {
            return ['ok' => false, 'reason' => __('کمپین فعال را اول پایان بده یا بازگردانی کن.', 'omniseller-hub')];
        }
        if (self::hasAppliedState($campaignId)) {
            return ['ok' => false, 'reason' => __('این کمپین تاریخچه اعمال‌شده یا مالکیت کانال دارد؛ اول آن را پایان بده یا بازگردانی کن.', 'omniseller-hub')];
        }
        return ['ok' => true, 'reason' => ''];
    }

    /** Marks a still-scheduled/blocked campaign that expired without applying as ended. */
    public static function expireUnapplied(object $campaign, string $phase = 'expire'): array
    {
        global $wpdb;
        $id = (int) $campaign->id;
        if (self::hasAppliedState($id)) {
            return self::end($id, 'COMPLETED');
        }
        $current = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $id));
        if (!$current) {
            return ['ok' => false, 'error' => __('کمپین پیدا نشد', 'omniseller-hub')];
        }
        if (self::isTerminalStatus($current->status)) {
            return ['ok' => true, 'expired' => true, 'restored' => 0, 'skipped' => 0, 'recalculated' => 0, 'already_ended' => true];
        }
        if (!self::canTransition($current->status, 'COMPLETED')) {
            return ['ok' => false, 'error' => __('وضعیت کمپین اجازه پایان خودکار ندارد.', 'omniseller-hub')];
        }
        if (!self::transition($id, 'COMPLETED')) {
            return ['ok' => false, 'error' => __('ثبت وضعیت پایان کمپین ناموفق بود.', 'omniseller-hub')];
        }
        $details = ['status' => 'COMPLETED', 'expired' => true, 'restored' => 0, 'skipped' => 0, 'recalculated' => 0, 'phase' => $phase];
        OSH_Plugin::audit('campaign_ended', 'campaign', $id, $details);
        return ['ok' => true, 'expired' => true, 'restored' => 0, 'skipped' => 0, 'recalculated' => 0];
    }

    /**
     * Applies the campaign to WooCommerce (sale price) and to channel prices.
     * All campaign mutations are serialized with a DB advisory lock. Each target
     * is journaled in price_history as pending before the write and marked
     * applied after it, so a crash or retry resumes without compounding discounts.
     */
    public static function apply(int $campaignId): array
    {
        $lock = self::acquireLock('campaign_engine');
        if ($lock === '') {
            return ['ok' => false, 'error' => __('عملیات کمپین در حال اجراست؛ کمی بعد دوباره تلاش کن.', 'omniseller-hub'), 'busy' => true];
        }
        try {
            return self::applyLocked($campaignId);
        } catch (Throwable $error) {
            $safe = mb_substr(sanitize_text_field($error->getMessage()), 0, 200);
            self::transition($campaignId, 'FAILED');
            OSH_Plugin::audit('campaign_failed', 'campaign', $campaignId, ['phase' => 'apply', 'error' => $safe]);
            return ['ok' => false, 'error' => __('اعمال کمپین نیمه‌کاره متوقف شد و قابل ازسرگیری است: ', 'omniseller-hub') . $safe, 'failed' => true];
        } finally {
            self::releaseLock($lock);
        }
    }

    /**
     * Keyset page of product IDs that belong to a campaign target set.
     * Explicit selections are intersected with the category, matching the
     * historical wc_get_products(include + category) behaviour.
     *
     * @return array{ids:int[], cursor:int, more:bool}
     */
    private static function chunkTargetProductIds(object $campaign, int $cursor, int $limit): array
    {
        global $wpdb;
        $limit = max(1, min(500, $limit));
        if (self::$targetOverride !== null) {
            $selected = array_values(array_unique(array_filter(array_map('intval', self::$targetOverride['product_ids'] ?? []), static fn ($productId) => $productId > 0)));
            sort($selected);
            $categoryIds = self::categoryIds($campaign);
            if (!$selected) {
                if (!$categoryIds) {
                    return ['ids' => [], 'cursor' => $cursor, 'more' => false];
                }
                $categoryPlaceholders = implode(',', array_fill(0, count($categoryIds), '%d'));
                $categoryIdsQuery = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                    "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
                     INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
                     INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
                     WHERE p.post_type = 'product' AND p.post_status = 'publish'
                       AND tt.taxonomy = 'product_cat' AND tt.term_id IN ({$categoryPlaceholders}) AND p.ID > %d
                     ORDER BY p.ID ASC LIMIT %d",
                    ...array_merge($categoryIds, [$cursor, $limit])
                )));
                return ['ids' => $categoryIdsQuery, 'cursor' => $categoryIdsQuery ? (int) end($categoryIdsQuery) : $cursor, 'more' => count($categoryIdsQuery) === $limit];
            }
            if ($categoryIds) {
                $placeholders = implode(',', array_fill(0, count($selected), '%d'));
                $categoryPlaceholders = implode(',', array_fill(0, count($categoryIds), '%d'));
                $eligible = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                    "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
                     INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
                     INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
                     WHERE p.post_type = 'product' AND p.post_status = 'publish'
                       AND p.ID IN ({$placeholders})
                       AND tt.taxonomy = 'product_cat' AND tt.term_id IN ({$categoryPlaceholders})
                     ORDER BY p.ID ASC",
                    ...array_merge($selected, $categoryIds)
                )));
            } else {
                $placeholders = implode(',', array_fill(0, count($selected), '%d'));
                $eligible = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID IN ({$placeholders}) ORDER BY ID ASC",
                    ...$selected
                )));
            }
            $eligible = array_values(array_filter($eligible, static fn ($productId) => $productId > $cursor));
            $ids = array_slice($eligible, 0, $limit);
            return ['ids' => $ids, 'cursor' => $ids ? (int) end($ids) : $cursor, 'more' => count($eligible) > $limit];
        }
        $hasSelection = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . OSH_Plugin::table('campaign_products') . ' WHERE campaign_id = %d',
            (int) $campaign->id
        )) > 0;
        $categoryIds = self::categoryIds($campaign);
        if (!$hasSelection && !$categoryIds) {
            return ['ids' => [], 'cursor' => $cursor, 'more' => false];
        }
        foreach ($categoryIds as $categoryId) {
            $term = get_term($categoryId, 'product_cat');
            if (!$term || is_wp_error($term)) {
                return ['ids' => [], 'cursor' => $cursor, 'more' => false];
            }
        }
        $categoryPlaceholders = implode(',', array_fill(0, count($categoryIds), '%d'));
        if ($hasSelection) {
            // Explicit selections stay keyset-paged in SQL; category filters
            // are part of the page query so a filtered row can never shorten
            // the page or leave the cursor ahead of unread selections.
            $sql = 'SELECT DISTINCT cp.product_id FROM ' . OSH_Plugin::table('campaign_products') . ' cp
                    INNER JOIN ' . $wpdb->posts . " p ON p.ID = cp.product_id AND p.post_type = 'product' AND p.post_status = 'publish'";
            $args = [(int) $campaign->id];
            if ($categoryIds) {
                $sql .= " INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = cp.product_id
                          INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
                          WHERE cp.campaign_id = %d AND tt.taxonomy = 'product_cat' AND tt.term_id IN ({$categoryPlaceholders}) AND cp.product_id > %d";
                $args = array_merge($args, $categoryIds, [$cursor, $limit]);
            } else {
                $sql .= ' WHERE cp.campaign_id = %d AND cp.product_id > %d';
                $args[] = $cursor;
                $args[] = $limit;
            }
            $sql .= ' ORDER BY cp.product_id ASC LIMIT %d';
            $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare($sql, ...$args)));
            return ['ids' => $ids, 'cursor' => $ids ? (int) end($ids) : $cursor, 'more' => count($ids) === $limit];
        }
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
             WHERE p.post_type = 'product' AND p.post_status = 'publish'
               AND tt.taxonomy = 'product_cat' AND tt.term_id IN ({$categoryPlaceholders}) AND p.ID > %d
             ORDER BY p.ID ASC LIMIT %d",
            ...array_merge($categoryIds, [$cursor, $limit])
        )));
        return ['ids' => $ids, 'cursor' => $ids ? (int) end($ids) : $cursor, 'more' => count($ids) === $limit];
    }

    /**
     * Expands one bounded page of product IDs into concrete [product, variation]
     * keys, honouring explicit variation selections.
     *
     * @return array<int, array{0:int,1:int}>
     */
    private static function expandTargetKeys(object $campaign, array $productIds): array
    {
        global $wpdb;
        if (!$productIds) {
            return [];
        }
        $specific = [];
        if (self::$targetOverride !== null) {
            $specific = self::$targetOverride['variations'] ?? [];
        } else {
            $placeholders = implode(',', array_fill(0, count($productIds), '%d'));
            $selection = $wpdb->get_results($wpdb->prepare(
                'SELECT product_id, variation_id FROM ' . OSH_Plugin::table('campaign_products') . " WHERE campaign_id = %d AND product_id IN ({$placeholders})",
                ...array_merge([(int) $campaign->id], $productIds)
            )) ?: [];
            foreach ($selection as $selectedRow) {
                if ((int) $selectedRow->variation_id > 0) {
                    $specific[(int) $selectedRow->product_id][] = (int) $selectedRow->variation_id;
                }
            }
        }
        $keys = [];
        $children = OSH_Utils::variationChildren($productIds);
        foreach ($productIds as $productId) {
            if (!empty($specific[$productId])) {
                foreach (array_unique($specific[$productId]) as $variationId) {
                    $keys[] = [(int) $productId, (int) $variationId];
                }
                continue;
            }
            $keys[] = [(int) $productId, 0];
            foreach ($children[(int) $productId] ?? [] as $variationId) {
                $keys[] = [(int) $productId, (int) $variationId];
            }
        }
        return $keys;
    }

    /**
     * Loads the campaign journal for one bounded page of products.
     *
     * @return array<string, object>
     */
    private static function journalFor(int $campaignId, array $productIds): array
    {
        global $wpdb;
        if (!$productIds) {
            return [];
        }
        $history = OSH_Plugin::table('price_history');
        $cmpLike = $wpdb->esc_like('cmp_') . '%';
        $placeholders = implode(',', array_fill(0, count($productIds), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$history} WHERE rule_id = %d AND batch_id LIKE %s AND product_id IN ({$placeholders}) ORDER BY id ASC",
            ...array_merge([$campaignId, $cmpLike], $productIds)
        )) ?: [];
        $journal = [];
        foreach ($rows as $row) {
            $key = $row->channel_key . '|' . (int) $row->product_id . '|' . (int) $row->variation_id;
            if (!isset($journal[$key]) || in_array($row->status, ['pending', 'applied'], true)) {
                $journal[$key] = $row;
            }
        }
        return $journal;
    }

    private static function applyLocked(int $campaignId): array
    {
        global $wpdb;
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $campaignId));
        if (!$campaign) {
            return ['ok' => false, 'error' => __('کمپین پیدا نشد', 'omniseller-hub')];
        }
        $table = OSH_Plugin::table('campaigns');
        $status = self::normalizeStatus($campaign->status);
        if (in_array($status, ['COMPLETED', 'CANCELLED'], true) || !in_array($status, ['DRAFT', 'SCHEDULED', 'ACTIVE', 'FAILED'], true)) {
            return ['ok' => false, 'error' => __('وضعیت کمپین اجازه اعمال ندارد.', 'omniseller-hub')];
        }
        self::flushTargetCache();
        $now = time();
        $start = OSH_Utils::toTimestamp((string) $campaign->start_at);
        $end = OSH_Utils::toTimestamp((string) $campaign->end_at);
        if ($start === null || $end === null) {
            return ['ok' => false, 'error' => __('تاریخ شروع یا پایان کمپین معتبر نیست.', 'omniseller-hub')];
        }
        if ($end <= $now) {
            if (in_array($status, ['SCHEDULED', 'FAILED'], true)) {
                self::expireUnapplied($campaign, 'apply_expired');
            }
            return ['ok' => false, 'error' => __('زمان پایان کمپین گذشته است.', 'omniseller-hub'), 'expired' => true];
        }
        if ($start > $now) {
            return ['ok' => false, 'error' => __('کمپین هنوز به زمان شروع نرسیده است.', 'omniseller-hub'), 'not_started' => true];
        }

        $historyTable = OSH_Plugin::table('price_history');
        $cmpLike = $wpdb->esc_like('cmp_') . '%';
        $appliedBefore = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$historyTable} WHERE rule_id = %d AND batch_id LIKE %s AND status = 'applied'",
            $campaignId,
            $cmpLike
        ));
        $skippedBefore = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$historyTable} WHERE rule_id = %d AND batch_id LIKE %s AND status = 'skipped'",
            $campaignId,
            $cmpLike
        ));
        $pendingRow = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$historyTable} WHERE rule_id = %d AND batch_id LIKE %s AND status = 'pending' ORDER BY id ASC LIMIT 1",
            $campaignId,
            $cmpLike
        ));
        $hasPending = $pendingRow !== null;
        $firstRow = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$historyTable} WHERE rule_id = %d AND batch_id LIKE %s ORDER BY id ASC LIMIT 1",
            $campaignId,
            $cmpLike
        ));
        $batchId = $pendingRow ? (string) $pendingRow->batch_id : (string) ($firstRow->batch_id ?? '');
        if ($status === 'ACTIVE' && !$hasPending && ($appliedBefore > 0 || $skippedBefore > 0)) {
            // Idempotent repeated call: never compound or duplicate an already running campaign.
            return ['ok' => true, 'batch' => $batchId, 'applied' => $appliedBefore, 'skipped' => $skippedBefore, 'already_applied' => true];
        }

        $conflict = self::conflict($campaign);
        if ($conflict) {
            self::transition($campaignId, 'FAILED');
            OSH_Plugin::audit('campaign_failed', 'campaign', $campaignId, ['phase' => 'apply', 'error' => mb_substr(sanitize_text_field($conflict), 0, 200), 'conflict' => true]);
            return ['ok' => false, 'error' => $conflict, 'conflict' => true];
        }

        if ($batchId === '') {
            $batchId = 'cmp_' . $campaignId . '_' . gmdate('YmdHis');
        }
        $channels = self::channels($campaign);
        $prices = OSH_Plugin::table('channel_prices');
        $applied = 0;
        $skipped = 0;
        $overrides = [];
        $ownershipSkips = [];
        $ownershipPolicy = self::ownershipPolicy($campaignId);
        $parentsDone = [];
        $pageSize = max(1, min(500, (int) apply_filters('osh_campaign_apply_page_size', 100)));
        try {
            $cursor = 0;
            do {
                $page = self::chunkTargetProductIds($campaign, $cursor, $pageSize);
                $cursor = (int) $page['cursor'];
                if (!$page['ids']) {
                    break;
                }
                $journal = self::journalFor($campaignId, $page['ids']);
                $keys = self::expandTargetKeys($campaign, $page['ids']);
                $prime = [];
                foreach ($keys as [$productId, $variationId]) {
                    $prime[] = $variationId ?: $productId;
                    if ($variationId) {
                        $prime[] = $productId;
                    }
                }
                OSH_Utils::primeProductCaches($prime);
                foreach ($keys as [$productId, $variationId]) {
                    $item = wc_get_product($variationId ?: $productId);
                    if (!$item) {
                        continue;
                    }
                    $regular = (float) $item->get_regular_price();
                    if ($regular <= 0) {
                        continue;
                    }
                    foreach ($channels as $channel) {
                        $key = $channel . '|' . $productId . '|' . $variationId;
                        $journalRow = $journal[$key] ?? null;
                        if ($journalRow && in_array($journalRow->status, ['applied', 'skipped'], true)) {
                            if ($journalRow->status === 'applied') {
                                $applied++;
                            } else {
                                $skipped++;
                            }
                            continue;
                        }

                        if ($journalRow && $journalRow->status === 'pending') {
                            $histId = (int) $journalRow->id;
                            $new = (float) $journalRow->new_price;
                            $old = (float) $journalRow->old_price;
                            if ($channel === 'woocommerce') {
                                $fresh = $variationId ? wc_get_product($variationId) : wc_get_product($productId);
                                $currentSale = $fresh ? (string) $fresh->get_sale_price() : '';
                                $ownedByCampaign = $fresh && (int) $fresh->get_meta('_osh_campaign_id') === $campaignId;
                                $matchesOldSale = $old > 0
                                    ? abs((float) $currentSale - $old) <= 0.009
                                    : (trim($currentSale) === '' && !$ownedByCampaign);
                                if ($fresh && $ownedByCampaign && abs((float) $currentSale - $new) <= 0.009) {
                                    $wpdb->update($historyTable, ['status' => 'applied'], ['id' => $histId], ['%s'], ['%d']);
                                    $applied++;
                                } elseif ($fresh && $matchesOldSale) {
                                    do_action('osh_campaign_apply_item', $campaignId, $productId, $variationId, $channel, $batchId);
                                    $fresh->set_sale_price((string) $new);
                                    if ($campaign->start_at) {
                                        $fresh->set_date_on_sale_from($campaign->start_at);
                                    }
                                    if ($campaign->end_at) {
                                        $fresh->set_date_on_sale_to($campaign->end_at);
                                    }
                                    $fresh->update_meta_data('_osh_campaign_id', (string) $campaignId);
                                    $fresh->update_meta_data('_osh_campaign_label', $campaign->show_label ? $campaign->name : '');
                                    $fresh->update_meta_data('_osh_campaign_strike', (string) (int) $campaign->show_strikethrough);
                                    $fresh->save();
                                    if ($variationId && empty($parentsDone[$productId])) {
                                        $parentsDone[$productId] = true;
                                        $parent = wc_get_product($productId);
                                        if ($parent) {
                                            $parent->update_meta_data('_osh_campaign_id', (string) $campaignId);
                                            $parent->update_meta_data('_osh_campaign_label', $campaign->show_label ? $campaign->name : '');
                                            $parent->update_meta_data('_osh_campaign_strike', (string) (int) $campaign->show_strikethrough);
                                            $parent->save();
                                        }
                                    }
                                    $wpdb->update($historyTable, ['status' => 'applied'], ['id' => $histId], ['%s'], ['%d']);
                                    $applied++;
                                } else {
                                    $wpdb->update($historyTable, ['status' => 'skipped'], ['id' => $histId], ['%s'], ['%d']);
                                    $skipped++;
                                }
                            } else {
                                $current = OSH_Plugin::channelPriceRow($productId, $channel, $variationId);
                                $currentPrice = $current ? (float) $current->price : 0.0;
                                $ownedByCampaign = $current && $current->owner_type === 'campaign' && (int) $current->owner_id === $campaignId;
                                $conflictReason = self::ownershipConflict($current, $campaignId, $ownershipPolicy);
                                if ($conflictReason !== '' && !$ownedByCampaign) {
                                    $ownershipSkips[$key] = $conflictReason;
                                    $wpdb->update($historyTable, ['status' => 'skipped'], ['id' => $histId], ['%s'], ['%d']);
                                    $skipped++;
                                } elseif ($current && $ownedByCampaign && abs($currentPrice - $new) <= 0.009) {
                                    $wpdb->update($historyTable, ['status' => 'applied'], ['id' => $histId], ['%s'], ['%d']);
                                    $applied++;
                                } elseif ($current && ($currentPrice <= 0 || abs($currentPrice - $old) <= 0.009)) {
                                    if ($current->owner_type !== '' && !($current->owner_type === 'campaign' && (int) $current->owner_id === $campaignId)) {
                                        $overrides[$current->owner_type . ':' . (int) $current->owner_id] = true;
                                    }
                                    do_action('osh_campaign_apply_item', $campaignId, $productId, $variationId, $channel, $batchId);
                                    $wpdb->replace($prices, [
                                        'product_id' => $productId,
                                        'variation_id' => $variationId,
                                        'channel_key' => $channel,
                                        'price' => $new,
                                        'rule_id' => $campaignId,
                                        'owner_type' => 'campaign',
                                        'owner_id' => $campaignId,
                                        'updated_at' => current_time('mysql')
                                    ]);
                                    $wpdb->update($historyTable, ['status' => 'applied'], ['id' => $histId], ['%s'], ['%d']);
                                    $applied++;
                                } else {
                                    $wpdb->update($historyTable, ['status' => 'skipped'], ['id' => $histId], ['%s'], ['%d']);
                                    $skipped++;
                                }
                            }
                            continue;
                        }

                        $old = 0.0;
                        $oldSale = '';
                        if ($channel === 'woocommerce') {
                            $base = $regular;
                            $oldSale = (string) $item->get_sale_price();
                            $ownerMeta = (int) $item->get_meta('_osh_campaign_id');
                            if ($oldSale !== '' && $ownerMeta !== $campaignId) {
                                $skipped++;
                                continue;
                            }
                            $new = self::price($base, $campaign->type, (float) $campaign->amount, (int) $campaign->round_to);
                            if ($new <= 0) {
                                continue;
                            }
                            $old = $oldSale !== '' ? (float) $oldSale : 0.0;
                            $wpdb->insert($historyTable, [
                                'batch_id' => $batchId,
                                'created_at' => current_time('mysql'),
                                'user_id' => get_current_user_id(),
                                'channel_key' => $channel,
                                'rule_id' => $campaignId,
                                'product_id' => $productId,
                                'variation_id' => $variationId,
                                'old_price' => $old,
                                'new_price' => $new,
                                'status' => 'pending'
                            ]);
                            $histId = (int) $wpdb->insert_id;
                            do_action('osh_campaign_apply_item', $campaignId, $productId, $variationId, $channel, $batchId);
                            $item->set_sale_price((string) $new);
                            if ($campaign->start_at) {
                                $item->set_date_on_sale_from($campaign->start_at);
                            }
                            if ($campaign->end_at) {
                                $item->set_date_on_sale_to($campaign->end_at);
                            }
                            $item->update_meta_data('_osh_campaign_id', (string) $campaignId);
                            $item->update_meta_data('_osh_campaign_label', $campaign->show_label ? $campaign->name : '');
                            $item->update_meta_data('_osh_campaign_strike', (string) (int) $campaign->show_strikethrough);
                            $item->save();
                            if ($variationId && empty($parentsDone[$productId])) {
                                $parentsDone[$productId] = true;
                                $parent = wc_get_product($productId);
                                if ($parent) {
                                    $parent->update_meta_data('_osh_campaign_id', (string) $campaignId);
                                    $parent->update_meta_data('_osh_campaign_label', $campaign->show_label ? $campaign->name : '');
                                    $parent->update_meta_data('_osh_campaign_strike', (string) (int) $campaign->show_strikethrough);
                                    $parent->save();
                                }
                            }
                            $wpdb->update($historyTable, ['status' => 'applied'], ['id' => $histId], ['%s'], ['%d']);
                            $journal[$key] = (object) ['id' => $histId, 'status' => 'applied', 'batch_id' => $batchId, 'channel_key' => $channel, 'product_id' => $productId, 'variation_id' => $variationId, 'old_price' => $old, 'new_price' => $new];
                            $applied++;
                            continue;
                        }

                        $currentRow = OSH_Plugin::channelPriceRow($productId, $channel, $variationId);
                        $base = $currentRow ? (float) $currentRow->price : 0.0;
                        if ($base <= 0) {
                            $skipped++;
                            continue; // a channel without an explicit price is not discounted from the Woo price
                        }
                        $conflictReason = self::ownershipConflict($currentRow, $campaignId, $ownershipPolicy);
                        if ($conflictReason !== '') {
                            $skipped++;
                            $ownershipSkips[$key] = $conflictReason;
                            continue;
                        }
                        $new = self::price($base, $campaign->type, (float) $campaign->amount, (int) $campaign->round_to);
                        if ($new <= 0) {
                            continue;
                        }
                        $old = $base;
                        if ($currentRow && $currentRow->owner_type !== '' && !($currentRow->owner_type === 'campaign' && (int) $currentRow->owner_id === $campaignId)) {
                            $overrides[$currentRow->owner_type . ':' . (int) $currentRow->owner_id] = true;
                        }
                        $wpdb->insert($historyTable, [
                            'batch_id' => $batchId,
                            'created_at' => current_time('mysql'),
                            'user_id' => get_current_user_id(),
                            'channel_key' => $channel,
                            'rule_id' => $campaignId,
                            'product_id' => $productId,
                            'variation_id' => $variationId,
                            'old_price' => $old,
                            'new_price' => $new,
                            'status' => 'pending'
                        ]);
                        $histId = (int) $wpdb->insert_id;
                        do_action('osh_campaign_apply_item', $campaignId, $productId, $variationId, $channel, $batchId);
                        $wpdb->replace($prices, [
                            'product_id' => $productId,
                            'variation_id' => $variationId,
                            'channel_key' => $channel,
                            'price' => $new,
                            'rule_id' => $campaignId,
                            'owner_type' => 'campaign',
                            'owner_id' => $campaignId,
                            'updated_at' => current_time('mysql')
                        ]);
                        $wpdb->update($historyTable, ['status' => 'applied'], ['id' => $histId], ['%s'], ['%d']);
                        $journal[$key] = (object) ['id' => $histId, 'status' => 'applied', 'batch_id' => $batchId, 'channel_key' => $channel, 'product_id' => $productId, 'variation_id' => $variationId, 'old_price' => $old, 'new_price' => $new];
                        $applied++;
                    }
                }
                if (!$page['more']) {
                    break;
                }
            } while (true);
        } catch (Throwable $error) {
            self::transition($campaignId, 'FAILED');
            $safe = mb_substr(sanitize_text_field($error->getMessage()), 0, 200);
            OSH_Plugin::audit('campaign_failed', 'campaign', $campaignId, ['phase' => 'apply', 'error' => $safe, 'resumable' => true]);
            return ['ok' => false, 'error' => __('اعمال کمپین نیمه‌کاره متوقف شد و قابل ازسرگیری است: ', 'omniseller-hub') . $safe, 'resumable' => true, 'failed' => true];
        }

        if (!self::transition($campaignId, 'ACTIVE')) {
            self::transition($campaignId, 'FAILED');
            OSH_Plugin::audit('campaign_failed', 'campaign', $campaignId, ['phase' => 'apply', 'error' => 'invalid_transition_to_active']);
            return ['ok' => false, 'error' => __('ثبت وضعیت فعال کمپین ناموفق بود.', 'omniseller-hub'), 'failed' => true];
        }
        $details = ['batch' => $batchId, 'applied' => $applied, 'skipped' => $skipped, 'ownership_policy' => $ownershipPolicy];
        if ($overrides) {
            $details['owner_overrides'] = array_values(array_unique(array_map('strval', array_keys($overrides))));
        }
        if ($ownershipSkips) {
            $details['ownership_skips'] = array_slice($ownershipSkips, 0, 50, true);
        }
        OSH_Plugin::audit('campaign_applied', 'campaign', $campaignId, $details);
        OSH_Plugin::queueCampaignChannelSync($campaignId);
        return ['ok' => true, 'batch' => $batchId, 'applied' => $applied, 'skipped' => $skipped];
    }

    /**
     * Ends or cancels a campaign using explicit ownership state.
     * Serialized with apply/end; applied/pending entries are journaled as ending
     * while processed so a retry can finish interrupted restoration safely.
     * WooCommerce sale prices are restored only when unchanged; channel prices
     * owned by the campaign are recalculated from active rules when available,
     * otherwise restored to the pre-campaign price without guessing from stale
     * history ownership.
     */
    public static function end(int $campaignId, string $status = 'COMPLETED'): array
    {
        $lock = self::acquireLock('campaign_engine');
        if ($lock === '') {
            return ['ok' => false, 'error' => __('عملیات کمپین در حال اجراست؛ کمی بعد دوباره تلاش کن.', 'omniseller-hub'), 'busy' => true];
        }
        try {
            $result = self::endLocked($campaignId, $status);
            if (!empty($result['ok']) && class_exists('OSH_Campaign_Announcements')) {
                // Announcement end policy is independent: a failure here never
                // reverts the campaign prices/status already finalized above.
                try {
                    OSH_Campaign_Announcements::onCampaignEnd($campaignId);
                } catch (Throwable $announcementError) {
                    OSH_Plugin::audit('campaign_announcement_end_failed', 'campaign', $campaignId, ['error' => mb_substr(sanitize_text_field($announcementError->getMessage()), 0, 200)]);
                }
            }
            return $result;
        } catch (Throwable $error) {
            $safe = mb_substr(sanitize_text_field($error->getMessage()), 0, 200);
            OSH_Plugin::audit('campaign_failed', 'campaign', $campaignId, ['phase' => 'end', 'error' => $safe, 'resumable' => true]);
            return ['ok' => false, 'error' => __('پایان کمپین نیمه‌کاره متوقف شد و قابل ازسرگیری است: ', 'omniseller-hub') . $safe, 'resumable' => true];
        } finally {
            self::releaseLock($lock);
        }
    }

    /** Compares a stored sale price with an expected value without string-format assumptions. */
    private static function saleMatchesExpected(string $currentSale, float $expected): bool
    {
        if ($expected > 0) {
            return abs((float) $currentSale - $expected) <= 0.009;
        }
        return trim($currentSale) === '' || abs((float) $currentSale) <= 0.009;
    }

    private static function clearCampaignBadge(int $itemId, int $campaignId): void
    {
        if ($itemId <= 0) {
            return;
        }
        $item = wc_get_product($itemId);
        if ($item && (int) $item->get_meta('_osh_campaign_id') === $campaignId) {
            $item->delete_meta_data('_osh_campaign_id');
            $item->delete_meta_data('_osh_campaign_label');
            $item->delete_meta_data('_osh_campaign_strike');
            $item->save();
        }
    }

    private static function endLocked(int $campaignId, string $status = 'COMPLETED'): array
    {
        global $wpdb;
        $status = self::normalizeStatus($status) === 'CANCELLED' ? 'CANCELLED' : 'COMPLETED';
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $campaignId));
        if (!$campaign) {
            return ['ok' => false, 'error' => __('کمپین پیدا نشد', 'omniseller-hub')];
        }
        self::flushTargetCache();
        $history = OSH_Plugin::table('price_history');
        $prices = OSH_Plugin::table('channel_prices');
        $cmpLike = $wpdb->esc_like('cmp_') . '%';
        $openRows = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$history} WHERE rule_id = %d AND batch_id LIKE %s AND status IN ('applied','pending','ending')",
            $campaignId,
            $cmpLike
        ));
        $ownedCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$prices} WHERE owner_type = 'campaign' AND owner_id = %d",
            $campaignId
        ));
        if ($openRows === 0 && $ownedCount === 0 && in_array(self::normalizeStatus($campaign->status), ['COMPLETED', 'CANCELLED'], true)) {
            return ['ok' => true, 'restored' => 0, 'skipped' => 0, 'recalculated' => 0, 'already_ended' => true];
        }
        if (!self::canTransition($campaign->status, $status)) {
            return ['ok' => false, 'error' => __('وضعیت کمپین اجازه این تغییر را نمی‌دهد.', 'omniseller-hub')];
        }
        $restored = 0;
        $skipped = 0;
        $recalculated = 0;
        $pageSize = max(1, min(500, (int) apply_filters('osh_campaign_end_page_size', 200)));

        // 1. WooCommerce sale prices come from their applied/pending history rows.
        $cursor = 0;
        do {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$history} WHERE rule_id = %d AND batch_id LIKE %s AND channel_key = 'woocommerce' AND status IN ('applied','pending','ending') AND id > %d ORDER BY id ASC LIMIT %d",
                $campaignId,
                $cmpLike,
                $cursor,
                $pageSize
            )) ?: [];
            foreach ($rows as $row) {
                $cursor = max($cursor, (int) $row->id);
                $wpdb->update($history, ['status' => 'ending'], ['id' => (int) $row->id], ['%s'], ['%d']);
                $item = (int) $row->variation_id ? wc_get_product((int) $row->variation_id) : wc_get_product((int) $row->product_id);
                if (!$item) {
                    $wpdb->update($history, ['status' => 'skipped'], ['id' => (int) $row->id], ['%s'], ['%d']);
                    $skipped++;
                    continue;
                }
                $currentSale = (string) $item->get_sale_price();
                $oldPrice = (float) $row->old_price;
                $restoredSale = $oldPrice > 0 ? (string) $oldPrice : '';
                if (abs((float) $currentSale - (float) $row->new_price) <= 0.009) {
                    do_action('osh_campaign_end_item', $campaignId, (int) $row->product_id, (int) $row->variation_id, 'woocommerce');
                    $item->set_sale_price($restoredSale);
                    $item->delete_meta_data('_osh_campaign_id');
                    $item->delete_meta_data('_osh_campaign_label');
                    $item->delete_meta_data('_osh_campaign_strike');
                    $item->set_date_on_sale_from('');
                    $item->set_date_on_sale_to('');
                    $item->save();
                    $wpdb->update($history, ['status' => 'undone'], ['id' => (int) $row->id], ['%s'], ['%d']);
                    $restored++;
                } elseif (self::saleMatchesExpected($currentSale, $oldPrice)) {
                    if ($row->status === 'pending') {
                        $wpdb->update($history, ['status' => 'skipped'], ['id' => (int) $row->id], ['%s'], ['%d']);
                        $skipped++;
                        self::clearCampaignBadge((int) $row->product_id, $campaignId);
                        if ((int) $row->variation_id) {
                            self::clearCampaignBadge((int) $row->variation_id, $campaignId);
                        }
                        continue;
                    }
                    // Already restored by an interrupted end; finish the journal entry.
                    if ((int) $item->get_meta('_osh_campaign_id') === $campaignId) {
                        $item->delete_meta_data('_osh_campaign_id');
                        $item->delete_meta_data('_osh_campaign_label');
                        $item->delete_meta_data('_osh_campaign_strike');
                        $item->save();
                    }
                    $wpdb->update($history, ['status' => 'undone'], ['id' => (int) $row->id], ['%s'], ['%d']);
                    $restored++;
                } else {
                    $wpdb->update($history, ['status' => 'skipped'], ['id' => (int) $row->id], ['%s'], ['%d']);
                    $skipped++;
                }
                self::clearCampaignBadge((int) $row->product_id, $campaignId);
                if ((int) $row->variation_id) {
                    self::clearCampaignBadge((int) $row->variation_id, $campaignId);
                }
            }
        } while (count($rows) === $pageSize);

        // 2. Channel prices explicitly owned by this campaign are the source of truth.
        $cursor = 0;
        do {
            $ownedRows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$prices} WHERE owner_type = 'campaign' AND owner_id = %d AND id > %d ORDER BY id ASC LIMIT %d",
                $campaignId,
                $cursor,
                $pageSize
            )) ?: [];
            foreach ($ownedRows as $row) {
                $cursor = max($cursor, (int) $row->id);
                $channel = (string) $row->channel_key;
                $productId = (int) $row->product_id;
                $variationId = (int) $row->variation_id;
                $hist = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM {$history} WHERE rule_id = %d AND batch_id LIKE %s AND channel_key = %s AND product_id = %d AND variation_id = %d AND status IN ('applied','ending','pending') ORDER BY id DESC LIMIT 1",
                    $campaignId,
                    $cmpLike,
                    $channel,
                    $productId,
                    $variationId
                ));
                if (!$hist) {
                    // Ownership without an applied history row cannot prove the current
                    // price is still the campaign's; release without overwriting it.
                    $wpdb->update(
                        $prices,
                        ['owner_type' => 'manual', 'owner_id' => 0, 'rule_id' => 0, 'updated_at' => current_time('mysql')],
                        ['id' => (int) $row->id]
                    );
                    $skipped++;
                    self::clearCampaignBadge($productId, $campaignId);
                    if ($variationId) {
                        self::clearCampaignBadge($variationId, $campaignId);
                    }
                    continue;
                }
                $wpdb->update($history, ['status' => 'ending'], ['id' => (int) $hist->id], ['%s'], ['%d']);
                $expected = (float) $hist->new_price;
                if (abs((float) $row->price - $expected) > 0.009) {
                    // A newer price exists; release campaign ownership without overwriting it.
                    $wpdb->update(
                        $prices,
                        ['owner_type' => 'manual', 'owner_id' => 0, 'rule_id' => 0, 'updated_at' => current_time('mysql')],
                        ['id' => (int) $row->id]
                    );
                    $wpdb->update($history, ['status' => 'skipped'], ['id' => (int) $hist->id], ['%s'], ['%d']);
                    $skipped++;
                    self::clearCampaignBadge($productId, $campaignId);
                    if ($variationId) {
                        self::clearCampaignBadge($variationId, $campaignId);
                    }
                    continue;
                }
                do_action('osh_campaign_end_item', $campaignId, $productId, $variationId, $channel);
                $recalc = OSH_Plugin::channelRulePrice($productId, $variationId, $channel);
                if ($recalc !== null) {
                    $wpdb->replace($prices, [
                        'product_id' => $productId,
                        'variation_id' => $variationId,
                        'channel_key' => $channel,
                        'price' => $recalc['price'],
                        'rule_id' => $recalc['rule_id'],
                        'owner_type' => 'rule',
                        'owner_id' => $recalc['rule_id'],
                        'updated_at' => current_time('mysql')
                    ]);
                    $recalculated++;
                } elseif ((float) $hist->old_price > 0) {
                    $wpdb->replace($prices, [
                        'product_id' => $productId,
                        'variation_id' => $variationId,
                        'channel_key' => $channel,
                        'price' => (float) $hist->old_price,
                        'rule_id' => 0,
                        'owner_type' => 'manual',
                        'owner_id' => 0,
                        'updated_at' => current_time('mysql')
                    ]);
                } else {
                    $wpdb->delete($prices, ['product_id' => $productId, 'variation_id' => $variationId, 'channel_key' => $channel]);
                }
                $wpdb->update($history, ['status' => 'undone'], ['id' => (int) $hist->id], ['%s'], ['%d']);
                $restored++;
                self::clearCampaignBadge($productId, $campaignId);
                if ($variationId) {
                    self::clearCampaignBadge($variationId, $campaignId);
                }
            }
        } while (count($ownedRows) === $pageSize);

        // 3. Any remaining journal row has no explicit ownership; never guess or overwrite.
        $remaining = $wpdb->query($wpdb->prepare(
            "UPDATE {$history} SET status = 'skipped' WHERE rule_id = %d AND batch_id LIKE %s AND channel_key <> 'woocommerce' AND status IN ('applied','pending','ending')",
            $campaignId,
            $cmpLike
        ));
        $skipped += max(0, (int) $remaining);

        if (!self::transition($campaignId, $status)) {
            return ['ok' => false, 'error' => __('ثبت وضعیت پایان کمپین ناموفق بود.', 'omniseller-hub')];
        }
        OSH_Plugin::audit('campaign_ended', 'campaign', $campaignId, ['status' => $status, 'restored' => $restored, 'skipped' => $skipped, 'recalculated' => $recalculated]);
        OSH_Plugin::queueCampaignChannelSync($campaignId);
        return ['ok' => true, 'restored' => $restored, 'skipped' => $skipped, 'recalculated' => $recalculated];
    }
}
