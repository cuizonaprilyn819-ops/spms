<?php

namespace Tests\Feature;

use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\User;
use App\Services\CommitmentPlanning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlanningParentSelectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_parent_pool_and_backend_validation_exclude_personal_wrong_office_and_other_period_plans(): void
    {
        $this->withoutVite();
        $filename = 'parent-selection-'.Str::uuid().'.json';
        try {
            $this->artisan('spms:create-respondent-testing', ['--handout' => $filename])->assertSuccessful();
            $engine = app(CommitmentPlanning::class);
            $cycle = EvaluationCycle::sole();
            $root = CommitmentPlan::sole();
            $division = Office::where('code', 'RESP-DIVISION')->sole();
            $planning = Office::where('code', 'RESP-PLANNING')->sole();
            $hr = Office::where('code', 'RESP-HR')->sole();
            $planner = User::role('Planning Officer')->sole();
            $dpcr = $engine->createPlan($division->head, $cycle, $division, 'dpcr', $root);
            $upcr = $engine->createPlan($planner, $cycle, $planning, 'upcr', $dpcr);
            $hrUpcr = $engine->createPlan($hr->head, $cycle, $hr, 'upcr', $dpcr);
            $personal = $engine->createPlan($planner, $cycle, $planning, 'ipcr', $upcr, $planner);
            $otherCycle = EvaluationCycle::create(['year' => 2028, 'semester' => EvaluationCycle::FIRST_SEMESTER,
                'status' => 'open', 'planning_enabled' => true, 'multi_campus_enabled' => true, 'planning_root_level' => 'campus']);
            $otherRoot = $engine->createPlan($root->office->head, $otherCycle, $root->office, 'opcr', null);
            $otherDpcr = $engine->createPlan($division->head, $otherCycle, $division, 'dpcr', $otherRoot);
            $otherUpcr = $engine->createPlan($planner, $otherCycle, $planning, 'upcr', $otherDpcr);
            $otherCycle->update(['status' => 'closed']);
            $page = $this->actingAs($planner)->get(route('planning.index'))->assertOk()->assertSee('planningParentSelection');
            $parents = $page->viewData('parentPlans');
            $this->assertFalse($parents->contains('id', $personal->id));
            $this->assertFalse($parents->contains('id', $otherUpcr->id));
            $this->assertTrue($parents->contains('id', $upcr->id));
            $count = CommitmentPlan::count();
            $data = ['evaluation_cycle_id' => $cycle->id, 'office_id' => $planning->id, 'level' => 'ipcr', 'employee_id' => $planner->id];
            foreach ([$personal, $hrUpcr, $dpcr, $otherUpcr] as $invalidParent) {
                $this->post(route('planning.store'), [...$data, 'parent_id' => $invalidParent->id])->assertSessionHasErrors('planning');
                $this->assertSame($count, CommitmentPlan::count());
            }
            $this->post(route('planning.store'), [...$data, 'parent_id' => $upcr->id])->assertRedirect(route('planning.show', $personal))->assertSessionHasNoErrors();
        } finally {
            $path = base_path('tmp/'.$filename);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
