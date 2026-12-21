<?php

namespace Tests\Feature;

use App\Models\{CommitmentPlan, Dpcr, EvaluationCycle, Ipcr, Office, OfficeTarget, Opcr, PerformanceTarget, Upcr, User};
use App\Notifications\DeadlineReminderNotification;
use App\Services\TargetDeadlines;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesSupportedReportMov;
use Tests\TestCase;

class TargetDeadlineTest extends TestCase
{
    use CreatesSupportedReportMov, RefreshDatabase;

    private Office $office;
    private User $planner;
    private User $staff;
    private Opcr $opcr;
    private Upcr $upcr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-01-01 16:01:00 UTC')); // Jan 2 in Hinunangan.
        $this->seed(RoleSeeder::class);
        $this->office = Office::factory()->create(['campus' => 6, 'is_active' => true]);
        $this->planner = $this->person('Planning Officer');
        $this->staff = $this->person('Employee');
        $cycle = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::FIRST_SEMESTER,
            'status' => 'open', 'opened_at' => now()]);
        $this->opcr = Opcr::factoryLike()->create(['evaluation_cycle' => $cycle, 'prepared_by_user' => $this->planner]);
        $divisionHead = $this->person('Division Head');
        $dpcr = Dpcr::factoryLike()->create(['opcr' => $this->opcr, 'employee' => $divisionHead, 'prepared_by_user' => $divisionHead]);
        $this->upcr = Upcr::factoryLike()->create(['dpcr' => $dpcr]);
    }

    private function person(string $role): User
    {
        return User::factory()->create(['office_id' => $this->office->id])->assignRole($role);
    }

    private function ipcr(User $owner): Ipcr
    {
        return Ipcr::factoryLike()->create(['employee' => $owner, 'prepared_by_user' => $owner, 'upcr' => $this->upcr]);
    }

    private function line($report, string $title, string $date = '2027-01-04'): PerformanceTarget
    {
        return PerformanceTarget::factoryLike()->create(['created_by_user' => $this->planner,
            'targetable' => $report, 'target' => $title, 'deadline' => $date]);
    }

    private function assignment(): OfficeTarget
    {
        $target = OfficeTarget::create(['title' => 'Maintenance log', 'success_indicator' => 'Log one check',
            'target_value' => 1, 'unit_of_measure' => 'check', 'weight' => 10, 'deadline' => '2027-01-03',
            'priority' => 'medium', 'evaluation_cycle_id' => $this->opcr->evaluation_cycle_id, 'created_by' => $this->planner->id]);
        $target->offices()->attach($this->office->id, ['allocated_target_value' => 1]);
        $target->assignedEmployees()->attach($this->staff->id, ['assigned_by' => $this->planner->id, 'allocated_target_value' => 1]);

        return $target;
    }

    public function test_calendar_window_is_inclusive_in_manila_and_only_the_owner_sees_the_warning(): void
    {
        $report = $this->ipcr($this->staff);
        foreach ([1, 2, 3, 9, 10] as $day) {
            $this->line($report, "Target on day $day", sprintf('2027-01-%02d', $day));
        }
        $this->line($report, '<script>unsafe()</script>');
        $this->actingAs($this->staff)->get('/dashboard')->assertOk()
            ->assertSeeInOrder(['Overdue by 1 day', 'Due today', 'Due tomorrow', 'Due in 7 days'])
            ->assertSee('Target on day 9')->assertDontSee('Target on day 10')
            ->assertSee('<script>unsafe()</script>')->assertDontSee('<script>unsafe()</script>', false)
            ->assertSee(route('ipcrs.show', $report));
        $this->get('/reports')->assertOk()->assertSee('Targets to submit for approval (5)');
        $this->actingAs($this->planner)->get('/dashboard')->assertOk()->assertDontSee('Targets to submit for approval');
        $this->opcr->evaluationCycle->update(['status' => 'closed']);
        $this->assertEmpty(app(TargetDeadlines::class)->pending($this->staff));
    }

    public function test_all_roles_are_covered_without_sending_target_details_to_peers(): void
    {
        $roles = ['Administrator', 'Planning Officer', 'HR', 'HR Head', 'HRM Office II', 'Campus Director',
            'Supervisor', 'Division Head', 'Unit Head', 'Employee'];
        $users = [];
        foreach ($roles as $role) {
            $user = $users[] = $this->person($role);
            $this->line($this->ipcr($user), "Private target $user->id.");
            $this->actingAs($user)->get('/dashboard')->assertOk()->assertSee('Targets to submit for approval (1)')
                ->assertSee("Private target $user->id.");
        }
        auth()->forgetGuards();
        $this->artisan('spms:send-deadline-reminders --days=1')->expectsOutput('0 deadline reminder notification(s) sent.')->assertSuccessful();
        $this->artisan('spms:send-deadline-reminders')->expectsOutput('10 deadline reminder notification(s) sent.')->assertSuccessful();
        $this->artisan('spms:send-deadline-reminders')->expectsOutput('0 deadline reminder notification(s) sent.')->assertSuccessful();
        foreach ($users as $user) {
            $this->assertStringContainsString("Private target $user->id.", $user->notifications()->sole()->data['message']);
        }
        $this->assertEmpty($this->planner->notifications);
    }

    public function test_assigned_target_without_a_form_and_completed_work_stay_visible_until_individual_submission(): void
    {
        $target = $this->assignment();
        $peer = $this->person('Employee');
        $target->assignedEmployees()->attach($peer->id, ['assigned_by' => $this->planner->id]);
        $this->ipcr($peer)->update(['office_target_id' => $target->id, 'status' => 'submitted']);
        $service = app(TargetDeadlines::class);
        $this->assertEmpty($service->pending($peer));
        $this->assertSame(route('office-targets.show', $target), $service->pending($this->staff)->sole()['url']);
        $this->actingAs($this->staff)->get(route('office-targets.show', $target))->assertOk()->assertSee('Due tomorrow');
        $target->assignedEmployees()->updateExistingPivot($this->staff->id, ['completed_at' => now(), 'accepted_at' => now()]);
        $report = $this->ipcr($this->staff);
        $report->update(['office_target_id' => $target->id]);
        $this->assertSame(route('ipcrs.show', $report), $service->pending($this->staff)->sole()['url']);
        foreach (['submitted', 'resubmitted', 'approved'] as $status) {
            $report->update(['status' => $status]);
            $this->assertEmpty($service->pending($this->staff));
        }
        $report->update(['status' => 'returned']);
        $this->assertSame('Returned for correction', $service->pending($this->staff)->sole()['state']);
        $target->evaluationCycle->update(['status' => 'closed']);
        $this->assertEmpty($service->pending($this->staff));
    }

    public function test_only_current_lines_are_reminded_and_planning_approval_is_not_final_submission(): void
    {
        $report = $this->ipcr($this->staff);
        $plan = CommitmentPlan::create(['report_type' => Ipcr::class, 'report_id' => $report->id,
            'evaluation_cycle_id' => $this->opcr->evaluation_cycle_id, 'level' => 'ipcr', 'office_id' => $this->office->id,
            'employee_id' => $this->staff->id, 'prepared_by' => $this->staff->id, 'reviewer_id' => $this->planner->id,
            'state' => 'draft', 'revision' => 2]);
        foreach ([1, 2] as $revision) {
            $line = $this->line($report, "Revision $revision");
            $line->update(['commitment_plan_id' => $plan->id, 'plan_revision' => $revision]);
        }
        $this->assignment()->forceFill(['performance_target_id' => $line->id])->save();
        $service = app(TargetDeadlines::class);
        $this->assertSame('Revision 2', $service->pending($this->staff)->sole()['title']);
        foreach (['submitted', 'endorsed'] as $state) {
            $plan->update(['state' => $state]);
            $this->assertEmpty($service->pending($this->staff));
        }
        $plan->update(['state' => 'approved']);
        $this->assertSame(route('planning.show', $plan).'#performance-review', $service->pending($this->staff)->sole()['url']);
        $this->assertEmpty($service->pending($this->planner));
        $report->update(['status' => 'submitted']);
        $this->assertEmpty($service->pending($this->staff));
    }

    public function test_organizational_and_personal_deadlines_clear_independently(): void
    {
        $head = $this->person('Unit Head');
        $this->office->update(['head_id' => $head->id, 'planning_level' => 'unit']);
        $this->upcr->update(['employee_id' => $head->id, 'office_id' => $this->office->id, 'prepared_by' => $head->id]);
        $this->assignment()->offices()->updateExistingPivot($this->office->id, ['upcr_id' => $this->upcr->id]);
        $this->line($this->opcr, 'Campus meeting');
        $this->line($this->upcr->dpcr, 'Division meeting');
        $this->line($this->upcr, 'Unit meeting');
        $this->line($this->ipcr($head), 'My meeting');
        $service = app(TargetDeadlines::class);
        $this->assertSame('OPCR', $service->pending($this->planner)->sole()['type']);
        $this->assertSame('DPCR', $service->pending($this->upcr->dpcr->employee)->sole()['type']);
        $this->assertEqualsCanonicalizing(['IPCR', 'UPCR', 'UPCR'], $service->pending($head)->pluck('type')->all());
        $this->upcr->update(['status' => 'approved']);
        $this->assertSame('IPCR', $service->pending($head)->sole()['type']);
    }

    public function test_legacy_ipcr_deadline_stays_in_the_primary_office(): void
    {
        $other = Office::factory()->activeForCampus()->create();
        $role = $this->staff->roles()->sole();
        $this->staff->secondaryOfficeAppointment()->create(['office_id' => $other->id, 'role_id' => $role->id]);
        $this->line($this->ipcr($this->staff), 'Primary office deadline');
        $this->actingAs($this->staff)->get('/dashboard')->assertOk()->assertSee('Primary office deadline');
        $this->post(route('office-appointment.update'), ['secondary' => 1])->assertRedirect(route('dashboard'));
        $this->get('/dashboard')->assertOk()->assertDontSee('Primary office deadline');
    }

    public function test_secondary_assignment_is_only_shown_in_the_right_office_and_reminded_once(): void
    {
        $other = Office::factory()->create(['campus' => 6, 'is_active' => true, 'name' => 'Alternate office']);
        $role = $this->staff->roles()->sole();
        $this->staff->secondaryOfficeAppointment()->create(['office_id' => $other->id, 'role_id' => $role->id]);
        $report = $this->ipcr($this->staff);
        $report->update(['office_id' => $other->id]);
        $this->line($report, 'Second office project', '2027-01-09');
        $this->artisan('spms:send-deadline-reminders')->expectsOutput('1 deadline reminder notification(s) sent.')->assertSuccessful();
        $this->artisan('spms:send-deadline-reminders')->expectsOutput('0 deadline reminder notification(s) sent.')->assertSuccessful();
        $this->assertStringContainsString('Switch to Alternate office', $this->staff->notifications()->sole()->data['message']);
        $this->actingAs($this->staff)->get('/dashboard')->assertOk()->assertDontSee('Second office project');
        $this->withSession(['use_secondary_office' => [$other->id, $role->id]])->get('/dashboard')
            ->assertOk()->assertSee('Second office project')->assertSee('Due in 7 days');
    }

    public function test_assignment_notifications_track_the_deadline_and_skip_submitted_or_closed_targets(): void
    {
        // The same target calls for an office report from its head and a separate IPCR from the assignee.
        $head = $this->upcr->dpcr->employee;
        $this->office->update(['head_id' => $head->id, 'planning_level' => 'division']);
        $target = $this->assignment();
        $this->line($this->ipcr($this->staff), 'Different target', '2027-01-02');
        $this->artisan('spms:send-deadline-reminders --days=0')->expectsOutput('1 deadline reminder notification(s) sent.')->assertSuccessful();
        $this->artisan('spms:send-deadline-reminders')->expectsOutput('2 deadline reminder notification(s) sent.')->assertSuccessful();
        $this->assertStringContainsString('DPCR', $head->notifications()->sole()->data['message']);
        $this->assertSame(2, $this->staff->notifications()->count());
        $this->upcr->dpcr->update(['status' => 'submitted']);
        $target->update(['deadline' => '2027-01-08']);
        $this->artisan('spms:send-deadline-reminders')->expectsOutput('1 deadline reminder notification(s) sent.')->assertSuccessful();
        $this->assertEqualsCanonicalizing(['office', 'office', 'performance'], $this->staff->notifications->pluck('data.target_source')->all());
        $target->evaluationCycle->update(['status' => 'closed']);
        $target->update(['deadline' => '2027-01-07']);
        $this->artisan('spms:send-deadline-reminders')->expectsOutput('0 deadline reminder notification(s) sent.')->assertSuccessful();
    }

    public function test_submit_return_and_resubmit_toggle_live_alerts_and_preserve_notification_history(): void
    {
        $head = $this->person('Supervisor');
        $this->office->update(['head_id' => $head->id]);
        $this->upcr->update(['employee_id' => $head->id, 'office_id' => $this->office->id, 'status' => 'approved']);
        $report = $this->ipcr($this->staff);
        $this->addSupportedReportMov($report);
        $report->performanceTargets()->sole()->update(['deadline' => '2027-01-04', 'target' => 'Submit the attendance log']);
        $this->artisan('spms:send-deadline-reminders')->assertSuccessful();
        $this->actingAs($this->staff)->get('/dashboard')->assertOk()->assertSee('Due in 2 days');
        $this->patch(route('report-workflow.submit', ['ipcr', $report]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('submitted', $report->refresh()->status);
        $this->get('/dashboard')->assertOk()->assertDontSee('Targets to submit for approval');
        $this->actingAs($head)->patch(route('report-workflow.return', ['ipcr', $report]), ['correction_type' => 'wording', 'remarks' => 'Correct the dates'])->assertRedirect();
        $this->actingAs($this->staff)->get('/dashboard')->assertOk()->assertSee('Returned for correction');
        $this->put(route('report-workflow.wording', ['ipcr', $report]), [
            'lines' => ['performance-'.$report->performanceTargets()->sole()->id => ['statement' => 'Submitted the January attendance log.']],
            'version' => \App\Services\ReportCorrection::current($report->fresh())['version'], 'matches_evidence' => 1,
        ])->assertSessionHasNoErrors();
        $this->artisan('spms:send-deadline-reminders')->assertSuccessful();
        $this->patch(route('report-workflow.submit', ['ipcr', $report]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('resubmitted', $report->refresh()->status);
        $this->get('/dashboard')->assertOk()->assertDontSee('Targets to submit for approval');
        $this->artisan('spms:send-deadline-reminders')->expectsOutput('0 deadline reminder notification(s) sent.')->assertSuccessful();
        $this->assertSame(2, $this->staff->notifications()->where('type', DeadlineReminderNotification::class)->count());
    }
}
