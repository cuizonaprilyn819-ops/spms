<?php

namespace Tests\Feature;

use App\Models\{EvaluationCycle, Office, OfficeTarget, TargetProposal, User};
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfficeHeadTargetProposalTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $this->seed(RoleSeeder::class);
        $parent = Office::factory()->create(['campus' => 6]);
        $office = Office::factory()->create(['campus' => 6, 'is_active' => true, 'parent_office_id' => $parent->id]);
        $head = User::factory()->create(['office_id' => $office->id])->assignRole('Supervisor');
        $planner = User::factory()->create()->assignRole('Planning Officer');
        $director = User::factory()->create(['office_id' => $parent->id])->assignRole('Campus Director');
        $cycle = EvaluationCycle::create(['year' => 2026, 'semester' => EvaluationCycle::SECOND_SEMESTER, 'status' => 'open', 'planning_enabled' => false]);
        $data = ['evaluation_cycle_id' => $cycle->id, 'title' => 'Maintenance target', 'program' => 'Campus operations', 'program_outcome' => 'Reliable systems', 'success_indicator' => 'One maintenance conducted within the rating period', 'target_value' => 1, 'unit_of_measure' => 'maintenance', 'weight' => 10, 'priority' => 'medium', 'justification' => 'Required preventive maintenance'];
        return compact('head', 'planner', 'director', 'office', 'cycle', 'data');
    }

    public function test_only_the_parent_office_approves_and_director_can_view_another_offices_approved_target(): void
    {
        extract($this->fixture());
        $this->actingAs($head)->get(route('office-target-proposals.create'))->assertOk()->assertSee($office->name);
        $this->get(route('performance-targets.index'))->assertOk()->assertSee('Add office target');
        $this->post(route('office-target-proposals.store'), [...$data, 'office_id' => 99999])->assertSessionHasNoErrors()->assertRedirect();
        $proposal = TargetProposal::sole();
        $this->assertSame($office->id, $proposal->office_id);
        $this->assertSame('pending', $proposal->state);
        $this->assertDatabaseCount('office_targets', 0);
        $this->assertSame(1, $director->notifications()->count());
        $decision = ['decision' => 'approve', 'review_notes' => 'Relevant and measurable; validated.'];
        $this->post(route('office-target-proposals.review', $proposal), $decision)->assertForbidden();
        $this->actingAs($planner)->post(route('office-target-proposals.review', $proposal), $decision)->assertForbidden();
        $this->actingAs($director)->get(route('office-target-proposals.index'))->assertOk()->assertSee('Maintenance target');
        $this->post(route('office-target-proposals.review', $proposal), $decision)->assertSessionHasNoErrors();
        $target = OfficeTarget::sole();
        $this->assertSame([$office->id], $target->offices->modelKeys());
        $this->assertEquals(1, $target->offices->sole()->pivot->allocated_target_value);
        $this->assertSame('2026-12-31', $target->deadline->toDateString());
        $this->assertSame('accepted', $proposal->fresh()->state);
        $this->post(route('office-target-proposals.review', $proposal), $decision)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('office_targets', 1);
        $unit = Office::factory()->create(['campus' => 6, 'is_active' => true, 'parent_office_id' => $office->id]);
        $unitHead = User::factory()->create(['office_id' => $unit->id])->assignRole('Unit Head');
        $this->actingAs($unitHead)->post(route('office-target-proposals.store'), [...$data, 'title' => 'Indirect child target'])->assertSessionHasNoErrors();
        $indirect = TargetProposal::latest('id')->firstOrFail();
        $this->actingAs($director)->get(route('office-target-proposals.index'))->assertOk()->assertDontSee('Indirect child target');
        $this->post(route('office-target-proposals.review', $indirect), $decision)->assertForbidden();
        $this->actingAs($head)->post(route('office-target-proposals.review', $indirect), $decision)->assertSessionHasNoErrors();
        $this->actingAs($director)->get(route('office-target-proposals.index'))->assertOk()
            ->assertSee('Indirect child target')->assertSee('View approved office target')
            ->assertDontSee(route('office-target-proposals.review', $indirect), false);
    }

    public function test_explicit_head_can_revise_returned_target_and_ordinary_employee_cannot_add(): void
    {
        extract($this->fixture());
        $employee = User::factory()->create(['office_id' => $office->id])->assignRole('Employee');
        $this->actingAs($employee)->get(route('office-target-proposals.create'))->assertForbidden();
        $this->post(route('office-target-proposals.store'), $data)->assertForbidden();
        $office->update(['head_id' => $employee->id]);
        $employee->unsetRelation('office');
        $this->post(route('office-target-proposals.store'), $data)->assertSessionHasNoErrors();
        $proposal = TargetProposal::sole();
        $this->actingAs($director)->post(route('office-target-proposals.review', $proposal), ['decision' => 'return', 'review_notes' => 'Clarify the scope.'])->assertSessionHasNoErrors();
        $this->actingAs($employee)->get(route('office-target-proposals.create', ['proposal_id' => $proposal->id]))->assertOk()->assertSee('Clarify the scope.');
        $this->post(route('office-target-proposals.store'), [...$data, 'proposal_id' => $proposal->id, 'justification' => 'Clarified scope.'])->assertSessionHasNoErrors();
        $this->assertSame('pending', $proposal->fresh()->state);
        $this->assertDatabaseCount('target_proposals', 1);
        $this->assertDatabaseCount('office_targets', 0);
        $cycle->update(['status' => 'closed']);
        $this->actingAs($director)->post(route('office-target-proposals.review', $proposal), ['decision' => 'approve', 'review_notes' => 'Reviewed'])->assertStatus(422);
        $this->assertDatabaseCount('office_targets', 0);
    }

    public function test_manual_employee_target_is_assigned_only_after_parent_approval(): void
    {
        extract($this->fixture());
        $employee = User::factory()->create(['office_id' => $office->id, 'name' => 'Eligible staff member'])->assignRole('Employee');
        $outsider = User::factory()->create(['office_id' => Office::factory()->activeForCampus()->create()->id])->assignRole('Employee');
        $route = route('office-target-proposals.store');
        $this->actingAs($head)->get(route('office-targets.index'))->assertOk()->assertSee('Add employee target');
        $this->get(route('office-target-proposals.create', ['for_employee' => 1]))->assertOk()
            ->assertSee($employee->name)->assertDontSee($outsider->name);
        $this->post($route, [...$data, 'for_employee' => 1, 'employee_id' => $outsider->id])->assertForbidden();
        $this->post($route, [...$data, 'for_employee' => 1, 'employee_id' => $employee->id])->assertSessionHasNoErrors()->assertRedirect();
        $proposal = TargetProposal::sole();
        $this->assertDatabaseCount('office_target_employee', 0);
        $this->assertFalse($employee->notifications()->exists());

        $this->actingAs($director)->get(route('office-target-proposals.index'))->assertOk()->assertSee($employee->name);
        $this->post(route('office-target-proposals.review', $proposal), ['decision' => 'approve', 'review_notes' => 'Approved.'])->assertSessionHasNoErrors()->assertRedirect();
        $target = OfficeTarget::sole();
        $this->assertDatabaseHas('office_target_employee', ['office_target_id' => $target->id, 'user_id' => $employee->id,
            'allocated_target_value' => $data['target_value'], 'assigned_by' => $head->id, 'accepted_at' => null]);
        $this->actingAs($employee)->get(route('performance-targets.index'))->assertOk()->assertSee($target->title);
        $this->assertSame($target->id, $employee->notifications()->sole()->data['target_id']);
    }
}
