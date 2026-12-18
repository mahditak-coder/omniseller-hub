<?php

declare(strict_types=1);

namespace OSH\Tests\Unit;

use OSH_Automation;
use PHPUnit\Framework\TestCase;

final class AutomationTest extends TestCase
{
    public function testMatchesPredicate(): void
    {
        $this->assertTrue(OSH_Automation::matches(2, 'lte', 5));
        $this->assertTrue(OSH_Automation::matches(5, 'lte', 5));
        $this->assertFalse(OSH_Automation::matches(6, 'lte', 5));
        $this->assertTrue(OSH_Automation::matches(0, 'eq', 0));
        $this->assertFalse(OSH_Automation::matches(3, 'eq', 0));
        $this->assertFalse(OSH_Automation::matches(null, 'lte', 5));
        $this->assertTrue(OSH_Automation::matches(1, 'weird', 5));
    }

    public function testBlockMarkerIsRuleScoped(): void
    {
        $this->assertSame('rule:42|', OSH_Automation::blockMarker(42));
        $this->assertStringStartsWith(OSH_Automation::BLOCK_PREFIX, OSH_Automation::blockMarker(1));
    }

    public function testSupportedOperatorsAndActions(): void
    {
        $this->assertSame(['lte', 'eq'], OSH_Automation::OPERATORS);
        $this->assertSame(['block_channel', 'notify'], OSH_Automation::ACTIONS);
    }
}
