<?php

namespace Tests\Feature;

use App\Models\{Accomplishment, Evaluation, EvaluationCycle, Ipcr, Mov, Office, OfficeTarget, Opcr, PerformanceTarget, PlanningOutput, ReportGeneration, TargetMov, User};
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http, Storage};
use Tests\TestCase;

class AccomplishmentMonitorTest extends TestCase
{
    use RefreshDatabase;

    private Office $campus;
    private Office $division;
    private Office $unit;
    private EvaluationCycle $cycle;
    private User $admin;
    private User $employee;
    private User $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->seed(RoleSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Administrator');
        $this->planner = User::factory()->create()->assignRole('Planning Officer');
        $this->campus = $this->office('Campus Director');
        $this->division = $this->office('Division Head', $this->campus);
        $this->unit = $this->office('Unit Head', $this->division);
        $this->employee = User::factory()->create(['office_id' => $this->unit->id])->assignRole('Employee');
        $this->cycle = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::FIRST_SEMESTER,
            'status' => 'open', 'planning_enabled' => true]);
    }

    private function office(string $role, ?Office $parent = null): Office
    {
        $office = Office::factory()->activeForCampus()->create(['parent_office_id' => $parent?->id]);
        $head = User::factory()->create(['office_id' => $office->id])->assignRole($role);
        $office->update(['head_id' => $head->id]);

        return $office;
    }

    private function planLine(): PerformanceTarget
    {
        $campus = Opcr::factoryLike()->create(['office' => $this->campus, 'evaluation_cycle' => $this->cycle]);
        $report = Ipcr::create(['title' => 'Service', 'employee_id' => $this->employee->id,
            'prepared_by' => $this->employee->id, 'office_id' => $this->unit->id, 'status' => 'approved']);
        $base = ['evaluation_cycle_id' => $this->cycle->id, 'prepared_by' => $this->planner->id,
            'reviewer_id' => $this->admin->id, 'state' => 'approved', 'revision' => 1];
        $parent = $campus->commitmentPlan()->create([...$base, 'level' => 'opcr', 'office_id' => $this->campus->id]);
        $plan = $report->commitmentPlan()->create([...$base, 'level' => 'ipcr', 'office_id' => $this->unit->id,
            'employee_id' => $this->employee->id, 'parent_id' => $parent->id]);
        $attributes = ['plan_revision' => 1, 'quantity' => 10, 'measurement' => 'count', 'unit' => 'requests'];
        $root = PerformanceTarget::factoryLike()->create(['targetable' => $campus, 'target' => 'Delegated campus line']);
        $root->update([...$attributes, 'commitment_plan_id' => $parent->id, 'root_target_id' => $root->id]);
        $line = PerformanceTarget::factoryLike()->create(['targetable' => $report, 'target' => 'Help desk requests']);
        $line->update([...$attributes, 'commitment_plan_id' => $plan->id, 'root_target_id' => $root->id, 'parent_target_id' => $root->id]);
        $this->assignment($this->employee, 6)->forceFill(['performance_target_id' => $root->id])->save();

        return $line;
    }

    private function assignment(User $person, ?int $done = null, string $title = 'Schedule events'): OfficeTarget
    {
        $target = OfficeTarget::create(['title' => $title, 'success_indicator' => 'Hold events', 'target_value' => 6,
            'unit_of_measure' => 'events', 'weight' => 30, 'deadline' => now()->subDay(), 'priority' => 'medium',
            'created_by' => $this->planner->id, 'evaluation_cycle_id' => $this->cycle->id]);
        $target->offices()->attach($person->office_id, ['allocated_target_value' => 6]);
        $target->assignedEmployees()->attach($person->id, ['assigned_by' => $this->planner->id,
            'allocated_target_value' => 6, 'completed_value' => $done, 'accepted_at' => now()]);

        return $target;
    }

    public function test_my_targets_guides_the_owner_from_agreement_to_the_exact_upload_and_respects_report_locks(): void
    {
        $line = $this->planLine();
        $plan = $line->plan;
        $plan->update(['approval_method' => 'planning_officer_assignment']);
        $plan->report->update(['status' => 'draft']);
        $page = route('my-targets.index');
        $upload = route('planning.show', [$plan, 'upload' => $line->id]).'#mov-'.$line->id;
        $this->actingAs($this->employee)->get($page)->assertOk()->assertSee('My Assigned Targets')
            ->assertSee('Help desk requests')->assertDontSee('Schedule events')
            ->assertSee(route('planning.show', $plan).'#accept-targets', false)->assertDontSee($upload, false);
        $this->get(route('planning.show', $plan))->assertOk()->assertSee('id="accept-targets"', false);
        $this->post(route('planning.transition', [$plan, 'agree']), ['confirmed' => 1])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($page)->assertOk()->assertSee($upload, false)->assertDontSee('Review and accept');
        $this->assertStringContainsString($upload, $this->getJson('/api/my-targets')->assertOk()->json('html'));
        $this->assertMatchesRegularExpression('/<details id="mov-'.$line->id.'"[^>]*\sopen\s*>/',
            $this->get($upload)->assertOk()->getContent());

        $plan->report->update(['status' => 'submitted']);
        $this->get($page)->assertOk()->assertSee('Help desk requests')->assertDontSee($upload, false);
        $plan->report->forceFill(['status' => 'returned',
            'target_context' => json_encode(['correction' => ['type' => 'wording']])])->save();
        $this->get($page)->assertOk()->assertSee('Correct wording')->assertSee('#report-correction')
            ->assertDontSee($upload, false);
    }

    public function test_my_targets_keeps_team_monitors_separate_from_their_own_work(): void
    {
        $this->planLine();
        foreach ([$this->admin, $this->planner, $this->unit->head, $this->division->head, $this->campus->head,
            $this->office('HR', $this->division)->head, $this->office('HR Head', $this->division)->head] as $viewer) {
            $this->actingAs($viewer)->get('/my-targets')->assertOk()->assertSee('My Assigned Targets')
                ->assertDontSee('Help desk requests');
        }
        $this->actingAs($this->campus->head)->get('/my-targets')->assertSee('Delegated campus line')
            ->assertSee('Assigned to your team')->assertDontSee('Upload MOV for Delegated campus line');
        $this->actingAs($this->planner)->get('/evaluations')->assertOk()
            ->assertSee('Quality')->assertSee('Timeliness')->assertSee('My Assigned Targets');
    }

    public function test_another_appointment_does_not_inherit_primary_plans_or_office_assignments(): void
    {
        $line = $this->planLine();
        $line->plan->update(['reviewer_id' => $this->employee->id]);
        $assignment = $this->assignment($this->employee, 2, 'Primary event allocation');
        $other = $this->office('Unit Head', $this->division);
        $this->employee->secondaryOfficeAppointment()->create([
            'office_id' => $other->id, 'role_id' => $other->head->roles->sole()->id,
        ]);
        $this->actingAs($this->employee)->get('/dashboard')->assertOk()
            ->assertSee('Help desk requests')->assertSee('Primary event allocation');
        $this->post(route('office-appointment.update'), ['secondary' => 1])->assertRedirect(route('dashboard'));
        $this->get('/dashboard')->assertOk()->assertDontSee('Help desk requests')->assertDontSee('Primary event allocation')
            ->assertViewHas('monitor', fn ($monitor) => $monitor['rows']->isEmpty());
        $this->get('/my-targets')->assertOk()->assertDontSee('Help desk requests')->assertDontSee('Primary event allocation');
        $this->get('/planning')->assertOk()->assertDontSee('Primary event allocation');
        $this->get(route('office-targets.index'))->assertOk()->assertDontSee('Primary event allocation');
        $this->get(route('office-targets.show', $assignment))->assertForbidden();
    }

    public function test_legacy_office_assignments_link_only_the_active_recipient_to_mov_upload(): void
    {
        $this->cycle->update(['planning_enabled' => false]);
        $target = $this->assignment($this->employee);
        $this->assignment($this->unit->head, null, 'Head tasks');
        $link = route('movs.create', ['office_target_id' => $target->id]);
        $this->actingAs($this->employee)->get('/my-targets')->assertOk()->assertSee('Schedule events')
            ->assertDontSee('Head tasks')->assertSee($link, false);
        $this->get($link)->assertOk();
        $target->assignedEmployees()->updateExistingPivot($this->employee->id, ['accepted_at' => null]);
        $this->get('/my-targets')->assertOk()->assertSee('Review and accept')->assertDontSee($link, false);
        $this->actingAs($this->unit->head)->get('/my-targets')->assertOk()->assertDontSee('Schedule events')
            ->assertSee('Head tasks');
    }

    public function test_dashboard_reports_and_validates_cumulative_work_once_per_level_and_scopes_history(): void
    {
        $line = $this->planLine();
        $plan = $line->plan;
        $engine = app(\App\Services\CommitmentPlanning::class);
        $engine->event($plan, $this->planner, 'Assignment approved by Planning Officer', ['target_ids' => [$line->id]]);
        $engine->event($plan, $this->employee, 'Employee agreed');
        foreach ([3, 12] as $n) {
            $output = PlanningOutput::create(['performance_target_id' => $line->id, 'root_target_id' => $line->root_target_id,
                'reference' => "Output $n", 'details' => 'Private statement', 'quantity' => $n, 'submission_mode' => 'cumulative',
                'submitted_by' => $this->employee->id, 'validated_at' => $n === 3 ? now() : null,
                'evidence' => ['name' => 'private.png', 'path' => 'private/only']]);
            $engine->event($plan, $this->employee, 'Output reported', ['output_id' => $output->id]);
            if ($n === 3) $engine->event($plan, $this->admin, 'Output validated', ['output_id' => $output->id]);
        }
        $plan->report->statusHistories()->create(['acted_by' => $this->employee->id, 'from_status' => 'draft',
            'to_status' => 'submitted', 'remarks' => 'Private remarks']);
        $plan->report->statusHistories()->create(['acted_by' => $this->admin->id, 'from_status' => 'submitted',
            'to_status' => 'returned', 'remarks' => \App\Services\ReportCorrection::REASONS['mov'].' — Private remarks']);
        $plan->report->statusHistories()->create(['acted_by' => $this->employee->id, 'from_status' => 'returned', 'to_status' => 'resubmitted']);
        $engine->event($plan, $this->admin, \App\Services\PcrDecisions::APPROVED, ['target_id' => $line->id]);
        $plan->report->statusHistories()->create(['acted_by' => $this->admin->id, 'from_status' => 'submitted', 'to_status' => 'approved']);
        foreach ([$this->employee, $this->unit->head, $this->division->head, $this->campus->head, $this->planner, $this->admin] as $viewer) {
            $page = $this->actingAs($viewer)->get('/dashboard')->assertOk()
                ->assertSee('Help desk requests')->assertSee('120%')->assertSee('30%')->assertSee('Exceeded')
                ->assertSee('Targets assigned')->assertSee('Targets accepted')->assertSee('Accomplishment submitted with MOV')
                ->assertSee('MOV validated')->assertSee('PCR submitted')->assertSee('Target approved and rated')->assertSee('PCR approved')
                ->assertSee('PCR returned for MOV revision')->assertSee('PCR resubmitted')
                ->assertDontSee('Private statement')->assertDontSee('private.png')->assertDontSee('Private remarks');
            $levels = $page->viewData('monitor')['levels'];
            $this->assertSame(1, $levels['IPCR']['count']);
            $this->assertEquals(100, $levels['IPCR']['reported']);
            $this->assertEquals(30, $levels['IPCR']['validated']);
            if ($viewer->is($this->employee)) {
                $this->assertCount(1, $levels);
                $this->assertSame(1, $page->viewData('personalDashboard')['accomplishedTargets']);
                $this->assertSame(1, $page->viewData('personalDashboard')['assignedTargets']);
            }
            if ($viewer->is($this->campus->head)) $this->assertEquals(30, $levels['OPCR']['validated']);
        }
        $output->update(['validated_at' => now(), 'validated_by' => $this->admin->id]);
        $this->actingAs($this->employee)->getJson('/api/dashboard')->assertOk()->assertSee('120%')->assertDontSee('30%');
        $outsider = User::factory()->create(['office_id' => $this->unit->id])->assignRole('Employee');
        $this->actingAs($outsider)->get('/dashboard?level=IPCR')->assertOk()
            ->assertDontSee('Help desk requests')->assertDontSee('Target approved and rated');
        $this->cycle->update(['status' => 'closed']);
        $this->actingAs($this->admin)->get('/dashboard')->assertOk()->assertDontSee('Help desk requests')->assertDontSee('MOV validated');
    }

    public function test_hr_dashboard_shows_submission_and_completion_without_exposing_mov_or_working_scores(): void
    {
        $line = $this->planLine();
        $line->plan->report->update(['status' => 'submitted']);
        $hr = User::factory()->create(['office_id' => $this->campus->id])->assignRole('HR');
        PlanningOutput::create(['performance_target_id' => $line->id, 'root_target_id' => $line->root_target_id,
            'reference' => 'Helpdesk', 'details' => 'Private evidence statement', 'quantity' => 7,
            'submitted_by' => $this->employee->id, 'evidence' => ['name' => 'sensitive.png', 'path' => 'hidden-path']]);
        $this->actingAs($hr)->get('/dashboard')->assertOk()->assertSee('IPCR submission')
            ->assertSee('Submitted')->assertSee('70%')->assertSee('Pending')->assertDontSee('sensitive.png')
            ->assertDontSee('Help desk requests')->assertDontSee('Private evidence statement');
        $this->cycle->update(['multi_campus_enabled' => true]);
        $this->get('/dashboard')->assertOk()->assertDontSee('70%');
    }

    public function test_dashboard_uses_rate_denominators_and_excess_cannot_offset_unfinished_work(): void
    {
        $line = $this->planLine();
        $rate = $line->replicate();
        $rate->fill(['measurement' => 'rate', 'quantity' => 80, 'unit' => '%', 'target' => 'On time rate'])->save();
        $pending = $line->replicate();
        $pending->fill(['target' => 'Outstanding work'])->save();
        $manual = $line->replicate();
        $manual->fill(['measurement' => 'manual', 'target' => 'Describe results'])->save();
        foreach ([[$line, 17, null, null], [$rate, 1, 1, 2], [$rate, 1, 2, 8]] as [$target, $quantity, $n, $d]) {
            PlanningOutput::create(['performance_target_id' => $target->id, 'root_target_id' => $line->root_target_id,
                'reference' => 'Activity '.$n, 'details' => 'Service', 'quantity' => $quantity, 'numerator' => $n, 'denominator' => $d,
                'submitted_by' => $this->employee->id, 'validated_at' => now(), 'evidence' => []]);
        }
        $page = $this->actingAs($this->employee)->get('/dashboard')->assertOk()
            ->assertSee('37.5%')->assertSee('170%')->assertSee('Manual review')->assertSee('Outstanding work');
        $summary = $page->viewData('monitor')['levels']['IPCR'];
        $this->assertSame(3, $summary['measured']);
        $this->assertEqualsWithDelta(137.5 / 3, $summary['reported'], 0.001);
        $this->get('/dashboard?level=IPCR&stage=Exceeded')->assertOk()->assertSee('Help desk requests')->assertDontSee('Outstanding work');
    }

    public function test_commitment_mov_appears_automatically_and_only_once_for_recipient_and_authorized_heads(): void
    {
        $line = $this->planLine();
        $page = $this->actingAs($this->employee)->get('/accomplishments')->assertOk();
        $this->assertEquals(1, $page->viewData('counts')['pending']);
        foreach ([3, 12] as $quantity) {
            $output = PlanningOutput::create(['performance_target_id' => $line->id, 'root_target_id' => $line->root_target_id,
                'reference' => "ref-$quantity", 'details' => 'Documented resolution', 'quantity' => $quantity,
                'submission_mode' => 'cumulative', 'submitted_by' => $this->employee->id, 'validated_at' => $quantity === 3 ? now() : null,
                'evidence' => ['name' => "log-$quantity.png", 'path' => 'internal/image',
                    'attachments' => [['name' => "proof-$quantity.png", 'path' => 'internal/attachment']]]]);
        }
        $output->analysis()->create(['status' => 'completed', 'statement' => 'Twelve distinct requests',
            'findings' => ['supported' => true, 'verified_completed_value' => 12]]);
        Evaluation::create(['employee_id' => $this->employee->id, 'performance_target_id' => $line->id,
            'rated_by' => $this->admin->id, 'rating' => 4.5, 'computed_rating' => 0.9, 'adjectival_rating' => 'Outstanding']);
        foreach ([$this->employee, $this->unit->head, $this->division->head, $this->campus->head, $this->planner, $this->admin] as $viewer) {
            $response = $this->actingAs($viewer)->get('/accomplishments')->assertOk()->assertSee('Help desk requests')
                ->assertSee('120%')->assertSee('12 requests')->assertSee('3 requests')->assertSee('Twelve distinct requests')
                ->assertSee('proof-12.png')->assertSee('Rating 4.50')->assertDontSee('internal/attachment')
                ->assertDontSee('Delegated campus line')->assertDontSee('Schedule events');
            $this->assertSame(1, $response->viewData('counts')['all']);
            $this->assertSame(1, $response->viewData('counts')['exceeded']);
        }
        $this->assertDatabaseCount('accomplishments', 0);
        $this->assertDatabaseCount('planning_outputs', 2);
        $outsider = User::factory()->create(['office_id' => $this->unit->id])->assignRole('Employee');
        $this->actingAs($outsider)->get('/accomplishments')->assertOk()->assertDontSee('Help desk requests')
            ->assertDontSee('Twelve distinct requests')->assertDontSee('proof-12.png');
    }

    public function test_office_file_batches_ratings_report_filter_and_read_only_admin(): void
    {
        $target = $this->assignment($this->employee, 3);
        $this->assignment($this->employee, 6, 'Completed work');
        $this->assignment($this->employee, null, 'Unstarted work');
        $person = User::factory()->create(['office_id' => $this->unit->id])->assignRole('Employee');
        $this->assignment($person, 8, 'Another assignment');
        foreach (['attendance.jpg', 'photos.jpg'] as $i => $name) {
            $file = TargetMov::create(['office_target_id' => $target->id, 'office_id' => $this->unit->id,
                'user_id' => $this->employee->id, 'path' => "mov/$name", 'original_name' => $name,
                'accomplishment' => 'Three events held', 'submission_context' => ['batch_id' => 'batch']]);
            Storage::disk('local')->put($file->path, 'sample');
            if (! $i) $file->analysis()->create(['status' => 'completed', 'statement' => 'Three supported events']);
        }
        $page = $this->actingAs($this->admin)->get('/accomplishments')->assertOk()
            ->assertSee('Generate Accomplishment Report')->assertDontSee('Submit Accomplishment')
            ->assertSee('Three supported events')->assertSee('attendance.jpg')->assertSee('photos.jpg');
        $this->assertSame(['all' => 4, 'completed' => 1, 'progress' => 1, 'pending' => 1,
            'exceeded' => 1, 'rated' => 0, 'overdue' => 2], $page->viewData('counts'));
        $this->get(route('target-movs.download', $file))->assertDownload('photos.jpg');
        $this->get('/accomplishments/create')->assertForbidden();
        $this->get('/accomplishments?status=overdue')->assertOk()->assertSee('Unstarted work')->assertDontSee('Completed work');
        $this->get('/accomplishments?q=schedule')->assertOk()->assertSee('50%')->assertDontSee('Unstarted work');
        $pdf = $this->get('/accomplishments/pdf?status=progress')->assertOk()->assertDownload();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertCount(1, ReportGeneration::sole()->record_ids);
        $this->actingAs($person)->get('/accomplishments')->assertOk()->assertDontSee('Three supported events')->assertDontSee('attendance.jpg');
        $this->get(route('target-movs.download', $file))->assertForbidden();
        $this->get('/accomplishments/pdf?q=schedule')->assertOk();
        $this->assertSame([], ReportGeneration::latest('id')->first()->record_ids);
    }

    public function test_legacy_progress_and_files_are_scoped_even_on_direct_urls_and_other_periods(): void
    {
        $past = EvaluationCycle::create(['year' => 2026, 'semester' => EvaluationCycle::FIRST_SEMESTER, 'status' => 'closed']);
        $opcr = Opcr::factoryLike()->create(['evaluation_cycle' => $past, 'office' => $this->unit]);
        $line = PerformanceTarget::factoryLike()->create(['targetable' => $opcr, 'target' => 'Archived report line']);
        $entry = Accomplishment::factoryLike()->create(['performance_target' => $line, 'submitted_by_user' => $this->unit->head]);
        $mov = Mov::create(['performance_target_id' => $line->id, 'uploaded_by' => $this->unit->head_id,
            'title' => 'Results', 'original_name' => 'results.pdf', 'file_path' => 'vault/results.pdf',
            'extension' => 'pdf', 'mime_type' => 'application/pdf', 'file_size' => 12]);
        $this->actingAs($this->division->head)->get('/accomplishments')->assertOk()->assertDontSee('Archived report line');
        $this->get('/accomplishments?period='.$past->id)->assertOk()->assertSee('Archived report line')->assertSee('results.pdf');
        $this->actingAs($this->employee)->get('/accomplishments?period=all')->assertDontSee('Archived report line');
        $this->get(route('accomplishments.show', $entry))->assertNotFound();
        $this->get(route('accomplishments.edit', $entry))->assertForbidden();
        $this->patch(route('accomplishments.update', $entry), ['performance_target_id' => $line->id, 'details' => 'Other', 'completion_percentage' => 70])->assertForbidden();
        $this->get(route('movs.download', $mov))->assertForbidden();
        $this->assertSame($entry->details, $entry->fresh()->details);
    }

    public function test_hr_has_personal_access_and_an_hr_head_monitors_only_their_branch(): void
    {
        $this->cycle->update(['planning_enabled' => false]);
        $hrOffice = $this->office('HR Head', $this->campus);
        $hr = User::factory()->create(['office_id' => $hrOffice->id])->assignRole('HR');
        $hrTarget = $this->assignment($hr, 2, 'Run HR training');
        $other = $this->assignment($this->employee, 5, 'Private unit target');
        $this->actingAs($hr)->get('/accomplishments')->assertOk()->assertSee('Run HR training')->assertDontSee('Private unit target');
        $this->get(route('office-targets.show', $hrTarget))->assertOk();
        $this->get(route('office-targets.show', $other))->assertForbidden();
        $this->actingAs($hrOffice->head)->get('/accomplishments')->assertOk()->assertSee('Run HR training')->assertDontSee('Private unit target');
        $this->actingAs($this->division->head)->get('/accomplishments')->assertOk()->assertSee('Private unit target')->assertDontSee('Run HR training');
        $this->actingAs($this->campus->head)->get('/accomplishments')->assertOk()->assertSee('Private unit target')->assertSee('Run HR training');
    }

    public function test_secondary_assignment_is_scoped_to_active_office_and_rate_uses_cases(): void
    {
        $line = $this->planLine();
        $line->update(['measurement' => 'rate', 'quantity' => 80, 'unit' => '%']);
        $other = $this->office('Unit Head', $this->division);
        $role = $this->employee->roles()->sole();
        $this->employee->secondaryOfficeAppointment()->create(['office_id' => $other->id, 'role_id' => $role->id]);
        $line->plan->update(['office_id' => $other->id]);
        PlanningOutput::create(['performance_target_id' => $line->id, 'root_target_id' => $line->root_target_id,
            'reference' => 'R', 'details' => 'Four of five', 'quantity' => 1, 'numerator' => 4,
            'denominator' => 5, 'submitted_by' => $this->employee->id, 'evidence' => []]);
        $this->actingAs($this->employee)->get('/accomplishments')->assertOk()->assertDontSee('Help desk requests');
        $this->get('/dashboard')->assertOk()->assertDontSee('Help desk requests');
        $this->get('/my-targets')->assertOk()->assertDontSee('Help desk requests');
        $this->withSession(['use_secondary_office' => [$other->id, $role->id]])->get('/accomplishments')
            ->assertOk()->assertSee('Help desk requests')->assertSee('80% / 80%')->assertSee('100%');
        $this->get('/my-targets')->assertOk()->assertSee('Help desk requests')->assertSee('80% / 80%');
        $this->get('/dashboard')->assertOk()->assertSee('Help desk requests')->assertSee('100%');
    }
}
