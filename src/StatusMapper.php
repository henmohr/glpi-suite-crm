<?php

namespace GlpiPlugin\Suitecrm;

final class StatusMapper
{
    public static function caseStatus(int $glpiStatus): string
    {
        return match ($glpiStatus) {
            1 => 'Open_New',
            2, 3 => 'Open_Assigned',
            4 => 'Open_Pending',
            5, 6 => 'Closed_Closed',
            default => 'Open_New',
        };
    }

    public static function casePriority(int $glpiPriority): string
    {
        return match (true) {
            $glpiPriority >= 5 => 'P1',
            $glpiPriority >= 3 => 'P2',
            default => 'P3',
        };
    }

    public static function ticketStatus(string $suiteCrmStatus): int
    {
        return match ($suiteCrmStatus) {
            'Open_Assigned' => 2,
            'Open_Pending' => 4,
            'Closed_Closed' => 5,
            'Closed_Rejected', 'Closed_Duplicate' => 6,
            default => 1,
        };
    }
}
