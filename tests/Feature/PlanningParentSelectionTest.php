<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\PlanningGrant;
use App\Models\User;
use App\Services\CommitmentPlanning;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanningParentSelectionTest extends TestCase
{
    use RefreshDatabase;

    private function office(Campus $campus, string $level, ?Office $parent, User $reviewer, string $role): Office
    {
        $office = Office::factory()->create(['campus' => config('hinunangan.campus_id'), 'campus_id' => $campus->id,
            'organization_scope' => 'campus', 'planning_level' => $level, 'parent_office_id' => $parent?->id,
            'mandate' => 'Prepare service plans and reports', 'hierarchy_verified_at' => now(),
            'planning_reviewer_id' => $reviewer->id, 'is_active' => true]);
        $head = User::factory()->create(['office_id' => $office->id, 'planning_duties' => 'Prepare service plans and reports']);
        $head->assignRole($role);
        $office->update(['head_id' => $head->id]);

        return $office->fresh();
    }

    public function test_parent_pool_and_backend_validation_exclude_personal_wrong_office_and_other_period_plans(): void
    {
        $this->withoutVite();
        $this->seed(RoleSeeder::class);
        $engine = app(CommitmentPlanning::class);
        $reviewer = User::factory()->create()->assignRole('Administrator');
        $campus = Campus::create(['name' => 'Parent selection campus', 'code' => 'PARENT', 'is_active' => true]);
        $top = $this->office($campus, 'office', null, $reviewer, 'Campus Director');
        $division = $this->office($campus, 'division', $top, $top->head, 'Division Head');
        $planning = $this->office($campus, 'unit', $division, $division->head, 'Planning Officer');
        $hr = $this->office($campus, 'unit', $division, $division->head, 'HR');
        $planner = $planning->head;
        PlanningGrant::create(['user_id' => $planner->id, 'scope' => 'campus', 'campus_id' => $campus->id,
            'granted_by' => $reviewer->id, 'reason' => 'Parent selection fixture']);
        $cycle = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::FIRST_SEMESTER,
            'status' => 'open', 'planning_enabled' => true, 'multi_campus_enabled' => true, 'planning_root_level' => 'campus']);
        $root = $engine->createPlan($top->head, $cycle, $top, 'opcr', null);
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
        $this->actingAs($planner)->get(route('planning.index'))->assertOk()
            ->assertSee('Advanced Settings')->assertDontSee('planningParentSelection');
        $page = $this->get(route('planning.advanced-settings'))->assertOk()
            ->assertSee('planningParentSelection')->assertSee('value="upcr" selected', false);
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
    }
}
