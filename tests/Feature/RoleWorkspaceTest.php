<?php

namespace Tests\Feature;

use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Models\Ipcr;
use App\Models\Office;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RoleSeeder::class);
        config(['spms.respondent_testing' => true]);
    }

    private function respondent(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->forceFill(['is_demo' => true])->save();

        return $user;
    }

    public function test_final_dashboard_is_restored_even_for_sample_accounts_when_testing_mode_is_off(): void
    {
        config(['spms.respondent_testing' => false]);
        $user = $this->respondent('Employee');

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertSee('Dashboard')->assertSee('Quick actions')->assertSee('Target Accomplishment Status')
            ->assertSee('Total Assigned Targets')->assertDontSee('data-role-process', false)
            ->assertDontSee('Progress, totals and activity')->assertDontSee('My workflow');
    }

    public function test_regular_accounts_keep_the_original_dashboard_even_on_the_testing_deployment(): void
    {
        $user = User::factory()->create()->assignRole('Employee');

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertSee('Quick actions')->assertSee('Target Accomplishment Status')
            ->assertDontSee('data-role-process', false)->assertDontSee('Progress, totals and activity');
    }

    private function personalPlan(User $person, User $reviewer, EvaluationCycle $cycle): CommitmentPlan
    {
        $office = Office::factory()->create();
        $person->update(['office_id' => $office->id]);
        $report = Ipcr::create(['office_id' => $office->id, 'employee_id' => $person->id,
            'title' => 'Test personal report', 'success_indicators' => 'Complete assigned work',
            'targets' => 'Two completed outputs', 'status' => 'draft', 'prepared_by' => $person->id]);

        return CommitmentPlan::create([
            'evaluation_cycle_id' => $cycle->id, 'office_id' => $office->id,
            'employee_id' => $person->id, 'prepared_by' => $reviewer->id, 'reviewer_id' => $reviewer->id,
            'level' => 'ipcr', 'state' => 'approved', 'revision' => 1, 'approved_revision' => 1,
            'report_type' => Ipcr::class, 'report_id' => $report->id,
            'approval_method' => 'planning_officer_assignment', 'assignment_approved_by' => $reviewer->id,
        ]);
    }

    public function test_all_seven_testing_roles_start_with_their_process_and_permitted_functions(): void
    {
        foreach (['Administrator', 'Planning Officer', 'Campus Director', 'Division Head', 'Unit Head', 'HR', 'Employee'] as $role) {
            $user = $this->respondent($role);
            $page = $this->actingAs($user)->get(route('dashboard'))->assertOk()
                ->assertSee('Your process, step by step')->assertSee('What you can do')
                ->assertDontSee('All SPMS records at a glance')->assertDontSee('Target Accomplishment Status');
            if ($role === 'Administrator') {
                $page->assertSee('Accounts &amp; roles', false)->assertSee('Evaluation period');
            } elseif ($role === 'Planning Officer') {
                $page->assertSee('Upload document')->assertSee('Analyze with AI')->assertSee('Review → Assign → Next');
            } else {
                $page->assertSee('Accept assigned targets')->assertSee('Record accomplishment + MOV')->assertSee('Prepare IPCR')
                    ->assertDontSee('AI extracts goals, objectives');
                $this->get(route('target-documents.index'))->assertForbidden();
            }
            if ($role === 'HR') {
                $page->assertSee(route('ratings.index'), false)->assertSee(route('employees.index'), false);
            }
        }
    }

    public function test_personal_next_action_uses_the_owners_open_period_plan_and_never_records_agreement(): void
    {
        $employee = $this->respondent('Employee');
        $reviewer = $this->respondent('Division Head');
        $open = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::SECOND_SEMESTER, 'status' => 'open']);
        $closed = EvaluationCycle::create(['year' => 2026, 'semester' => EvaluationCycle::SECOND_SEMESTER, 'status' => 'closed']);
        $own = $this->personalPlan($employee, $reviewer, $open);
        $past = $this->personalPlan($employee, $reviewer, $closed);
        $peer = $this->personalPlan($this->respondent('Employee'), $reviewer, $open);
        $snapshot = $own->fresh()->getAttributes();

        $this->actingAs($employee)->get(route('dashboard'))->assertOk()
            ->assertSee('Your targets are approved.')->assertSee(route('planning.show', $own), false)
            ->assertDontSee(route('planning.show', $peer).'"', false)
            ->assertDontSee(route('planning.show', $past).'"', false)
            ->assertDontSee('Reviews assigned to me');
        $this->assertSame($snapshot, $own->fresh()->getAttributes());
        $this->assertNull($own->fresh()->agreed_at);

        $own->update(['agreed_at' => now()]);
        $this->get(route('dashboard'))->assertOk()->assertSee('Open each target to enter your actual accomplished quantity');
        $this->get(route('planning.index'))->assertOk()->assertSee('My personal targets — start here')
            ->assertSee('Previous evaluation periods');
    }

    public function test_review_links_only_include_plans_assigned_to_the_signed_in_reviewer(): void
    {
        $head = $this->respondent('Division Head');
        $otherHead = $this->respondent('Division Head');
        $cycle = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::SECOND_SEMESTER, 'status' => 'open']);
        $assigned = $this->personalPlan($this->respondent('Employee'), $head, $cycle);
        $unrelated = $this->personalPlan($this->respondent('Employee'), $otherHead, $cycle);

        $this->actingAs($head)->get(route('dashboard'))->assertOk()->assertSee('Reviews assigned to me')
            ->assertSee(route('planning.show', $assigned), false)->assertDontSee(route('planning.show', $unrelated).'"', false);
        $this->get(route('planning.show', $unrelated))->assertForbidden();
    }
}
