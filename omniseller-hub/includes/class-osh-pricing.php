<?php
/**
 * Pure pricing math, independent from WordPress so it can be unit-tested.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH') && !defined('OSH_TESTING')) {
    exit;
}

final class OSH_Pricing
{
    public const MODES = ['percent', 'fixed', 'set'];

    /**
     * Applies a percentage, fixed or direct price change and rounds to the
     * nearest step. Prices are Toman amounts; the result is never negative.
     */
    public static function compute(float $old, string $mode, float $amount, int $round = 1000, float $min = 0.0, ?float $max = null): float
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException(esc_html__('نوع تغییر قیمت نامعتبر است', 'omniseller-hub'));
        }
        if ($old <= 0 && $mode !== 'set') {
            return 0.0;
        }
        $round = max(1, $round);
        $value = match ($mode) {
            'fixed' => $old + $amount,
            'set' => $amount,
            default => $old * (1 + ($amount / 100)),
        };
        $value = max(0.0, $value);
        if ($max !== null) {
            $value = min($value, max($min, $max));
        }
        return round(max($min, $value) / $round) * $round;
    }

    /**
     * Regular/sale price validation. Returns [ok, error].
     *
     * @return array{ok: bool, error: string}
     */
    public static function validatePrices(?float $regular, ?float $sale): array
    {
        if ($regular === null || $regular <= 0) {
            return ['ok' => false, 'error' => __('قیمت عادی باید بزرگ‌تر از صفر باشد', 'omniseller-hub')];
        }
        if ($sale !== null && $sale < 0) {
            return ['ok' => false, 'error' => __('قیمت حراج نمی‌تواند منفی باشد', 'omniseller-hub')];
        }
        if ($sale !== null && $sale > $regular) {
            return ['ok' => false, 'error' => __('قیمت حراج نباید از قیمت عادی بیشتر باشد', 'omniseller-hub')];
        }
        return ['ok' => true, 'error' => ''];
    }

    public static function effectivePrice(?float $regular, ?float $sale): ?float
    {
        if ($regular === null) {
            return null;
        }
        return $sale !== null && $sale > 0 && $sale <= $regular ? $sale : $regular;
    }

    /** @return array<int, array{name: string, old: float, new: float}> */
    public static function preview(array $items, string $mode, float $amount, int $round = 1000): array
    {
        $rows = [];
        foreach ($items as $item) {
            $old = (float) ($item['price'] ?? 0);
            if ($old <= 0) {
                continue;
            }
            $rows[] = ['name' => (string) ($item['name'] ?? ''), 'old' => $old, 'new' => self::compute($old, $mode, $amount, $round)];
        }
        return $rows;
    }

    /** Difference in percent between two prices, for reports. */
    public static function deltaPercent(float $old, float $new): float
    {
        if ($old <= 0) {
            return 0.0;
        }
        return round((($new - $old) / $old) * 100, 2);
    }

    /** Direct target price with rounding and optional bounds. */
    public static function target(float $price, int $round = 1000, float $min = 0, ?float $max = null): float
    {
        if ($price <= 0) {
            return 0.0;
        }
        $round = max(1, $round);
        $value = max($min, $price);
        if ($max !== null) {
            $value = min($value, max($min, $max));
        }
        return round($value / $round) * $round;
    }

    /**
     * Layered price resolution: campaign > explicit channel price > site
     * effective price > base. Passing $site (the store's effective price, i.e.
     * sale price when valid) keeps the default "follow the site price" rule
     * explicit. With $requireChannel, neither site nor base price is used, so a
     * missing explicit channel price blocks publication.
     *
     * @return array{effective: float, source: string, publishable: bool}
     */
    public static function resolvePrice(float $base, ?float $channel, ?float $campaign = null, bool $requireChannel = false, ?float $site = null): array
    {
        if ($campaign !== null && $campaign > 0) {
            return ['effective' => $campaign, 'source' => 'campaign', 'publishable' => true];
        }
        if ($channel !== null && $channel > 0) {
            return ['effective' => $channel, 'source' => 'channel', 'publishable' => true];
        }
        if (!$requireChannel && $site !== null && $site > 0) {
            return ['effective' => $site, 'source' => 'site', 'publishable' => true];
        }
        if (!$requireChannel && $base > 0) {
            return ['effective' => $base, 'source' => 'base', 'publishable' => true];
        }
        return ['effective' => 0.0, 'source' => 'missing', 'publishable' => false];
    }

    /** Human label for a price source (UI and templates). */
    public static function sourceLabel(string $source): string
    {
        return match ($source) {
            'campaign' => esc_html__('قیمت کمپین', 'omniseller-hub'),
            'channel' => esc_html__('قیمت اختصاصی کانال', 'omniseller-hub'),
            'rule' => esc_html__('قیمت قاعده کانال', 'omniseller-hub'),
            'site' => esc_html__('قیمت مؤثر سایت (پیش‌فرض)', 'omniseller-hub'),
            'base' => esc_html__('قیمت پایه سایت', 'omniseller-hub'),
            default => esc_html__('بدون قیمت معتبر', 'omniseller-hub'),
        };
    }

    /** Product rules beat category rules, which beat general rules. */
    public static function ruleSpecificity(int $productId, int $categoryId): int
    {
        return $productId > 0 ? 3 : ($categoryId > 0 ? 2 : 1);
    }

    /**
     * Index of the winning channel rule: specificity first, then priority,
     * then the newest id. Priority can never outrank specificity.
     */
    public static function bestRule(array $rules): ?int
    {
        $best = null;
        $bestRank = null;
        foreach ($rules as $index => $rule) {
            $rank = [
                self::ruleSpecificity((int) ($rule['product_id'] ?? 0), (int) ($rule['category_id'] ?? 0)),
                (int) ($rule['priority'] ?? 0),
                (int) ($rule['id'] ?? 0),
            ];
            if ($bestRank === null
                || $rank[0] > $bestRank[0]
                || ($rank[0] === $bestRank[0] && $rank[1] > $bestRank[1])
                || ($rank[0] === $bestRank[0] && $rank[1] === $bestRank[1] && $rank[2] > $bestRank[2])) {
                $best = $index;
                $bestRank = $rank;
            }
        }
        return $best;
    }
}
