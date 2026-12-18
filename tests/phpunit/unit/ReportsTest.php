<?php

declare(strict_types=1);

namespace OSH\Tests\Unit;

use DateTimeZone;
use InvalidArgumentException;
use OSH_Reports;
use PHPUnit\Framework\TestCase;

final class ReportsTest extends TestCase
{
    public function testIncludedSalesStatuses(): void
    {
        foreach (['processing', 'wc-processing', 'completed', 'wc-completed', 'refunded'] as $status) {
            $this->assertTrue(OSH_Reports::salesStatusIncluded($status), $status);
        }
        foreach (['pending', 'on-hold', 'failed', 'cancelled', 'checkout-draft', 'draft', 'custom-status'] as $status) {
            $this->assertFalse(OSH_Reports::salesStatusIncluded($status), $status);
        }
    }

    public function testLocalDayBoundsHandleTehranAndDst(): void
    {
        $tehran = new DateTimeZone('Asia/Tehran');
        [$start, $end] = OSH_Reports::localDayBounds('2026-03-21', '2026-03-21', $tehran);
        $this->assertSame('2026-03-20 20:30:00', gmdate('Y-m-d H:i:s', $start));
        $this->assertSame('2026-03-21 20:30:00', gmdate('Y-m-d H:i:s', $end));

        $newYork = new DateTimeZone('America/New_York');
        [$dstStart, $dstEnd] = OSH_Reports::localDayBounds('2026-03-08', '2026-03-08', $newYork);
        $this->assertSame('2026-03-08 05:00:00', gmdate('Y-m-d H:i:s', $dstStart));
        $this->assertSame('2026-03-09 04:00:00', gmdate('Y-m-d H:i:s', $dstEnd));
        $this->assertSame(23 * 3600, $dstEnd - $dstStart);
    }

    public function testInvalidReportDatesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        OSH_Reports::localDayBounds('2026-02-31', '2026-03-01', new DateTimeZone('Asia/Tehran'));
    }

    public function testNotificationStateNeverOverclaimsDelivery(): void
    {
        $this->assertSame('queued', OSH_Reports::notificationState(['state' => 'queued']));
        $this->assertSame('attempted', OSH_Reports::notificationState(['status' => 'attempted']));
        $this->assertSame('accepted', OSH_Reports::notificationState(['status' => 'accepted', 'transport_accepted' => true]));
        $this->assertSame('accepted', OSH_Reports::notificationState(['status' => 'sent', 'delivered' => true]));
        $this->assertSame('accepted', OSH_Reports::notificationState(['status' => 'delivered']));
        $this->assertSame('accepted', OSH_Reports::notificationState(['delivered' => true]));
        $this->assertSame('failed', OSH_Reports::notificationState(['state' => '', 'status' => 'failed']));
        $this->assertSame('accepted', OSH_Reports::notificationState(['status' => 'accepted', 'delivered' => true]));
        $this->assertSame('delivery_confirmed', OSH_Reports::notificationState(['status' => 'accepted', 'delivery_confirmed' => true]));
        $this->assertSame('failed', OSH_Reports::notificationState(['status' => 'failed']));
        $this->assertSame('unknown', OSH_Reports::notificationState(['rule' => 1]));
        $this->assertSame('unknown', OSH_Reports::notificationState(['status' => 'delivery_confirmed']));
    }

    public function testPersianStatusLabels(): void
    {
        $this->assertSame('نامشخص (ثبت قدیمی)', OSH_Reports::notificationStateLabel('unknown'));
        $this->assertSame('اعمال‌شده', OSH_Reports::historyStatusLabel('applied'));
        $this->assertSame('بازگردانده‌شده', OSH_Reports::historyStatusLabel('undone'));
        $this->assertSame('نامشخص', OSH_Reports::historyStatusLabel('legacy-weird'));
    }
}
