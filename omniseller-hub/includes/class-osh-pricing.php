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
    public const MODES = ['percent', 'fixed'];

    /**
     * Applies a percentage or fixed change and rounds to the nearest step.
     * Prices are Toman amounts; the result is never negative.
     */
    public static function compute(float $old, string $mode, float $amount, int $round = 1000): float
    {
        if ($old <= 0) {
            return 0.0;
        }
        $round = max(1, $round);
        $value = in_array($mode, self::MODES, true) && $mode === 'fixed'
            ? $old + $amount
            : $old * (1 + ($amount / 100));
        $value = max(0.0, $value);
        return round($value / $round) * $round;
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
}
