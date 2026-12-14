<?php

use GlpiPlugin\Suitecrm\StatusMapper;
use PHPUnit\Framework\TestCase;

final class StatusMapperTest extends TestCase
{
    public function testMapsOpenAndClosedStatuses(): void
    {
        self::assertSame('Open_New', StatusMapper::caseStatus(1));
        self::assertSame('Open_Assigned', StatusMapper::caseStatus(2));
        self::assertSame('Closed_Closed', StatusMapper::caseStatus(5));
        self::assertSame('Closed_Closed', StatusMapper::caseStatus(6));
    }

    public function testMapsPriority(): void
    {
        self::assertSame('P3', StatusMapper::casePriority(1));
        self::assertSame('P2', StatusMapper::casePriority(3));
        self::assertSame('P1', StatusMapper::casePriority(6));
    }
}
