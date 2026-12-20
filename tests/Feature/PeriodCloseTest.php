<?php

namespace Tests\Feature;

use App\Models\{CommitmentPlan, Dpcr, Evaluation, EvaluationCycle, Ipcr, Office, OfficeTarget, Opcr, PerformanceTarget, PeriodPcrArchive, PeriodTargetBalance, PlanningOutput, TargetDocumentDraft, Upcr, User};
use App\Services\PeriodClose;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PeriodCloseTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $employee;
    private User $planner;
    private Office $office;
    private Opcr $campus;
    private Dpcr $division;
    private Upcr $unit;
    private EvaluationCycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RoleSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Administrator');
        $this->office = Office::factory()->create(['campus' => config('hinunangan.campus_id'), 'is_active' => true]);
        $this->employee = User::factory()->create(['office_id' => $this->office->id])->assignRole('Employee');
        $this->planner = User::factory()->create()->assignRole('Planning Officer');
        $this->cycle = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::FIRST_SEMESTER, 'status' => 'open']);
        $this->campus = Opcr::factoryLike()->create(['evaluation_cycle' => $this->cycle, 'status' => 'approved']);
        $this->division = Dpcr::factoryLike()->create(['opcr' => $this->campus, 'status' => 'approved']);
        $this->unit = Upcr::factoryLike()->create(['dpcr' => $this->division, 'status' => 'approved']);
        $this->actingAs($this->admin);
    }

    private function ipcr(string $status = 'approved'): Ipcr
    {
        $report = Ipcr::factoryLike()->create(['employee' => $this->employee, 'upcr' => $this->unit,
            'title' => 'Student services log', 'status' => $status, 'prepared_by_user' => $this->employee]);
        $report->update(['office_id' => $this->office->id]);

        return $report;
    }

    private function target($report, ?float $score = null, string $name = 'Training records'): PerformanceTarget
    {
        $target = PerformanceTarget::factoryLike()->create(['targetable' => $report, 'target' => $name,
            'weight' => 100, 'deadline' => '2027-06-30']);
        if ($score !== null) {
            Evaluation::create(['employee_id' => $this->employee->id, 'performance_target_id' => $target->id,
                'rated_by' => $this->admin->id, 'rating' => $score, 'computed_rating' => $score,
                'adjectival_rating' => Evaluation::adjectivalRating($score)]);
        }

        return $target;
    }

    private function next(bool $planning = false): EvaluationCycle
    {
        $next = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::SECOND_SEMESTER,
            'status' => 'closed', 'planning_enabled' => $planning]);
        $this->patch(route('evaluation-cycles.open', $next))->assertRedirect()->assertSessionHasNoErrors();

        return $next->refresh();
    }

    public function test_closing_freezes_all_four_approved_and_rated_forms_and_keeps_manual_upload_separate(): void
    {
        $this->target($this->campus, 5);
        $this->target($this->division, 4.51);
        $this->target($this->unit, 2.50);
        $person = $this->ipcr();
        $person->update(['average_rating' => 4.50, 'approved_by' => $this->planner->id, 'approved_at' => now()]);
        $this->patch(route('evaluation-cycles.close', $this->cycle))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($this->cycle->fresh()->isOpen());
        $this->assertDatabaseCount('period_pcr_archives', 4);
        $this->assertDatabaseCount('historical_pcrs', 0);
        $this->assertDatabaseCount('report_generations', 0);
        $this->get(route('historical-pcrs.index'))->assertOk()->assertSee('Upload historical PCR')
            ->assertSee('Student services log')->assertSee('Very Satisfactory')->assertSee('Unsatisfactory');
        $this->get(route('reports.index'))->assertOk()->assertSee('View copy')->assertSee('Uploaded PDFs');
        $this->get(route('historical-pcrs.create'))->assertOk();
        $copy = PeriodPcrArchive::where('type', 'ipcr')->sole();
        $person->update(['average_rating' => 1, 'title' => 'Different title']);
        $this->actingAs($this->employee)->get(route('archived-reports.show', $copy))->assertOk()
            ->assertSee('Student services log')->assertSee('4.50')->assertDontSee('Different title');
        $this->assertSame(1, PeriodPcrArchive::listing($this->employee)->count());
        $this->actingAs($this->planner)->get(route('archived-reports.show', $copy))->assertOk();
        $pdf = $this->get(route('archived-reports.show', [$copy, 'pdf']))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->actingAs(User::factory()->create()->assignRole('Employee'));
        $this->get(route('archived-reports.show', $copy))->assertNotFound();
        $this->get(route('archived-reports.show', [$copy, 'pdf']))->assertNotFound();
        $this->get(route('historical-pcrs.index'))->assertOk()->assertDontSee('Student services log')->assertDontSee('Upload historical PCR');
    }

    public function test_unchanged_reclose_is_idempotent_and_changes_preserve_prior_approved_version(): void
    {
        $report = $this->ipcr();
        $report->update(['average_rating' => 0]);
        $this->target($this->unit, 5);
        $this->target($this->unit, null, 'Outstanding score missing');
        $this->target($this->division);
        $this->campus->update(['status' => 'submitted']);
        $this->target($this->campus, 5);
        $service = app(PeriodClose::class);
        $this->assertSame(1, $service->close($this->cycle));
        $this->assertSame('0.00', PeriodPcrArchive::sole()->summary['rating']['value']);
        $this->assertSame(0, $service->close($this->cycle));
        $service->open($this->cycle);
        $this->assertSame(0, $service->close($this->cycle));
        $service->open($this->cycle);
        $report->update(['average_rating' => 4.65]);
        $this->assertSame(1, $service->close($this->cycle));
        $this->assertSame(['0.00', '4.65'], PeriodPcrArchive::orderBy('id')->get()->pluck('summary.rating.value')->all());
    }

    public function test_opening_a_different_period_only_archives_the_outgoing_cycle_even_for_hr(): void
    {
        $this->target($this->campus, 4);
        $future = EvaluationCycle::create(['year' => 2028, 'semester' => EvaluationCycle::FIRST_SEMESTER, 'status' => 'closed']);
        $this->target(Opcr::factoryLike()->create(['evaluation_cycle' => $future, 'status' => 'approved']), 4);
        $this->actingAs(User::factory()->create()->assignRole('HR'));
        $this->next();
        $this->assertSame($this->cycle->id, PeriodPcrArchive::sole()->evaluation_cycle_id);
        $this->assertDatabaseCount('period_target_balances', 0);
    }

    public function test_incomplete_planning_work_keeps_only_the_current_leaf_balance_with_no_rating_or_mov_transfer(): void
    {
        $report = $this->ipcr('draft');
        $this->cycle->update(['planning_enabled' => true]);
        $plan = $report->commitmentPlan()->create(['evaluation_cycle_id' => $this->cycle->id,
            'office_id' => $this->office->id, 'employee_id' => $this->employee->id,
            'prepared_by' => $this->employee->id, 'reviewer_id' => $this->admin->id, 'state' => 'approved',
            'revision' => 2, 'level' => 'ipcr']);
        $root = $this->campus->commitmentPlan()->create(['evaluation_cycle_id' => $this->cycle->id,
            'office_id' => $this->campus->office_id, 'prepared_by' => $this->planner->id, 'reviewer_id' => $this->admin->id,
            'state' => 'approved', 'revision' => 1, 'level' => 'opcr']);
        $base = ['quantity' => 4, 'unit' => 'sessions', 'weight' => 40, 'measurement' => 'count'];
        $parent = $this->target($this->campus);
        $parent->update([...$base, 'commitment_plan_id' => $root->id, 'plan_revision' => 1, 'root_target_id' => $parent->id]);
        foreach ([1, 2] as $revision) {
            $line = $this->target($report);
            $line->update([...$base, 'commitment_plan_id' => $plan->id, 'plan_revision' => $revision,
                'root_target_id' => $parent->id, 'parent_target_id' => $parent->id]);
        }
        PlanningOutput::create(['performance_target_id' => $line->id, 'root_target_id' => $parent->id,
            'reference' => 'A', 'details' => 'Two sessions', 'quantity' => 2, 'submitted_by' => $this->employee->id,
            'evidence' => [], 'validated_at' => now()]);
        $this->patch(route('evaluation-cycles.close', $this->cycle))->assertRedirect();
        $this->assertNull(PeriodTargetBalance::sole()->next_cycle_id);
        $next = $this->next(true);
        $row = PeriodTargetBalance::sole();
        $this->assertSame($next->id, $row->next_cycle_id);
        $this->assertEquals(2, $row->details['remaining']);
        $this->assertEquals(20, $row->details['weight_remaining']);
        $this->assertEquals(20, $row->details['weight_done']);
        $this->assertEquals(40, $line->fresh()->weight);
        $this->assertDatabaseCount('evaluations', 0);
        $this->assertDatabaseCount('planning_outputs', 1);
        $this->assertDatabaseCount('period_pcr_archives', 0);
        $this->actingAs($this->employee)->get('/planning')->assertOk()->assertSee('2 sessions remaining');
        $this->get('/dashboard')->assertOk()->assertSee('View remaining work');
        $this->post(route('planning.carry-forward', $row))->assertForbidden();
        $this->actingAs($this->planner);
        $this->post(route('planning.carry-forward', $row))->assertRedirect();
        $this->post(route('planning.carry-forward', $row))->assertRedirect();
        $draft = TargetDocumentDraft::sole();
        $this->assertEquals(2, $draft->proposal['target_value']);
        $this->assertSame('2027-12-31', $draft->proposal['deadline']);
        $this->get(route('target-drafts.review', $draft))->assertOk()->assertSee('Review remaining work');
        $this->assertDatabaseCount('performance_targets', 3);
    }

    public function test_creation_carries_forward_only_unfinished_personal_allocations_and_excludes_projections(): void
    {
        $peer = User::factory()->create(['office_id' => $this->office->id])->assignRole('Employee');
        $target = OfficeTarget::create(['title' => 'Inspection', 'target_value' => 6, 'unit_of_measure' => 'sites',
            'weight' => 30, 'deadline' => '2027-06-30', 'priority' => 'medium', 'created_by' => $this->planner->id,
            'success_indicator' => 'Inspect sites', 'evaluation_cycle_id' => $this->cycle->id]);
        $target->offices()->attach($this->office->id, ['allocated_target_value' => 6]);
        $target->assignedEmployees()->attach($this->employee->id, ['allocated_target_value' => 4, 'assigned_by' => $this->planner->id, 'completed_value' => 1]);
        $target->assignedEmployees()->attach($peer->id, ['allocated_target_value' => 2, 'assigned_by' => $this->planner->id, 'completed_at' => now()]);
        $projection = $target->replicate();
        $projection->forceFill(['performance_target_id' => $this->target($this->campus, 4)->id])->save();
        $projection->assignedEmployees()->attach($peer->id, ['assigned_by' => $this->planner->id]);
        $this->post(route('evaluation-cycles.store'), ['year' => 2027, 'semester' => EvaluationCycle::SECOND_SEMESTER])->assertRedirect();
        $balance = PeriodTargetBalance::sole();
        $this->assertSame($this->employee->id, $balance->user_id);
        $this->assertEquals(3, $balance->details['remaining']);
        $this->assertEmpty(PeriodTargetBalance::listing($peer)->get());
        $this->post(route('planning.carry-forward', $balance))->assertRedirect();
        $this->get(route('target-drafts.review', $balance->fresh()->draft_id))->assertOk()->assertSee('Inspection');
        $this->assertDatabaseCount('period_pcr_archives', 1);
    }

    public function test_percentage_standard_stays_whole_and_completed_or_excess_counts_do_not_return(): void
    {
        foreach ([['%', 95, 90], ['sessions', 4, 4], ['records', 4, 6]] as [$unit, $required, $done]) {
            $target = OfficeTarget::create(['title' => 'Service delivery', 'target_value' => $required, 'unit_of_measure' => $unit,
                'weight' => 30, 'deadline' => '2027-06-30', 'priority' => 'medium', 'created_by' => $this->planner->id,
                'success_indicator' => 'Meet service standard', 'evaluation_cycle_id' => $this->cycle->id]);
            $target->offices()->attach($this->office->id, ['allocated_target_value' => $required]);
            $target->assignedEmployees()->attach($this->employee->id, ['allocated_target_value' => $required,
                'assigned_by' => $this->planner->id, 'completed_value' => $done]);
        }
        $this->next();
        $balance = PeriodTargetBalance::sole();
        $this->assertSame('rate', $balance->details['kind']);
        $this->assertEquals(95, $balance->details['quantity']);
        $this->assertNull($balance->details['weight_remaining']);
        $this->post(route('planning.carry-forward', $balance))->assertRedirect();
        $this->assertEquals(95, $balance->refresh()->draft->proposal['target_value']);
    }

    public function test_archived_individual_target_does_not_include_an_unrelated_assignment(): void
    {
        $person = $this->ipcr();
        foreach (['Approved assignment', 'Unrelated unfinished assignment'] as $title) {
            $target = OfficeTarget::create(['title' => $title, 'target_value' => 2, 'unit_of_measure' => 'sessions',
                'weight' => 50, 'deadline' => '2027-06-30', 'priority' => 'medium', 'created_by' => $this->planner->id,
                'success_indicator' => $title, 'evaluation_cycle_id' => $this->cycle->id]);
            $target->offices()->attach($this->office->id, ['allocated_target_value' => 2]);
            $target->assignedEmployees()->attach($this->employee->id, ['allocated_target_value' => 2,
                'assigned_by' => $this->planner->id]);
            if (! $person->office_target_id) {
                $person->update(['office_target_id' => $target->id, 'average_rating' => 4]);
            }
        }
        $this->next();
        $this->get(route('archived-reports.show', PeriodPcrArchive::sole()))->assertOk()
            ->assertSee('Approved assignment')->assertDontSee('Unrelated unfinished assignment');
    }

    public function test_final_labels_follow_the_bor_table_while_preserving_target_labels_and_scores(): void
    {
        foreach ([[1.49,'Poor'], [1.5,'Unsatisfactory'], [2.50,'Unsatisfactory'], [2.51,'Satisfactory'],
            [3.49,'Satisfactory'], [3.5,'Very Satisfactory'], [4.5,'Very Satisfactory'], [4.51,'Outstanding'], [5,'Outstanding']] as [$value, $label]) {
            $this->assertSame($label, Evaluation::finalAdjectivalRating($value));
        }
        $this->assertSame('Outstanding', Evaluation::adjectivalRating(4.5));
        $report = $this->ipcr();
        $report->update(['average_rating' => 4.50]);
        $hr = User::factory()->create()->assignRole('HR');
        $this->actingAs($hr)->get(route('dashboard'))->assertOk()->assertSee('Very Satisfactory');
        $this->assertEquals(4.5, $report->fresh()->average_rating);
    }
}
