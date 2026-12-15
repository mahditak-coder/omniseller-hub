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
            throw new InvalidArgumentException('نوع تغییر قیمت نامعتبر است');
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

    /** Toman value of one unit for each supported currency (IRR is 1/10 Toman). */
    public const DEFAULT_RATES = ['IRT' => 1.0, 'IRR' => 0.1, 'USD' => 60000.0, 'EUR' => 65000.0, 'AED' => 16000.0];

    public static function convert(float $amount, string $from, string $to, array $rates = self::DEFAULT_RATES): float
    {
        $from = strtoupper($from);
        $to = strtoupper($to);
        if (!isset($rates[$from], $rates[$to]) || $rates[$from] <= 0 || $rates[$to] <= 0) {
            throw new InvalidArgumentException('ارز یا نرخ تبدیل نامعتبر است');
        }
        return round(($amount * $rates[$from]) / $rates[$to], 2);
    }

    /**
     * Regular/sale price validation. Returns [ok, error].
     *
     * @return array{ok: bool, error: string}
     */
    public static function validatePrices(?float $regular, ?float $sale): array
    {
        if ($regular === null || $regular <= 0) {
            return ['ok' => false, 'error' => 'قیمت عادی باید بزرگ‌تر از صفر باشد'];
        }
        if ($sale !== null && $sale < 0) {
            return ['ok' => false, 'error' => 'قیمت حراج نمی‌تواند منفی باشد'];
        }
        if ($sale !== null && $sale > $regular) {
            return ['ok' => false, 'error' => 'قیمت حراج نباید از قیمت عادی بیشتر باشد'];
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

    /** ((new - old) / old) * 100, rounded to 2 decimals. */
    public static function marketChange(float $old, float $new): float
    {
        if ($old <= 0) {
            return 0.0;
        }
        return round((($new - $old) / $old) * 100, 2);
    }

    /** Suggested product price from market change and dependency share (0..100). */
    public static function suggestPrice(float $base, float $marketChangePercent, float $dependencyPercent = 100): float
    {
        if ($base <= 0) {
            return 0.0;
        }
        $share = max(0.0, min(100.0, $dependencyPercent));
        return round(max(0.0, $base * (1 + ($marketChangePercent * $share / 100) / 100)), 2);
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
     * Layered price resolution: campaign > channel > base.
     * With $requireChannel, the base price is never used as a publishable
     * channel price (a missing channel price must not silently fall back).
     *
     * @return array{effective: float, source: string, publishable: bool}
     */
    public static function resolvePrice(float $base, ?float $channel, ?float $campaign = null, bool $requireChannel = false): array
    {
        if ($campaign !== null && $campaign > 0) {
            return ['effective' => $campaign, 'source' => 'campaign', 'publishable' => true];
        }
        if ($channel !== null && $channel > 0) {
            return ['effective' => $channel, 'source' => 'channel', 'publishable' => true];
        }
        if (!$requireChannel && $base > 0) {
            return ['effective' => $base, 'source' => 'base', 'publishable' => true];
        }
        return ['effective' => 0.0, 'source' => 'missing', 'publishable' => false];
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
