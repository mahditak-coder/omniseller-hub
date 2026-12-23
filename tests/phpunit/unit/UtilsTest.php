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

    public function testJalaliGregorianRoundTripAndMonthBoundaries(): void
    {
        $dates = [
            [1399, 12, 30],
            [1400, 1, 1],
            [1403, 12, 30],
            [1404, 1, 1],
            [1404, 12, 29],
            [1405, 1, 1],
            [1405, 6, 31],
            [1405, 7, 1],
            [1405, 11, 30],
            [1405, 12, 29],
            [1408, 12, 30],
        ];
        foreach ($dates as [$jy, $jm, $jd]) {
            $this->assertTrue(OSH_Utils::isValidJalali($jy, $jm, $jd), "{$jy}/{$jm}/{$jd} should be valid");
            [$gy, $gm, $gd] = OSH_Utils::toGregorian($jy, $jm, $jd);
            $this->assertSame([$jy, $jm, $jd], OSH_Utils::toJalali($gy, $gm, $gd), "round trip {$jy}/{$jm}/{$jd}");
        }
        $this->assertTrue(OSH_Utils::isJalaliLeap(1403));
        $this->assertFalse(OSH_Utils::isJalaliLeap(1404));
        $this->assertSame(29, OSH_Utils::jalaliMonthLength(1404, 12));
        $this->assertSame(30, OSH_Utils::jalaliMonthLength(1403, 12));
        $this->assertSame(30, OSH_Utils::jalaliMonthLength(1405, 7));
    }

    public function testJalaliStrictValidationAndTimezoneConversion(): void
    {
        $this->assertFalse(OSH_Utils::isValidJalali(1405, 13, 1));
        $this->assertFalse(OSH_Utils::isValidJalali(1405, 0, 1));
        $this->assertFalse(OSH_Utils::isValidJalali(1405, 1, 32));
        $this->assertFalse(OSH_Utils::isValidJalali(1404, 12, 30));
        $this->assertFalse(OSH_Utils::isValidJalali(1405, 7, 31));
        $this->assertNull(OSH_Utils::parseJalali('1405/13/01'));
        $this->assertSame([1405, 1, 1], OSH_Utils::parseJalali('۱۴۰۵/۰۱/۰۱'));
        $utc = new DateTimeZone('UTC');
        $this->assertSame('2026-03-21 00:00:00', OSH_Utils::jalaliToMysql(1405, 1, 1, 0, 0, $utc));
        $this->assertSame('2026-09-22 23:59:00', OSH_Utils::jalaliToMysql(1405, 6, 31, 23, 59, $utc));
        $this->assertNull(OSH_Utils::jalaliToMysql(1405, 13, 1, 0, 0, $utc));
        $this->assertNull(OSH_Utils::jalaliToMysql(1405, 1, 1, 24, 0, $utc));
        $this->assertNull(OSH_Utils::jalaliToMysql(1405, 1, 1, 0, 60, $utc));
        $this->assertSame('2026-12-13 06:05:00', OSH_Utils::localInputToMysql('2026-12-13T06:05', $utc));
        $this->assertNull(OSH_Utils::localInputToMysql('2026-02-30 10:00', $utc));
        $this->assertNull(OSH_Utils::localInputToMysql('not-a-date', $utc));

        // 2026-03-08 02:30 does not exist in America/New_York (spring forward).
        $ny = new DateTimeZone('America/New_York');
        [$jy, $jm, $jd] = OSH_Utils::toJalali(2026, 3, 8);
        $this->assertNull(OSH_Utils::jalaliToMysql($jy, $jm, $jd, 2, 30, $ny));
        $this->assertSame('2026-03-08 03:30:00', OSH_Utils::jalaliToMysql($jy, $jm, $jd, 3, 30, $ny));
        $this->assertNull(OSH_Utils::localInputToMysql('2026-03-08 02:30', $ny));
        $this->assertSame('2026-11-01 01:30:00', OSH_Utils::localInputToMysql('2026-11-01 01:30', $ny));
        $parts = OSH_Utils::mysqlToJalaliParts('2026-03-08 03:30:00');
        $this->assertSame(['jy' => $jy, 'jm' => $jm, 'jd' => $jd, 'hour' => 3, 'minute' => 30], $parts);
        $this->assertSame(sprintf('%04d/%02d/%02d', $jy, $jm, $jd), OSH_Utils::mysqlToJalaliDate('2026-03-08 03:30:00'));
        $this->assertNull(OSH_Utils::mysqlToJalaliParts('0000-00-00 00:00:00'));
    }

    public function testArabicDigitsManualJalaliInputAndSharedField(): void
    {
        $this->assertSame([1405, 10, 5], OSH_Utils::parseJalali('١٤٠٥/١٠/٠٥'));
        $this->assertSame([1405, 10, 5], OSH_Utils::parseJalali('1405.10.05'));
        $this->assertSame([1405, 10, 5], OSH_Utils::parseJalali(' ۱۴۰۵/۱۰/۰۵ '));
        $this->assertNull(OSH_Utils::parseJalali('1404/12/30'));
        $this->assertNull(OSH_Utils::parseJalali(''));

        $field = OSH_Utils::jalaliField(['name' => 'start_jdate', 'id' => 'start_jdate', 'value' => '1405/10/05', 'required' => true]);
        $this->assertStringContainsString('name="start_jdate"', $field);
        $this->assertStringContainsString('value="1405/10/05"', $field);
        $this->assertStringContainsString('data-osh-jalali="1"', $field);
        $this->assertStringContainsString('data-osh-jalali-open="start_jdate"', $field);
        $this->assertStringContainsString('inputmode="numeric"', $field);
        $this->assertStringContainsString('required', $field);
        $this->assertStringContainsString('aria-haspopup="dialog"', $field);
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
