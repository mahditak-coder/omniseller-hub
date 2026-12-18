<?php

declare(strict_types=1);

namespace OSH\Tests\Unit;

use InvalidArgumentException;
use OSH_Pricing;
use PHPUnit\Framework\TestCase;

final class PricingTest extends TestCase
{
    public function testComputeModesRoundingAndBounds(): void
    {
        $this->assertSame(1_100_000.0, OSH_Pricing::compute(1_000_000, 'percent', 10, 1));
        $this->assertSame(900_000.0, OSH_Pricing::compute(1_000_000, 'percent', -10, 1));
        $this->assertSame(550_000.0, OSH_Pricing::compute(500_000, 'fixed', 50_000, 1));
        $this->assertSame(1_235_000.0, OSH_Pricing::compute(1_234_567, 'percent', 0, 1000));
        $this->assertSame(0.0, OSH_Pricing::compute(100_000, 'fixed', -900_000, 1));
        $this->assertSame(0.0, OSH_Pricing::compute(0, 'percent', 20, 1));
        $this->assertSame(1_500.0, OSH_Pricing::compute(1_500, 'fixed', 0, 0));
        $this->assertSame(750_000.0, OSH_Pricing::compute(1_000_000, 'set', 750_000, 1000));
        $this->assertSame(90_000.0, OSH_Pricing::compute(0, 'set', 90_000, 1000));
        $this->assertSame(800_000.0, OSH_Pricing::compute(1_000_000, 'set', 750_000, 1000, 800_000));
        $this->assertSame(50_000.0, OSH_Pricing::compute(100_000, 'fixed', -500_000, 1000, 50_000));
        $this->assertSame(1_500_000.0, OSH_Pricing::compute(1_000_000, 'percent', 100, 1000, 0, 1_500_000));
    }

    public function testInvalidModeThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        OSH_Pricing::compute(1_000_000, 'weird', 10, 1);
    }

    public function testPreviewSkipsFreeProducts(): void
    {
        $preview = OSH_Pricing::preview([
            ['name' => 'A', 'price' => 1_000_000],
            ['name' => 'B', 'price' => 0],
            ['name' => 'C', 'price' => 250_000],
        ], 'percent', 20, 1000);
        $this->assertCount(2, $preview);
        $this->assertSame(1_200_000.0, $preview[0]['new']);
    }

    public function testPriceValidationAndEffectivePrice(): void
    {
        $this->assertTrue(OSH_Pricing::validatePrices(100_000, null)['ok']);
        $this->assertFalse(OSH_Pricing::validatePrices(100_000, 120_000)['ok']);
        $this->assertFalse(OSH_Pricing::validatePrices(100_000, -1)['ok']);
        $this->assertFalse(OSH_Pricing::validatePrices(0, null)['ok']);
        $this->assertSame(80_000.0, OSH_Pricing::effectivePrice(100_000, 80_000));
        $this->assertSame(100_000.0, OSH_Pricing::effectivePrice(100_000, null));
        $this->assertSame(10.0, OSH_Pricing::deltaPercent(1_000_000, 1_100_000));
        $this->assertSame(0.0, OSH_Pricing::deltaPercent(0, 100));
    }

    public function testTargetAndPrecedence(): void
    {
        $this->assertSame(123_000.0, OSH_Pricing::target(123_456, 1000));
        $this->assertSame(50_000.0, OSH_Pricing::target(10_000, 1000, 50_000));
        $this->assertSame(500_000.0, OSH_Pricing::target(900_000, 1000, 0, 500_000));
        $this->assertSame(0.0, OSH_Pricing::target(0, 1000));
        $this->assertSame(['effective' => 90.0, 'source' => 'campaign', 'publishable' => true], OSH_Pricing::resolvePrice(100, 120, 90));
        $this->assertSame(['effective' => 120.0, 'source' => 'channel', 'publishable' => true], OSH_Pricing::resolvePrice(100, 120));
        $this->assertSame(['effective' => 100.0, 'source' => 'base', 'publishable' => true], OSH_Pricing::resolvePrice(100, null));
        $this->assertSame(['effective' => 0.0, 'source' => 'missing', 'publishable' => false], OSH_Pricing::resolvePrice(100, null, null, true));
        $this->assertSame(['effective' => 100.0, 'source' => 'base', 'publishable' => true], OSH_Pricing::resolvePrice(100, 0));
    }

    public function testBestRuleSpecificityPriorityAndTieBreak(): void
    {
        $rules = [
            ['id' => 1, 'product_id' => 0, 'category_id' => 0, 'priority' => 1000],
            ['id' => 2, 'product_id' => 0, 'category_id' => 7, 'priority' => 0],
            ['id' => 3, 'product_id' => 9, 'category_id' => 0, 'priority' => 0],
        ];
        $this->assertSame(2, OSH_Pricing::bestRule($rules));
        $this->assertSame(3, OSH_Pricing::ruleSpecificity(9, 0));
        $this->assertSame(2, OSH_Pricing::ruleSpecificity(0, 7));
        $this->assertSame(1, OSH_Pricing::ruleSpecificity(0, 0));

        $priority = [
            ['id' => 4, 'product_id' => 9, 'category_id' => 0, 'priority' => 5],
            ['id' => 5, 'product_id' => 9, 'category_id' => 0, 'priority' => 50],
        ];
        $this->assertSame(1, OSH_Pricing::bestRule($priority));

        $tie = [
            ['id' => 6, 'product_id' => 9, 'category_id' => 0, 'priority' => 5],
            ['id' => 8, 'product_id' => 9, 'category_id' => 0, 'priority' => 5],
        ];
        $this->assertSame(1, OSH_Pricing::bestRule($tie));
        $this->assertNull(OSH_Pricing::bestRule([]));
    }
}
