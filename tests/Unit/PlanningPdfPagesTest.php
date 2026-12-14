<?php

namespace Tests\Unit;

use App\Services\PlanningPdfPages;
use PHPUnit\Framework\TestCase;

class PlanningPdfPagesTest extends TestCase
{
    public function test_planning_table_continuation_is_selected_and_mov_appendix_is_skipped(): void
    {
        $pages = [
            1 => 'University cover sheet',
            2 => 'MFO/PAP Success Indicators (Targets + Measures) Allotted Budget',
            3 => '',
            4 => '100% facilitation of enrollment for the second semester',
            5 => "MEANS OF VERIFICATION (MOV)\n100% attendance",
            6 => 'Accomplishment report and scanned supporting certificates',
        ];

        $this->assertSame([2, 4], (new PlanningPdfPages)->select($pages));
        $this->assertSame([], (new PlanningPdfPages)->select(['Cover sheet', 'Attendance report']));
    }
}
