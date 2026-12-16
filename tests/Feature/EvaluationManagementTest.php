<?php

namespace Tests\Feature;

use App\Models\Evaluation;
use App\Models\{Ipcr, Office, OfficeTarget};
use App\Models\PerformanceTarget;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EvaluationManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_campus_director_can_rate_only_the_office_head_for_an_approved_target(): void
    {
        $this->seed(RoleSeeder::class);
        $directorOffice = Office::factory()->activeForCampus()->create();
        $director = User::factory()->create(['office_id' => $directorOffice->id])->assignRole('Campus Director');
        $directorOffice->update(['head_id' => $director->id]);
        $office = Office::factory()->activeForCampus()->create(['parent_office_id' => $directorOffice->id]);
        $head = User::factory()->create(['office_id' => $office->id, 'name' => 'Eligible Office Head'])->assignRole('Supervisor');
        $office->update(['head_id' => $head->id]);
        $employee = User::factory()->create(['office_id' => $office->id, 'name' => 'Ordinary Employee'])->assignRole('Employee');
        $cycle = \App\Models\EvaluationCycle::create(['year' => 2026, 'semester' => '2nd Semester', 'status' => 'open']);
        $target = OfficeTarget::create([
            'title' => 'Assigned head target', 'success_indicator' => 'One checklist', 'target_value' => 1, 'unit_of_measure' => 'checklist',
            'weight' => 20, 'deadline' => '2026-12-31', 'priority' => 'medium', 'created_by' => $director->id, 'evaluation_cycle_id' => $cycle->id,
        ]);
        $target->offices()->attach($office->id, ['allocated_target_value' => 1]);
        $target->assignedEmployees()->attach($head->id, ['assigned_by' => $director->id, 'accepted_at' => now(), 'completed_at' => now(), 'allocated_target_value' => 1, 'completed_value' => 1]);
        \Illuminate\Support\Facades\Storage::fake('local')->put('head-checklist.png', 'Evidence for the checklist');
        \App\Models\TargetMov::create(['office_target_id' => $target->id, 'office_id' => $office->id, 'user_id' => $head->id,
            'accomplishment' => 'One checklist', 'path' => 'head-checklist.png', 'original_name' => 'head-checklist.png']);
        $headReport = ['employee_id' => $head->id, 'prepared_by' => $head->id, 'title' => 'Head report', 'status' => Ipcr::STATUS_APPROVED];
        $approved = Ipcr::create([...$headReport, 'office_target_id' => $target->id, 'status' => Ipcr::STATUS_SUBMITTED]);
        $draft = Ipcr::create([...$headReport, 'status' => Ipcr::STATUS_DRAFT]);
        $draftTarget = PerformanceTarget::factoryLike()->create(['targetable' => $draft, 'target' => 'Draft-only target']);
        $ordinaryReport = Ipcr::create([...$headReport, 'employee_id' => $employee->id, 'prepared_by' => $employee->id]);
        $ordinaryTarget = PerformanceTarget::factoryLike()->create(['targetable' => $ordinaryReport, 'target' => 'Ordinary staff target']);
        $report = Ipcr::create($headReport);
        $approvedTarget = PerformanceTarget::factoryLike()->create(['targetable' => $report, 'target' => 'Approved report target']);
        $unit = Office::factory()->activeForCampus()->create(['parent_office_id' => $office->id]);
        $unitHead = User::factory()->create(['office_id' => $unit->id])->assignRole('Unit Head');
        $unitReport = Ipcr::create([...$headReport, 'employee_id' => $unitHead->id, 'prepared_by' => $unitHead->id]);
        $unitTarget = PerformanceTarget::factoryLike()->create(['targetable' => $unitReport, 'target' => 'Approved indirect office target']);

        $this->actingAs($director)->get(route('evaluations.create'))->assertOk()->assertDontSee($target->title);
        $this->get(route('ipcrs.show', $approved))->assertOk()->assertDontSee('Save rating');
        $this->patch(route('report-workflow.approve', ['ipcr', $approved]))->assertRedirect();
        $this->assertTrue($approved->fresh()->isApproved());
        $this->assertNull($approved->fresh()->average_rating);
        $this->get(route('evaluations.create'))->assertOk()->assertSee('Rate Office Head')
            ->assertSee($head->name)->assertSee($target->title)->assertSee($approvedTarget->target)
            ->assertDontSee($employee->name)->assertDontSee($ordinaryTarget->target)->assertDontSee($draftTarget->target)->assertDontSee($unitTarget->target);
        $scores = ['quality_rating' => 5, 'efficiency_rating' => 4, 'timeliness_rating' => 5];
        $this->post(route('evaluations.store'), [...$scores, 'employee_id' => $employee->id, 'director_target' => 'performance:'.$ordinaryTarget->id])->assertForbidden();
        $this->post(route('evaluations.store'), [...$scores, 'employee_id' => $head->id, 'director_target' => 'performance:'.$draftTarget->id])->assertForbidden();
        $this->post(route('evaluations.store'), [...$scores, 'employee_id' => $unitHead->id, 'director_target' => 'performance:'.$unitTarget->id])->assertForbidden();
        $this->post(route('evaluations.store'), [...$scores, 'employee_id' => $employee->id, 'director_target' => 'assignment:'.$approved->id])->assertForbidden();
        $this->post(route('evaluations.store'), [...$scores, 'employee_id' => $head->id, 'director_target' => 'assignment:'.$approved->id])->assertRedirect();
        $this->assertDatabaseHas('evaluations', ['ipcr_id' => $approved->id, 'employee_id' => $head->id, 'rated_by' => $director->id]);
        $this->get(route('evaluations.show', Evaluation::sole()))->assertOk()->assertSee($target->title);
        $this->post(route('evaluations.store'), [...$scores, 'employee_id' => $head->id, 'director_target' => 'assignment:'.$approved->id])
            ->assertSessionHasErrors('director_target');
    }

    public function test_supervisors_can_rate_employees_with_remarks(): void
    {
        $this->seed(RoleSeeder::class);

        $supervisor = User::factory()->create();
        $supervisor->assignRole('Supervisor');
        $employee = User::factory()->create();
        $employee->assignRole('Employee');
        $target = PerformanceTarget::factoryLike()->create([
            'weight' => 20,
        ]);

        $response = $this
            ->actingAs($supervisor)
            ->post(route('evaluations.store'), [
                'employee_id' => $employee->id,
                'performance_target_id' => $target->id,
                'quality_rating' => 5,
                'efficiency_rating' => 4,
                'timeliness_rating' => 4.5,
                'remarks' => 'Strong output with complete documentation.',
            ]);

        $evaluation = Evaluation::firstOrFail();

        $response->assertRedirect(route('evaluations.show', $evaluation));

        $this->assertDatabaseHas('evaluations', [
            'employee_id' => $employee->id,
            'performance_target_id' => $target->id,
            'quality_rating' => 5,
            'efficiency_rating' => 4,
            'timeliness_rating' => 4.5,
            'rating' => 4.5,
            'computed_rating' => 0.9,
            'adjectival_rating' => 'Outstanding',
            'remarks' => 'Strong output with complete documentation.',
            'rated_by' => $supervisor->id,
        ]);
    }

    public function test_rating_must_be_between_one_and_five(): void
    {
        $this->seed(RoleSeeder::class);

        $supervisor = User::factory()->create();
        $supervisor->assignRole('Supervisor');
        $employee = User::factory()->create();
        $employee->assignRole('Employee');
        $target = PerformanceTarget::factoryLike()->create();

        $response = $this
            ->actingAs($supervisor)
            ->post(route('evaluations.store'), [
                'employee_id' => $employee->id,
                'performance_target_id' => $target->id,
                'quality_rating' => 5.5,
                'efficiency_rating' => 4,
                'timeliness_rating' => 4,
                'remarks' => 'Invalid high score.',
            ]);

        $response->assertSessionHasErrors('quality_rating');
    }

    public function test_employee_target_evaluation_must_be_unique(): void
    {
        $this->seed(RoleSeeder::class);

        $supervisor = User::factory()->create();
        $supervisor->assignRole('Supervisor');
        $employee = User::factory()->create();
        $employee->assignRole('Employee');
        $target = PerformanceTarget::factoryLike()->create();

        Evaluation::create([
            'employee_id' => $employee->id,
            'performance_target_id' => $target->id,
            'quality_rating' => 4,
            'efficiency_rating' => 4,
            'timeliness_rating' => 4,
            'rating' => 4,
            'computed_rating' => Evaluation::computeRating(4, (float) $target->weight),
            'adjectival_rating' => 'Very Satisfactory',
            'remarks' => 'Existing rating.',
            'rated_by' => $supervisor->id,
        ]);

        $response = $this
            ->actingAs($supervisor)
            ->post(route('evaluations.store'), [
                'employee_id' => $employee->id,
                'performance_target_id' => $target->id,
                'quality_rating' => 4,
                'efficiency_rating' => 4.25,
                'timeliness_rating' => 4.5,
                'remarks' => 'Duplicate rating.',
            ]);

        $response->assertSessionHasErrors('performance_target_id');
    }

    public function test_supervisors_can_view_evaluations(): void
    {
        $this->seed(RoleSeeder::class);

        $supervisor = User::factory()->create();
        $supervisor->assignRole('Supervisor');
        $employee = User::factory()->create(['name' => 'Rated Employee']);
        $employee->assignRole('Employee');
        $target = PerformanceTarget::factoryLike()->create();

        Evaluation::create([
            'employee_id' => $employee->id,
            'performance_target_id' => $target->id,
            'quality_rating' => 4,
            'efficiency_rating' => 4,
            'timeliness_rating' => 4,
            'rating' => 4,
            'computed_rating' => Evaluation::computeRating(4, (float) $target->weight),
            'adjectival_rating' => 'Very Satisfactory',
            'remarks' => 'Visible rating.',
            'rated_by' => $supervisor->id,
        ]);

        $response = $this
            ->actingAs($supervisor)
            ->get(route('evaluations.index'));

        $response->assertOk();
        $response->assertSee('Rated Employee');
        $response->assertSee('Visible rating');
    }

    public function test_employees_cannot_manage_evaluations(): void
    {
        $this->seed(RoleSeeder::class);

        $employee = User::factory()->create();
        $employee->assignRole('Employee');

        $response = $this
            ->actingAs($employee)
            ->get(route('evaluations.index'));

        $response->assertForbidden();
    }
}
