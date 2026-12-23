<?php

declare(strict_types=1);

namespace OSH\Tests\Unit;

use OSH_Campaign_Announcements;
use OSH_Pricing;
use OSH_Templates;
use OSH_Tracking;
use PHPUnit\Framework\TestCase;

/** Phases 2, 3 and 6: public links, effective price source and announcement splitting. */
final class CoordinatedPublishingTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 3) . '/omniseller-hub/includes/';
        require_once $root . 'class-osh-tracking.php';
        require_once $root . 'class-osh-campaign-announcements.php';
    }

    public function testPublicUrlRejectsLocalAndPrivateHosts(): void
    {
        $allowed = [
            'https://shop.example.com/product/1',
            'http://shop.example.com:8080/?p=1',
            'https://8.8.8.8/p',
            'https://sub.shop.co.uk/path',
        ];
        foreach ($allowed as $url) {
            $this->assertTrue(OSH_Tracking::isPublicUrl($url, false), $url);
        }
        $rejected = [
            '',
            'product/1',
            'ftp://shop.example.com/p',
            'http://localhost:8098/product/1',
            'http://127.0.0.1:8098/product/1',
            'http://[::1]:8098/product/1',
            'http://shop.local/p',
            'http://shop.test/p',
            'http://shop.invalid/p',
            'http://10.0.0.5/p',
            'http://192.168.1.10/p',
            'http://172.16.4.1/p',
            'http://127.1/',
            'http://0x7f.0.0.1/',
            'http://0177.0.0.1/',
            'http://127.000.000.001/',
            'http://intranet/p',
            'https://user:pass@shop.example.com/p',
            'https:///no-host',
        ];
        foreach ($rejected as $url) {
            $this->assertFalse(OSH_Tracking::isPublicUrl($url, false), $url === '' ? '(empty)' : $url);
        }
        $this->assertTrue(OSH_Tracking::isPublicUrl('http://127.0.0.1:8098/product/1', true));
        $this->assertTrue(OSH_Tracking::isPublicUrl('http://localhost/p', true));
    }

    public function testResolvePricePrefersCampaignThenChannelThenSiteThenBase(): void
    {
        $this->assertSame(['effective' => 70.0, 'source' => 'campaign', 'publishable' => true], OSH_Pricing::resolvePrice(100, 90, 70, true, 80));
        $this->assertSame(['effective' => 90.0, 'source' => 'channel', 'publishable' => true], OSH_Pricing::resolvePrice(100, 90, null, true, 80));
        $this->assertSame(['effective' => 80.0, 'source' => 'site', 'publishable' => true], OSH_Pricing::resolvePrice(100, null, null, false, 80));
        $this->assertSame(['effective' => 80.0, 'source' => 'site', 'publishable' => true], OSH_Pricing::resolvePrice(100, 0, null, false, 80));
        $this->assertFalse(OSH_Pricing::resolvePrice(100, 0, null, true, 80)['publishable']);
        $this->assertSame(['effective' => 100.0, 'source' => 'base', 'publishable' => true], OSH_Pricing::resolvePrice(100, null, null, false, null));
        $this->assertSame(['effective' => 100.0, 'source' => 'base', 'publishable' => true], OSH_Pricing::resolvePrice(100, null, null, false, 0));
        $this->assertFalse(OSH_Pricing::resolvePrice(100, null, null, true, 80)['publishable']);

        $this->assertSame('قیمت مؤثر سایت (پیش‌فرض)', OSH_Pricing::sourceLabel('site'));
        $this->assertSame('قیمت اختصاصی کانال', OSH_Pricing::sourceLabel('channel'));
        $this->assertSame('قیمت کمپین', OSH_Pricing::sourceLabel('campaign'));
        $this->assertSame('بدون قیمت معتبر', OSH_Pricing::sourceLabel('missing'));
    }

    public function testSplitMessageNumbersEveryChunkAndStaysUnderApiLimit(): void
    {
        $lines = [];
        for ($i = 1; $i <= 120; $i++) {
            $lines[] = 'محصول شماره ' . $i . ' — قیمت قبل: ۱٬۰۰۰٬۰۰۰ تومان · قیمت بعد: ۹۰۰٬۰۰۰ تومان (۱۰٪) ' . str_repeat('x', 80);
        }
        $name = str_repeat('نام بسیار طولانی کمپین ', 12);
        $chunks = OSH_Campaign_Announcements::splitMessage($name, $lines);
        $this->assertGreaterThan(1, count($chunks));
        $total = count($chunks);
        $this->assertStringNotContainsString($name, $chunks[0]);
        foreach ($chunks as $index => $chunk) {
            $this->assertLessThanOrEqual(OSH_Templates::TEXT_LIMIT, mb_strlen($chunk));
            $this->assertLessThanOrEqual(
                OSH_Templates::TEXT_LIMIT,
                mb_strlen($chunk) + 2 + mb_strlen('⏹ پایان کمپین'),
                'room must remain for the campaign-end notice on the same message'
            );
            $this->assertStringEndsWith('(' . ($index + 1) . '/' . $total . ')', $chunk);
            $this->assertStringContainsString('اطلاعیه کمپین', $chunk);
            $this->assertStringContainsString('…', explode("\n", $chunk)[0]);
        }
        $joined = implode("\n", $chunks);
        foreach ([1, 60, 120] as $n) {
            $this->assertStringContainsString('محصول شماره ' . $n . ' —', $joined);
        }
        $this->assertSame([], OSH_Campaign_Announcements::splitMessage('خالی', ['', '   ']));
    }

    public function testSplitMessageTruncatesOversizedSingleLine(): void
    {
        $line = str_repeat('ق', 5000);
        $chunks = OSH_Campaign_Announcements::splitMessage('کمپین', [$line]);
        $this->assertCount(1, $chunks);
        $this->assertLessThanOrEqual(OSH_Templates::TEXT_LIMIT, mb_strlen($chunks[0]));
        $this->assertStringContainsString('…', $chunks[0]);
        $this->assertStringEndsWith('(1/1)', $chunks[0]);
    }
}
