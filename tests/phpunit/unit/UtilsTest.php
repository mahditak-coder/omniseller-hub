<?php

declare(strict_types=1);

namespace OSH\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use OSH_Utils;
use PHPUnit\Framework\TestCase;

final class UtilsTest extends TestCase
{
    public function testGregorianToJalali(): void
    {
        $this->assertSame([1403, 1, 1], OSH_Utils::toJalali(2024, 3, 20));
        $this->assertSame([1404, 1, 1], OSH_Utils::toJalali(2025, 3, 21));
        $this->assertSame([1405, 9, 22], OSH_Utils::toJalali(2026, 12, 13));
        $this->assertSame([1402, 12, 10], OSH_Utils::toJalali(2024, 2, 29));
    }

    public function testJdateFormatsAndInvalidInput(): void
    {
        $this->assertSame('۲۲ آذر ۱۴۰۵ · ۰۶:۰۰', OSH_Utils::jdate('2026-12-13 06:00:00'));
        $this->assertSame('۲۲ آذر ۱۴۰۵', OSH_Utils::jdate('2026-12-13 06:00:00', false));
        $this->assertSame('—', OSH_Utils::jdate(''));
        $this->assertSame('—', OSH_Utils::jdate('not-a-date'));

        $previousTz = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $this->assertSame('۱ فروردین ۱۴۰۵ · ۱۰:۰۰', OSH_Utils::jdate('2026-03-21 10:00:00', true, new DateTimeZone('Asia/Tehran')));
            $this->assertSame('۱ فروردین ۱۴۰۵ · ۱۰:۰۰', OSH_Utils::jdate('2026-03-21 10:00:00'));
        } finally {
            date_default_timezone_set($previousTz);
        }
    }

    public function testFaDigitsAndTimestamps(): void
    {
        $this->assertSame('۱۴۰۵', OSH_Utils::faDigits('1405'));
        $tehran = new DateTimeZone('Asia/Tehran');
        $expected = (new DateTimeImmutable('2026-12-15 10:00:00', $tehran))->getTimestamp();
        $this->assertSame($expected, OSH_Utils::toTimestamp('2026-12-15 10:00:00', $tehran));
        $utc = OSH_Utils::toTimestamp('2026-12-15 10:00:00', new DateTimeZone('UTC'));
        $this->assertNotNull($utc);
        $this->assertSame(-12600, OSH_Utils::toTimestamp('2026-12-15 10:00:00', $tehran) - $utc);
        $this->assertNull(OSH_Utils::toTimestamp('', $tehran));
        $this->assertNull(OSH_Utils::toTimestamp('not-a-date', $tehran));
        $this->assertNull(OSH_Utils::toTimestamp('0000-00-00 00:00:00', $tehran));
    }
}
