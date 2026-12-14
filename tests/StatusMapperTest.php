<?php

use GlpiPlugin\Suitecrm\StatusMapper;
use PHPUnit\Framework\TestCase;

final class StatusMapperTest extends TestCase
{
    public function testMapsOpenAndClosedStatuses(): void
    {
        self::assertSame('Open_New', StatusMapper::caseStatus(1));
        self::assertSame('Open_Assigned', StatusMapper::caseStatus(2));
        self::assertSame('Open_Assigned', StatusMapper::caseStatus(3));
        self::assertSame('Open_Pending', StatusMapper::caseStatus(4));
        self::assertSame('Closed_Closed', StatusMapper::caseStatus(5));
        self::assertSame('Closed_Closed', StatusMapper::caseStatus(6));
    }

    public function testUnknownStatusFallsBackToNew(): void
    {
        self::assertSame('Open_New', StatusMapper::caseStatus(0));
        self::assertSame('Open_New', StatusMapper::caseStatus(99));
    }

    public function testMapsPriority(): void
    {
        self::assertSame('P3', StatusMapper::casePriority(1));
        self::assertSame('P3', StatusMapper::casePriority(2));
        self::assertSame('P2', StatusMapper::casePriority(3));
        self::assertSame('P2', StatusMapper::casePriority(4));
        self::assertSame('P1', StatusMapper::casePriority(5));
        self::assertSame('P1', StatusMapper::casePriority(6));
    }

    public function testMapsSuiteCrmStatusBackToGlpi(): void
    {
        self::assertSame(1, StatusMapper::ticketStatus('Open_New'));
        self::assertSame(2, StatusMapper::ticketStatus('Open_Assigned'));
        self::assertSame(4, StatusMapper::ticketStatus('Open_Pending'));
        self::assertSame(5, StatusMapper::ticketStatus('Closed_Closed'));
        self::assertSame(6, StatusMapper::ticketStatus('Closed_Rejected'));
        self::assertSame(6, StatusMapper::ticketStatus('Closed_Duplicate'));
        self::assertSame(1, StatusMapper::ticketStatus('qualquer_coisa'));
    }
}
