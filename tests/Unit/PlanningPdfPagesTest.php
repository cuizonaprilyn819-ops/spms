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

    public function test_recognizes_unfamiliar_headers_and_narrative_plans(): void
    {
        $pages = [
            1 => 'Cover sheet',
            2 => "Semester Targets\nConduct four orientations by June 30.",
            3 => "Unit\nPlanned Deliverables\nSubmit two reports.",
            4 => "Supporting Documents\n100% completion",
        ];
        $this->assertSame([2, 3], (new PlanningPdfPages)->select($pages));
    }
}
