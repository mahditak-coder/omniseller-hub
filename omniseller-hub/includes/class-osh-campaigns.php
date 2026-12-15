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
    public const TYPES = ['percent', 'fixed', 'set'];
    public const STATUSES = ['draft', 'scheduled', 'running', 'blocked', 'ended', 'cancelled'];

    /** @var array<string, array<string, array{0:int,1:int}>> */
    private static array $targetCache = [];

    public static function flushTargetCache(): void
    {
        self::$targetCache = [];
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
            $errors[] = 'نام کمپین لازم است';
        }
        $start = strtotime((string) ($data['start_at'] ?? ''));
        $end = strtotime((string) ($data['end_at'] ?? ''));
        if (!$start || !$end) {
            $errors[] = 'تاریخ شروع و پایان معتبر لازم است';
        } elseif ($end <= $start) {
            $errors[] = 'پایان کمپین باید بعد از شروع باشد';
        }
        if (!in_array($data['type'] ?? '', self::TYPES, true)) {
            $errors[] = 'نوع تخفیف نامعتبر است';
        }
        $amount = (float) ($data['amount'] ?? 0);
        if ($amount <= 0) {
            $errors[] = 'مقدار تخفیف باید مثبت باشد';
        }
        if (($data['type'] ?? '') === 'percent' && $amount > 95) {
            $errors[] = 'تخفیف درصدی بیش از ۹۵٪ مجاز نیست';
        }
        if (empty($data['channels'])) {
            $errors[] = 'حداقل یک کانال انتخاب کن';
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
    public static function targetKeys(object $campaign): array
    {
        $cacheKey = (int) $campaign->id . '|' . md5((string) $campaign->category_id . '|' . (string) ($campaign->updated_at ?? ''));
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
        $args = ['limit' => -1, 'return' => 'ids', 'status' => 'publish'];
        if ((int) $campaign->category_id) {
            $term = get_term((int) $campaign->category_id, 'product_cat');
            if (!$term || is_wp_error($term)) {
                return self::$targetCache[$cacheKey] = [];
            }
            $args['category'] = [$term->slug];
        }
        if ($productIds) {
            $args['include'] = array_map('intval', $productIds);
        } elseif (!(int) $campaign->category_id) {
            return self::$targetCache[$cacheKey] = [];
        }
        $keys = [];
        foreach (wc_get_products($args) as $productId) {
            $productId = (int) $productId;
            if (!empty($specific[$productId])) {
                foreach ($specific[$productId] as $variationId) {
                    $keys[$productId . ':' . $variationId] = [$productId, $variationId];
                }
                continue;
            }
            $keys[$productId . ':0'] = [$productId, 0];
            $product = wc_get_product($productId);
            if ($product && $product->is_type('variable')) {
                foreach ($product->get_children() as $variationId) {
                    $keys[$productId . ':' . (int) $variationId] = [$productId, (int) $variationId];
                }
            }
        }
        return self::$targetCache[$cacheKey] = $keys;
    }

    /** Expands a campaign into concrete [item, product_id, variation_id, label] targets. */
    public static function targets(object $campaign): array
    {
        $targets = [];
        foreach (self::targetKeys($campaign) as [$productId, $variationId]) {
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

    /** @return array<int, array{label: string, variation: int, channel: string, base: float, new: float, old_sale: string, skip: string}> */
    public static function preview(object $campaign, int $limit = 40): array
    {
        $rows = [];
        $channels = self::channels($campaign);
        foreach (self::targets($campaign) as [$item, $productId, $variationId, $label]) {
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
                    if ($oldSale !== '' && !$item->get_meta('_osh_campaign_id')) {
                        $skip = 'محصول از قبل قیمت حراج دارد';
                    }
                } else {
                    $existing = self::channelPrice($productId, $channel, $variationId);
                    if ($existing === null || $existing <= 0) {
                        continue; // never fall back to the WooCommerce price for a channel
                    }
                    $base = $existing;
                    $oldSale = (string) $existing;
                }
                $new = self::price($base, $campaign->type, (float) $campaign->amount, (int) $campaign->round_to);
                if ($new <= 0) {
                    continue;
                }
                $rows[] = ['label' => $label, 'variation' => $variationId, 'channel' => $channel, 'base' => $base, 'new' => $new, 'old_sale' => $oldSale, 'skip' => $skip];
                if (count($rows) >= $limit) {
                    return $rows;
                }
            }
        }
        return $rows;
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
            $campaigns = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . " WHERE id <> %d AND status IN ('running','scheduled')", (int) $campaign->id));
        }
        $mine = self::targetKeys($campaign);
        if (!$mine) {
            return [];
        }
        $out = [];
        foreach ($campaigns as $other) {
            if ((int) $other->id === (int) $campaign->id
                || !in_array($other->status, ['running', 'scheduled'], true)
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
        return sprintf('با کمپین «%s» (#%d) در %d مورد تداخل دارد', $first['name'], $first['id'], $first['items']);
    }

    /** Pairwise conflict map for the campaign table. */
    public static function conflictMap(array $campaigns): array
    {
        $map = [];
        $active = array_values(array_filter($campaigns, static fn ($campaign) => in_array($campaign->status, ['running', 'scheduled'], true)));
        for ($i = 0; $i < count($active); $i++) {
            for ($j = $i + 1; $j < count($active); $j++) {
                $a = $active[$i];
                $b = $active[$j];
                if (!self::overlaps($a, $b)) {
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

    /** Applies the campaign to WooCommerce (sale price) and to channel prices. */
    public static function apply(int $campaignId): array
    {
        global $wpdb;
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $campaignId));
        if (!$campaign) {
            return ['ok' => false, 'error' => 'کمپین پیدا نشد'];
        }
        self::flushTargetCache();
        $conflict = self::conflict($campaign);
        if ($conflict) {
            return ['ok' => false, 'error' => $conflict, 'conflict' => true];
        }
        $channels = self::channels($campaign);
        $batchId = 'cmp_' . $campaignId . '_' . gmdate('YmdHis');
        $history = OSH_Plugin::table('price_history');
        $prices = OSH_Plugin::table('channel_prices');
        $applied = 0;
        $skipped = 0;
        $parentsDone = [];
        foreach (self::targets($campaign) as [$item, $productId, $variationId, $label]) {
            $regular = (float) $item->get_regular_price();
            if ($regular <= 0) {
                continue;
            }
            foreach ($channels as $channel) {
                $old = 0.0;
                $oldSale = '';
                $base = $channel === 'woocommerce' ? $regular : (self::channelPrice($productId, $channel, $variationId) ?? 0.0);
                if ($base <= 0) {
                    $skipped++;
                    continue; // a channel without an explicit price is not discounted from the Woo price
                }
                $new = self::price($base, $campaign->type, (float) $campaign->amount, (int) $campaign->round_to);
                if ($new <= 0) {
                    continue;
                }
                if ($channel === 'woocommerce') {
                    $oldSale = (string) $item->get_sale_price();
                    if ($oldSale !== '' && !$item->get_meta('_osh_campaign_id')) {
                        $skipped++;
                        continue;
                    }
                    $item->set_sale_price((string) $new);
                    if ($campaign->start_at) {
                        $item->set_date_on_sale_from($campaign->start_at);
                    }
                    if ($campaign->end_at) {
                        $item->set_date_on_sale_to($campaign->end_at);
                    }
                    $item->update_meta_data('_osh_campaign_id', $campaignId);
                    $item->update_meta_data('_osh_campaign_label', $campaign->show_label ? $campaign->name : '');
                    $item->update_meta_data('_osh_campaign_strike', (int) $campaign->show_strikethrough);
                    $item->save();
                    if ($variationId && empty($parentsDone[$productId])) {
                        $parentsDone[$productId] = true;
                        $parent = wc_get_product($productId);
                        if ($parent) {
                            $parent->update_meta_data('_osh_campaign_id', $campaignId);
                            $parent->update_meta_data('_osh_campaign_label', $campaign->show_label ? $campaign->name : '');
                            $parent->update_meta_data('_osh_campaign_strike', (int) $campaign->show_strikethrough);
                            $parent->save();
                        }
                    }
                } else {
                    $old = self::channelPrice($productId, $channel, $variationId) ?? 0.0;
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
                }
                $wpdb->insert($history, [
                    'batch_id' => $batchId,
                    'created_at' => current_time('mysql'),
                    'user_id' => get_current_user_id(),
                    'channel_key' => $channel,
                    'rule_id' => $campaignId,
                    'product_id' => $productId,
                    'variation_id' => $variationId,
                    'old_price' => $channel === 'woocommerce' ? (float) ($oldSale ?? 0) : (float) $old,
                    'new_price' => $new,
                    'status' => 'applied'
                ]);
                $applied++;
            }
        }
        $wpdb->update(OSH_Plugin::table('campaigns'), ['status' => 'running', 'updated_at' => current_time('mysql')], ['id' => $campaignId]);
        OSH_Plugin::audit('campaign_applied', 'campaign', $campaignId, ['batch' => $batchId, 'applied' => $applied, 'skipped' => $skipped]);
        return ['ok' => true, 'batch' => $batchId, 'applied' => $applied, 'skipped' => $skipped];
    }

    /**
     * Ends or cancels a campaign using explicit ownership state.
     * WooCommerce sale prices are restored only when unchanged; channel prices
     * owned by the campaign are recalculated from active rules when available,
     * otherwise restored to the pre-campaign price without guessing from stale
     * history ownership.
     */
    public static function end(int $campaignId, string $status = 'ended'): array
    {
        global $wpdb;
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('campaigns') . ' WHERE id = %d', $campaignId));
        if (!$campaign) {
            return ['ok' => false, 'error' => 'کمپین پیدا نشد'];
        }
        self::flushTargetCache();
        $history = OSH_Plugin::table('price_history');
        $prices = OSH_Plugin::table('channel_prices');
        $cmpLike = $wpdb->esc_like('cmp_') . '%';
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$history} WHERE rule_id = %d AND batch_id LIKE %s AND status = 'applied' ORDER BY id DESC", $campaignId, $cmpLike));
        $processed = [];
        $restored = 0;
        $skipped = 0;
        $recalculated = 0;

        // 1. WooCommerce sale prices come from their applied history rows.
        foreach ($rows as $row) {
            if ($row->channel_key !== 'woocommerce') {
                continue;
            }
            $processed[(int) $row->id] = true;
            $item = (int) $row->variation_id ? wc_get_product((int) $row->variation_id) : wc_get_product((int) $row->product_id);
            if (!$item || abs((float) $item->get_sale_price() - (float) $row->new_price) > 0.009) {
                $wpdb->update($history, ['status' => 'skipped'], ['id' => (int) $row->id], ['%s'], ['%d']);
                $skipped++;
                continue;
            }
            $item->set_sale_price((float) $row->old_price > 0 ? (string) $row->old_price : '');
            $item->delete_meta_data('_osh_campaign_id');
            $item->delete_meta_data('_osh_campaign_label');
            $item->delete_meta_data('_osh_campaign_strike');
            $item->set_date_on_sale_from('');
            $item->set_date_on_sale_to('');
            $item->save();
            $wpdb->update($history, ['status' => 'undone'], ['id' => (int) $row->id], ['%s'], ['%d']);
            $restored++;
        }

        // 2. Channel prices explicitly owned by this campaign are the source of truth.
        $ownedRows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$prices} WHERE owner_type = 'campaign' AND owner_id = %d ORDER BY id", $campaignId));
        foreach ($ownedRows as $row) {
            $channel = (string) $row->channel_key;
            $productId = (int) $row->product_id;
            $variationId = (int) $row->variation_id;
            $hist = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$history} WHERE rule_id = %d AND batch_id LIKE %s AND channel_key = %s AND product_id = %d AND variation_id = %d AND status = 'applied' ORDER BY id DESC LIMIT 1",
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
                continue;
            }
            $expected = (float) $hist->new_price;
            if (abs((float) $row->price - $expected) > 0.009) {
                // A newer price exists; release campaign ownership without overwriting it.
                $wpdb->update(
                    $prices,
                    ['owner_type' => 'manual', 'owner_id' => 0, 'rule_id' => 0, 'updated_at' => current_time('mysql')],
                    ['id' => (int) $row->id]
                );
                $processed[(int) $hist->id] = true;
                $wpdb->update($history, ['status' => 'skipped'], ['id' => (int) $hist->id], ['%s'], ['%d']);
                $skipped++;
                continue;
            }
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
            } elseif ($hist && (float) $hist->old_price > 0) {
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
            if ($hist) {
                $processed[(int) $hist->id] = true;
                $wpdb->update($history, ['status' => 'undone'], ['id' => (int) $hist->id], ['%s'], ['%d']);
            }
            $restored++;
        }

        // 3. Any remaining applied history row has no explicit ownership; never guess or overwrite.
        foreach ($rows as $row) {
            if (isset($processed[(int) $row->id])) {
                continue;
            }
            $wpdb->update($history, ['status' => 'skipped'], ['id' => (int) $row->id], ['%s'], ['%d']);
            $processed[(int) $row->id] = true;
            $skipped++;
        }

        // never leave a stale campaign badge on a product
        $touched = [];
        foreach ($rows as $row) {
            $touched[(int) $row->product_id] = true;
            if ((int) $row->variation_id) {
                $touched[(int) $row->variation_id] = true;
            }
        }
        foreach ($ownedRows as $row) {
            $touched[(int) $row->product_id] = true;
            if ((int) $row->variation_id) {
                $touched[(int) $row->variation_id] = true;
            }
        }
        foreach (array_keys($touched) as $itemId) {
            $item = wc_get_product($itemId);
            if ($item && (int) $item->get_meta('_osh_campaign_id') === $campaignId) {
                $item->delete_meta_data('_osh_campaign_id');
                $item->delete_meta_data('_osh_campaign_label');
                $item->delete_meta_data('_osh_campaign_strike');
                $item->save();
            }
        }
        $wpdb->update(OSH_Plugin::table('campaigns'), ['status' => $status, 'updated_at' => current_time('mysql')], ['id' => $campaignId]);
        OSH_Plugin::audit('campaign_ended', 'campaign', $campaignId, ['status' => $status, 'restored' => $restored, 'skipped' => $skipped, 'recalculated' => $recalculated]);
        return ['ok' => true, 'restored' => $restored, 'skipped' => $skipped, 'recalculated' => $recalculated];
    }
}
