<?php
namespace Tests\Feature;

use App\Models\{Ipcr, Office, OfficeTarget, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfficeTargetEmployeeTest extends TestCase
{
    use RefreshDatabase;

    public function test_campus_director_goals_include_only_campus_allocations_and_their_progress(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $campusOffice = Office::factory()->activeForCampus()->create();
        $otherOffice = Office::factory()->create(['campus' => $campusOffice->campus + 1]);
        $director = User::factory()->create(['office_id' => $campusOffice->id])->assignRole('Campus Director');
        $staff = User::factory()->create(['office_id' => $campusOffice->id]);
        $otherStaff = User::factory()->create(['office_id' => $otherOffice->id]);
        $period = \App\Models\EvaluationCycle::create(['year' => 2026, 'semester' => '2nd Semester', 'status' => 'open']);
        $base = ['title' => 'Assigned orientation sessions', 'target_value' => 12, 'unit_of_measure' => 'sessions',
            'weight' => 10, 'priority' => 'medium', 'deadline' => '2026-12-31', 'created_by' => $director->id, 'evaluation_cycle_id' => $period->id,
            'strategic_goal' => 'Student services', 'strategic_objective' => 'Improve student orientation', 'success_indicator' => 'Conduct orientation sessions'];
        $target = OfficeTarget::create($base);
        $target->offices()->attach([$campusOffice->id => ['allocated_target_value' => 4], $otherOffice->id => ['allocated_target_value' => 8]]);
        $target->assignedEmployees()->attach([
            $staff->id => ['assigned_by' => $director->id, 'allocated_target_value' => 4, 'completed_value' => 2],
            $otherStaff->id => ['assigned_by' => $director->id, 'allocated_target_value' => 8, 'completed_value' => 8],
        ]);
        $foreign = OfficeTarget::create([...$base, 'title' => 'Other campus target', 'strategic_objective' => 'Other campus objective']);
        $foreign->offices()->attach($otherOffice->id, ['allocated_target_value' => 12]);
        OfficeTarget::create([...$base, 'title' => 'Unassigned draft target', 'strategic_objective' => 'Unassigned objective']);

        $this->actingAs($director)->get(route('office-targets.index'))->assertOk()
            ->assertSeeInOrder(['Student services', '50% progress', 'Improve student orientation', $target->title, '2.00 / 4.00 sessions'])
            ->assertSee(route('office-targets.show', $target))
            ->assertDontSee($otherOffice->name)->assertDontSee('Other campus objective')
            ->assertDontSee('Other campus target')->assertDontSee('Unassigned objective')->assertDontSee('Unassigned draft target');
    }

    public function test_planning_officer_reviews_mov_after_office_head_approval(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $storage = \Illuminate\Support\Facades\Storage::fake('local');
        $office = Office::factory()->activeForCampus()->create();
        $head = User::factory()->create(['office_id' => $office->id])->assignRole('Supervisor');
        $otherHead = User::factory()->create(['office_id' => $office->id])->assignRole('Supervisor');
        $office->update(['head_id' => $head->id]);
        $employee = User::factory()->create(['office_id' => $office->id])->assignRole('Employee');
        $planner = User::factory()->create()->assignRole('Planning Officer');
        $director = User::factory()->create(['office_id' => $office->id])->assignRole('Campus Director');
        $otherCampus = Office::factory()->create(['campus' => $office->campus + 1]);
        $otherDirector = User::factory()->create(['office_id' => $otherCampus->id])->assignRole('Campus Director');
        $period = \App\Models\EvaluationCycle::create(['year' => 2026, 'semester' => '2nd Semester', 'status' => 'open']);
        $target = OfficeTarget::create(['title' => 'Maintenance', 'success_indicator' => 'One checklist',
            'target_value' => 1, 'unit_of_measure' => 'activity', 'weight' => 20, 'priority' => 'medium',
            'deadline' => '2026-12-31', 'created_by' => $planner->id, 'evaluation_cycle_id' => $period->id]);
        $target->offices()->attach($office->id, ['allocated_target_value' => 1]);
        $target->assignedEmployees()->attach($employee->id, ['assigned_by' => $head->id, 'accepted_at' => now(), 'allocated_target_value' => 1, 'completed_value' => 1]);
        $old = \App\Models\TargetMov::create(['office_target_id' => $target->id, 'user_id' => $employee->id, 'office_id' => $office->id,
            'accomplishment' => 'Initial checklist', 'path' => 'initial.pdf', 'original_name' => 'initial.pdf']);
        $storage->put('initial.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $report = \App\Models\Ipcr::create(['office_target_id' => $target->id, 'employee_id' => $employee->id, 'prepared_by' => $employee->id,
            'title' => 'Maintenance IPCR', 'status' => 'submitted']);
        $rating = ['quality_rating' => 5, 'efficiency_rating' => 4, 'timeliness_rating' => 3, 'rating_remarks' => 'Checklist verified. Completion date reviewed by the office head.'];
        $ratingUrl = route('report-workflow.approve', ['ipcr', $report]);
        $suggestUrl = route('report-workflow.suggest-ratings', $report);
        $reviewUrl = route('target-movs.review', $old);

        $this->actingAs($head)->get(route('office-targets.show', $target))->assertOk()
            ->assertSee('Waiting for the employee')->assertDontSee('Planning Officer review');
        $this->patch($ratingUrl, $rating)->assertUnprocessable();
        $this->postJson($suggestUrl)->assertUnprocessable();
        $this->patch($reviewUrl)->assertForbidden();
        $this->actingAs($planner)->get(route('office-targets.show', $target))->assertOk()
            ->assertDontSee('Planning Officer review')->assertDontSee('Done review');
        $this->patch($reviewUrl)->assertUnprocessable();
        $this->patch($ratingUrl, $rating)->assertForbidden();
        $this->actingAs($otherHead)->patch($ratingUrl, $rating)->assertForbidden();
        $this->actingAs($employee)->patch(route('target-movs.complete', $target))->assertRedirect();
        $this->assertFalse($planner->notifications()->where('type', \App\Notifications\TargetMovReviewNotification::class)->exists());
        $report->update(['status' => 'draft']);
        $this->get(route('office-targets.show', $target))->assertOk()->assertSee('Open my IPCR');
        $this->actingAs($head)->get(route('office-targets.show', $target))->assertOk()
            ->assertSee('Target marked complete by '.$employee->name.'. Waiting for IPCR submission.')
            ->assertDontSee('Waiting for the employee to mark the target complete.');
        $office->head_id = null;
        $this->assertFalse(app(\App\Services\TargetMovReview::class)->isResponsibleHead($head, $office, $head->id));
        $office->head_id = $head->id;

        $ratingLink = route('ipcrs.show', $report).'#ipcr-rating';
        $this->actingAs($employee)->patch(route('report-workflow.submit', ['ipcr', $report]))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEquals($old->id, json_decode($report->fresh()->getRawOriginal('target_context'), true)['submitted_mov_id']);
        $this->get(route('office-targets.show', $target))->assertOk()->assertSee('View submitted IPCR');
        $approvedNotices = fn (User $user) => $user->notifications()->get()->filter(
            fn ($notice) => ($notice->data['title'] ?? null) === 'IPCR report approved',
        );
        $this->assertCount(0, $approvedNotices($director));
        $this->actingAs($head)->get(route('office-targets.show', $target))->assertOk()
            ->assertSee('Rate it')->assertSee($ratingLink);
        $this->get(route('ipcrs.show', $report))->assertOk()->assertSee('Save rating')
            ->assertSee('Return for correction')->assertSee('Suggest ratings with AI')->assertSee('id="ipcr-rating"', false);
        $this->patch(route('report-workflow.return', ['ipcr', $report]), ['remarks' => 'Clarify the completion date.'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(Ipcr::STATUS_RETURNED, $report->fresh()->status);
        $this->assertSame('Clarify the completion date.', $report->statusHistories()->latest('id')->first()->remarks);
        $this->actingAs($employee)->patch(route('report-workflow.submit', ['ipcr', $report]))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($head);
        $this->postJson($suggestUrl)->assertUnprocessable()->assertJsonPath('message', 'AI ratings need readable findings from the submitted MOV. You can enter ratings manually.');
        $old->update(['submission_context' => ['reported_completed_value' => 2]]);
        $old->analysis()->create(['status' => 'completed', 'findings' => [
            'supported' => true, 'source_excerpts' => ['Page 1: maintenance checklist completed.'],
            'reported_quantity_supported' => true, 'verified_completed_value' => 2,
        ]]);
        $target->assignedEmployees()->updateExistingPivot($employee->id, ['completed_value' => 2]);
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test']);
        \Illuminate\Support\Facades\Http::fake(['api.openai.com/*' => \Illuminate\Support\Facades\Http::response([
            'status' => 'completed', 'output' => [['type' => 'message', 'content' => [[
                'type' => 'output_text',
                'text' => json_encode(['quality_rating' => 4, 'efficiency_rating' => 5, 'timeliness_rating' => null, 'rationale' => 'The MOV verifies two activities against one assigned activity. The date needs review.']),
            ]]]],
        ])]);
        $this->postJson($suggestUrl)->assertOk()->assertJsonPath('quality_rating', 4)->assertJsonPath('efficiency_rating', 5)->assertJsonPath('timeliness_rating', null);
        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => str_starts_with($request['input'], "Return the suggested ratings as JSON.\n")
            && str_contains($request['input'], '"mov_verified_completed_quantity":2')
            && str_contains($request['instructions'], 'favor 5 for substantial overachievement')
            && $request['text']['format']['strict'] === true);
        $this->assertNull($report->fresh()->average_rating);
        config(['spms.target_assistance.enabled' => true]);
        \Illuminate\Support\Facades\Queue::fake();
        $scan = app(\App\Services\TargetConflictReview::class)->scan($report, $employee, ai: true, publish: true);
        $this->assertSame('pending', $scan->status);
        $this->patch($ratingUrl, $rating)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('pending', $scan->fresh()->status);
        $this->assertEquals(4, $report->fresh()->average_rating);
        $this->assertEquals(5, $report->fresh()->quality_rating);
        $this->assertEquals(3, $report->fresh()->timeliness_rating);
        $this->assertSame($rating['rating_remarks'], $report->fresh()->rating_remarks);
        $this->assertEquals($head->id, $report->fresh()->approved_by);
        $this->assertSame(route('ipcrs.show', $report, false), $approvedNotices($director)->sole()->data['url']);
        $this->assertCount(0, $approvedNotices($otherDirector));
        $this->actingAs($director)->get(route('notifications.index'))->assertOk()->assertSee('IPCR report approved');
        $this->get(route('ipcrs.show', $report))->assertOk();

        $this->assertSame(1, $planner->notifications()->where('type', \App\Notifications\TargetMovReviewNotification::class)->count());
        $this->actingAs($planner)->get(route('office-targets.show', $target))->assertOk()
            ->assertSee('The office head approved the IPCR.')->assertSee('Done review');
        $this->patch($reviewUrl)->assertRedirect();
        $this->patch($reviewUrl)->assertRedirect();
        $this->assertSame(\App\Services\TargetMovReview::REVIEWED, $old->fresh()->planningReview->action);
        $this->get(route('office-targets.show', $target))->assertOk()
            ->assertSee('Planning Officer review completed.')->assertDontSee('Done review');
        $targetPage = route('office-targets.show', $target);
        $this->actingAs($employee)->get($targetPage)->assertOk()
            ->assertSee('MOV uploads are closed for this assignment.')
            ->assertSee('initial.pdf')->assertDontSee('Upload MOV files');
        $this->get(route('target-movs.preview', $old))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('movs.create', ['office_target_id' => $target->id]))
            ->assertRedirect($targetPage.'#target-movs');
        $this->get(route('movs.create'))->assertOk()->assertDontSee('value="office:'.$target->id.'"', false);
        $this->post(route('target-movs.store', $target), [
            'accomplishment' => 'Another checklist',
            'files' => [\Illuminate\Http\UploadedFile::fake()->create('another.png', 10, 'image/png')],
        ])->assertUnprocessable();
        $this->post(route('movs.store'), [
            'target_ref' => 'office:'.$target->id, 'mov_flow' => 'files-first',
            'files' => [\Illuminate\Http\UploadedFile::fake()->create('another.png', 10, 'image/png')],
        ])->assertUnprocessable();
        $this->assertDatabaseCount('target_movs', 1);
    }

    public function test_only_assigned_office_supervisor_can_assign_employees(): void
    {
        config(['spms.ai.enabled' => false]);
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $office = Office::factory()->create();
        $supervisor = User::factory()->create(['office_id' => $office->id]);
        $supervisor->assignRole('Supervisor');
        $employee = User::factory()->create(['office_id' => $office->id]);
        $employee->assignRole('Employee');
        $outsider = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $outsider->assignRole('Employee');
        $director = User::factory()->create();
        $director->assignRole('Campus Director');
        $target = OfficeTarget::create(['title' => 'Shared work', 'success_indicator' => 'One output', 'target_value' => 1, 'unit_of_measure' => 'report', 'weight' => 20, 'deadline' => '2026-12-31', 'priority' => 'medium', 'created_by' => $director->id]);
        $target->offices()->attach($office->id, ['allocated_target_value' => 1]);
        $url = route('office-targets.assign-employees', $target);
        $this->actingAs($director)->post($url, ['employee_ids' => [$employee->id], 'allocations' => [$employee->id => 1]])->assertForbidden();
        $this->actingAs($supervisor)->post($url, ['employee_ids' => [$outsider->id], 'allocations' => [$outsider->id => 1]])->assertForbidden();
        $this->get(route('office-targets.show', $target))->assertOk()->assertSee('Assign to Myself or Employees')->assertSee($employee->name)->assertDontSee($outsider->name);
        $this->actingAs($employee)->get(route('planning.index'))->assertOk()->assertDontSee($target->title);
        $this->actingAs($supervisor)->post($url, ['employee_ids' => [(string) $employee->id], 'allocations' => [$employee->id => 1]])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($target->assignedEmployees()->whereKey($employee->id)->exists());
        $this->actingAs($employee)->get(route('performance-targets.index'))->assertOk()->assertSee($target->title)->assertSee(route('office-targets.show', $target));
        $this->get(route('planning.index'))->assertOk()->assertSee('My Targets')->assertSee('My commitments')
            ->assertSee($target->title)->assertSee(route('office-targets.show', $target));
        $this->actingAs($outsider)->get(route('performance-targets.index'))->assertOk()->assertDontSee($target->title);
        $this->get(route('planning.index'))->assertOk()->assertDontSee($target->title);
        $this->actingAs($supervisor);
        $this->assertSame(1, $employee->notifications()->count());
        $this->post($url, ['employee_ids' => [$employee->id], 'allocations' => [$employee->id => 1]])->assertRedirect();
        $this->assertSame(1, $employee->notifications()->count());
        $this->actingAs($employee)->get(route('office-targets.show', $target))->assertOk()->assertDontSee('Assign to Myself or Employees');
        $this->patch(route('office-targets.accept', $target))->assertRedirect();
        $this->patch(route('target-movs.complete', $target))->assertStatus(422);
        $storage = \Illuminate\Support\Facades\Storage::fake('local');
        $upload = route('target-movs.store', $target);
        $this->post($upload, ['accomplishment' => 'Completed the assigned work.',
            'files' => [\Illuminate\Http\UploadedFile::fake()->createWithContent('evidence.png', file_get_contents(public_path('images/logoslsu.png')))]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $mov = \App\Models\TargetMov::sole();
        $this->assertEquals($target->id, $mov->office_target_id);
        foreach ([$employee, $supervisor, $director] as $viewer) {
            $this->actingAs($viewer)->get(route('movs.index'))->assertOk()
                ->assertSee('evidence.png')->assertSee($target->title)
                ->assertSee('Assigned Office Target Evidence');
        }
        $this->actingAs($outsider)->get(route('movs.index'))->assertOk()->assertDontSee('evidence.png');
        $this->actingAs($employee);
        $storage->assertExists($mov->path);
        $this->assertSame(1, $supervisor->notifications()->where('type', \App\Notifications\TargetMovSubmittedNotification::class)->count());
        $this->get(route('target-movs.download', $mov))->assertDownload('evidence.png');
        $preview = $this->get(route('target-movs.preview', $mov))->assertOk();
        $this->assertContains($preview->headers->get('Content-Type'), ['image/png', 'image/webp']);
        $this->post($upload, ['accomplishment' => 'Word document', 'files' => [\Illuminate\Http\UploadedFile::fake()->create('document.docx', 10, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')]])->assertSessionHasErrors('files.0');
        $this->post($upload, ['accomplishment' => 'Bad file', 'files' => [\Illuminate\Http\UploadedFile::fake()->create('bad.txt', 10, 'text/plain')]])->assertSessionHasErrors('files.0');
        $this->post($upload, ['accomplishment' => 'Large file', 'files' => [\Illuminate\Http\UploadedFile::fake()->create('big.png', 10241, 'image/png')]])->assertSessionHasErrors('files.0');
        $this->actingAs($supervisor)->get(route('office-targets.show', $target))->assertOk()->assertSee('Completed the assigned work.');
        $this->get(route('target-movs.download', $mov))->assertDownload('evidence.png');
        $this->post($upload)->assertForbidden();
        $this->actingAs($outsider)->post($upload)->assertForbidden();
        $this->get(route('target-movs.download', $mov))->assertForbidden();
        $this->get(route('target-movs.preview', $mov))->assertForbidden();
        $this->assertDatabaseCount('target_movs', 1);
        $this->actingAs($employee);
        $completionUrl = route('target-movs.complete', $target);
        $this->patch($completionUrl)->assertRedirect();
        $this->get(route('office-targets.show', $target))->assertOk()
            ->assertSee('Choose a report type')
            ->assertSee(route('ipcrs.create', ['office_target_id' => $target->id]), false);
        $this->get(route('ipcrs.create', ['office_target_id' => $target->id]))->assertOk()->assertSee($target->success_indicator);
        $this->get(route('ipcrs.create', ['office_target_id' => $target->id]))->assertDontSee('Linked UPCR')->assertDontSee('No approved UPCR');
        $ipcrData = ['office_target_id' => $target->id, 'title' => 'Completed Target IPCR', 'success_indicators' => $target->success_indicator];
        $this->post(route('ipcrs.store'), $ipcrData)->assertSessionHasNoErrors()->assertRedirect();
        $ipcr = \App\Models\Ipcr::where('office_target_id', $target->id)->sole();
        $this->assertNull($ipcr->upcr_id);
        $this->post(route('ipcrs.store'), $ipcrData)->assertRedirect(route('ipcrs.show', $ipcr));
        $this->assertDatabaseCount('ipcrs', 1);
        $this->get(route('ipcrs.show', $ipcr))->assertOk();
        $this->get(route('reports.show', 'ipcr'))->assertOk()->assertSee('Completed the assigned work.');
        $this->get(route('ipcrs.show', $ipcr))->assertSee('View Target MOV')->assertDontSee('IPCR Files');
        $this->get(route('reports.pdf', 'ipcr'))->assertOk();
        $this->get(route('reports.excel', 'ipcr'))->assertOk();
        $files = [];
        for ($i = 0; $i < 21; $i++) {
            $files[] = \Illuminate\Http\UploadedFile::fake()->create('proof'.$i.'.png', 10, 'image/png');
        }
        $this->post($upload, ['accomplishment' => 'Too many files', 'files' => $files])->assertSessionHasErrors('files');
        $this->assertDatabaseCount('target_movs', 1);
        $this->post($upload, ['accomplishment' => 'Five supporting files', 'files' => array_slice($files, 0, 5)])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('target_movs', 6);
        $this->assertSame(2, $supervisor->notifications()->where('type', \App\Notifications\TargetMovSubmittedNotification::class)->count());
        $ipcr->update(['status' => \App\Models\Ipcr::STATUS_SUBMITTED]);
        $approvalUrl = route('report-workflow.approve', ['ipcr', $ipcr]);
        $this->actingAs($supervisor)->patch($approvalUrl)->assertSessionHasErrors(['quality_rating', 'efficiency_rating', 'timeliness_rating']);
        $this->assertSame(\App\Models\Ipcr::STATUS_SUBMITTED, $ipcr->fresh()->status);
        $this->patch($approvalUrl, ['quality_rating' => 6, 'efficiency_rating' => 4, 'timeliness_rating' => 3])->assertSessionHasErrors('quality_rating');
        $this->patch($approvalUrl, ['quality_rating' => 5, 'efficiency_rating' => 4, 'timeliness_rating' => 3, 'average_rating' => 5, 'rating_remarks' => 'Verified output'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEquals(4, $ipcr->fresh()->average_rating);
        $this->actingAs($employee)->get(route('reports.show', 'ipcr'))->assertOk()->assertSee('Verified output')
            ->assertViewHas('forms', fn ($forms) => array_slice($forms[0]['rows'][0], 3, 4) === ['5.00', '4.00', '3.00', '4.00']);
        $this->get(route('reports.pdf', 'ipcr'))->assertOk();
        $this->get(route('reports.excel', 'ipcr'))->assertOk();
        $this->actingAs($outsider)->post(route('ipcrs.store'), $ipcrData)->assertForbidden();
        $this->actingAs($employee);
        $this->patch($completionUrl)->assertRedirect();
        foreach ([$supervisor, $director] as $recipient) {
            $this->assertSame(1, $recipient->notifications()->where('type', \App\Notifications\TargetCompletedNotification::class)->count());
        }
        $this->actingAs($supervisor)->patch($completionUrl)->assertForbidden();
        $this->actingAs($employee);
        foreach ([$supervisor, $director] as $viewer) {
            $this->actingAs($viewer)->get(route('dashboard'))->assertOk()
                ->assertSee($employee->name)->assertDontSee($outsider->name)
                ->assertSee('MOV submitted: 1 / 1 targets')
                ->assertViewHas('personalDashboard', function ($dashboard) {
                    $row = $dashboard['employeeProgress']->first();
                    return $dashboard['assignedTargets'] === 1 && $row['targets'] === 1
                        && $row['submitted'] === 1 && $row['completed'] === 1 && $dashboard['accomplishedTargets'] === 1;
                });
        }
        $this->actingAs($employee);
        $this->post($url, ['employee_ids' => [$outsider->id], 'allocations' => [$outsider->id => 1]])->assertForbidden();
        $this->actingAs($outsider)->get(route('office-targets.show', $target))->assertForbidden();
        $outsider->syncRoles('Supervisor');
        $this->post($url, ['employee_ids' => [$employee->id], 'allocations' => [$employee->id => 1]])->assertForbidden();
    }
}
