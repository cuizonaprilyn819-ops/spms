<?php

namespace Tests\Feature;

use App\Models\{Ipcr, Office, User};
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportCorrectionWorkflowTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\CreatesSupportedReportMov;

    public function test_employee_can_correct_and_resubmit_a_report_returned_by_their_supervisor(): void
    {
        $this->seed(RoleSeeder::class);
        $office = Office::factory()->create();
        $employee = User::factory()->create(['office_id' => $office->id]);
        $employee->assignRole('Employee');
        $supervisor = User::factory()->create(['office_id' => $office->id]);
        $supervisor->assignRole('Supervisor');
        $planner = User::factory()->create()->assignRole('Planning Officer');
        $ipcr = Ipcr::factoryLike()->create(['employee' => $employee, 'prepared_by_user' => $employee]);
        $this->addSupportedReportMov($ipcr);

        $this->actingAs($employee)->get(route('ipcrs.show', $ipcr))->assertOk()->assertSee('Submit for review');
        $this->actingAs($employee)->patch(route('report-workflow.submit', ['ipcr', $ipcr]))->assertRedirect();
        $this->assertSame(Ipcr::STATUS_SUBMITTED, $ipcr->fresh()->status);
        $this->actingAs($planner)->get(route('reports.index'))->assertOk()
            ->assertDontSee('Office-head-approved reports for review');
        $this->patch(route('report-workflow.approve', ['ipcr', $ipcr]))->assertForbidden();
        $this->patch(route('report-workflow.return', ['ipcr', $ipcr]), ['remarks' => 'Review before approval'])->assertForbidden();
        $this->actingAs($supervisor)->get(route('ipcrs.show', $ipcr))->assertOk()
            ->assertSee('<details id="return-corrections-ipcr-'.$ipcr->id.'"', false)
            ->assertSee('Required corrections')->assertDontSee('x-show="returning"', false);

        $this->actingAs($supervisor)->patch(route('report-workflow.return', ['ipcr', $ipcr]), [
            'correction_type' => 'wording',
            'remarks' => 'Attach the missing accomplishment details.',
        ])->assertRedirect();
        $this->assertSame(Ipcr::STATUS_RETURNED, $ipcr->fresh()->status);

        $this->actingAs($employee)->put(route('report-workflow.wording', ['ipcr', $ipcr]), [
            'lines' => ['performance-'.$ipcr->performanceTargets()->sole()->id => ['statement' => 'Completed the assigned training.']],
            'version' => \App\Services\ReportCorrection::current($ipcr->fresh())['version'], 'matches_evidence' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($employee)->patch(route('report-workflow.submit', ['ipcr', $ipcr]))->assertRedirect();

        $ipcr->refresh();
        $this->assertSame(Ipcr::STATUS_RESUBMITTED, $ipcr->status);
        $this->assertSame(1, $ipcr->resubmission_count);
        $this->assertNotNull($ipcr->submitted_at);
        $this->assertCount(3, $ipcr->statusHistories);

        $this->actingAs($supervisor)->patch(route('report-workflow.approve', ['ipcr', $ipcr]))->assertRedirect();
        $this->assertSame(Ipcr::STATUS_APPROVED, $ipcr->fresh()->status);
        $this->assertCount(4, $ipcr->fresh()->statusHistories);
        $this->get(route('reports.index'))->assertOk()->assertSee($ipcr->title);
        $this->get(route('ipcrs.show', $ipcr))->assertOk()->assertSee('Completed the assigned training.');
        // The planning queue is for organizational reports. An individual
        // report does not require another round of planning approval.
        $this->actingAs($planner)->get(route('reports.index'))->assertOk()
            ->assertViewHas('reviewQueue', fn ($queue) => $queue->isEmpty());
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['wording'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['mov'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['both'])]
    public function test_scoped_returns_preserve_original_submission_and_require_the_requested_correction(string $type): void
    {
        $this->seed(RoleSeeder::class);
        $office = Office::factory()->create();
        $employee = User::factory()->create(['office_id' => $office->id])->assignRole('Employee');
        $reviewer = User::factory()->create(['office_id' => $office->id])->assignRole('Supervisor');
        $ipcr = Ipcr::factoryLike()->create(['employee' => $employee, 'prepared_by_user' => $employee]);
        $this->addSupportedReportMov($ipcr);
        $target = $ipcr->performanceTargets()->firstOrFail();
        $original = $target->getAttributes();
        $mov = $target->movs()->firstOrFail();
        $analysis = $mov->analysis->getAttributes();
        $route = fn ($action) => route('report-workflow.'.$action, ['ipcr', $ipcr]);
        $this->actingAs($employee)->patch($route('submit'))->assertSessionHasNoErrors();
        $submitted = $ipcr->fresh()->submitted_at;
        $this->travel(1)->hour();
        $this->actingAs($reviewer)->get(route('ipcrs.show', $ipcr))->assertOk()->assertSee('Report wording correction only');
        $this->patch($route('return'), ['correction_type' => 'bogus', 'remarks' => 'Check this'])->assertSessionHasErrors('correction_type');
        $this->patch($route('return'), ['remarks' => 'Check this'])->assertSessionHasErrors('correction_type');
        $this->patch($route('return'), ['correction_type' => $type, 'remarks' => 'Please clarify the sessions.'])->assertSessionHasNoErrors();
        $this->assertSame('returned', $ipcr->fresh()->status);
        $this->actingAs($employee)->get(route('ipcrs.show', $ipcr))->assertOk()->assertSee('Please clarify the sessions.');
        $this->patch($route('submit'))->assertSessionHasErrors('mov');
        $this->put($route('update'), ['title' => 'Changed'])->assertUnprocessable();
        $text = 'Conducted two training sessions for 50 students.';
        $version = \App\Services\ReportCorrection::current($ipcr->fresh())['version'];
        $data = ['lines' => ['performance-'.$target->id => ['statement' => $text]],
            'matches_evidence' => 1, 'version' => $version];
        $this->actingAs($reviewer)->put($route('wording'), $data)->assertForbidden();
        $this->actingAs($employee);
        if ($type !== 'mov') {
            $this->put($route('wording'), [...$data, 'lines' => ['performance-999' => ['statement' => 'Other']]])->assertSessionHasErrors('lines');
            $this->put($route('wording'), $data)->assertSessionHasNoErrors()->assertRedirect();
            $this->put($route('wording'), $data)->assertSessionHasErrors('lines');
            $this->assertStringContainsString($text, json_encode(app(\App\Services\PcrForm::class)->form('ipcr', $ipcr->fresh(), false, false, false)['rows']));
        } else {
            $this->put($route('wording'), $data)->assertUnprocessable();
        }
        if ($type !== 'wording') {
            $this->patch($route('submit'))->assertSessionHasErrors('mov');
            $replacement = $mov->replicate();
            $replacement->file_path = 'test-movs/revised-'.$target->id.'.pdf';
            \Illuminate\Support\Facades\Storage::disk('public')->put($replacement->file_path, 'Revised proof');
            $replacement->save();
            $replacement->analysis()->create(['status' => 'completed', 'findings' => ['supported' => true, 'satisfies_target' => true]]);
        }
        $this->patch($route('submit'))->assertSessionHasNoErrors();
        $this->assertSame('resubmitted', $ipcr->fresh()->status);
        $this->assertEquals($submitted, $ipcr->fresh()->submitted_at);
        $this->actingAs($reviewer)->get(route('ipcrs.show', $ipcr))->assertOk()->assertSee('Please clarify the sessions.');
        $this->patch($route('approve'))->assertSessionHasNoErrors();
        $this->assertSame('approved', $ipcr->fresh()->status);
        $this->assertSame($analysis, $mov->fresh()->analysis->getAttributes());
        $this->assertSame($original, $target->fresh()->getAttributes());
        $this->assertCount(4, $ipcr->fresh()->statusHistories);
    }

    public function test_supervisor_cannot_review_another_offices_report(): void
    {
        $this->seed(RoleSeeder::class);
        $employee = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $employee->assignRole('Employee');
        $supervisor = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $supervisor->assignRole('Supervisor');
        $ipcr = Ipcr::factoryLike()->create(['employee' => $employee, 'prepared_by_user' => $employee, 'status' => Ipcr::STATUS_SUBMITTED]);

        $this->actingAs($supervisor)
            ->patch(route('report-workflow.return', ['ipcr', $ipcr]), ['remarks' => 'No access'])
            ->assertForbidden();
    }
}
