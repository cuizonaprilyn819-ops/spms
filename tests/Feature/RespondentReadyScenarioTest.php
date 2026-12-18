<?php

namespace Tests\Feature;

use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Models\PlanningOutput;
use App\Models\TargetDocument;
use App\Models\User;
use App\Services\CommitmentPlanning;
use App\Services\RespondentTestingScenario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class RespondentReadyScenarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_existing_period_with_a_document_cannot_be_reused(): void
    {
        $cycle = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::FIRST_SEMESTER, 'status' => 'closed']);
        $owner = User::factory()->create();
        $document = TargetDocument::create(['created_by' => $owner->id, 'evaluation_cycle_id' => $cycle->id,
            'original_name' => 'Existing institutional source.pdf', 'path' => 'existing.pdf', 'mime_type' => 'application/pdf', 'status' => 'review']);
        $filename = 'respondent-existing-period-'.Str::uuid().'.json';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('contains records');
        try {
            $this->artisan('spms:create-respondent-testing', ['--handout' => $filename, '--reuse-empty-period' => true])->run();
        } finally {
            $this->assertSame('closed', $cycle->fresh()->status);
            $this->assertNotNull($document->fresh());
            $this->assertSame(1, User::count());
            $this->assertFileDoesNotExist(base_path('tmp/'.$filename));
        }
    }

    public function test_scenario_prepares_each_persons_linked_ipcr_and_rolls_up_a_validated_employee_output(): void
    {
        Storage::fake('local');
        $this->withoutVite();
        $filename = 'respondent-scenario-'.Str::uuid().'.json';
        $path = base_path('tmp/'.$filename);
        try {
            $existingCycle = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::FIRST_SEMESTER, 'status' => 'closed']);
            $this->artisan('spms:create-respondent-testing', ['--handout' => $filename, '--reuse-empty-period' => true])->assertSuccessful();
            $this->assertSame($existingCycle->id, EvaluationCycle::sole()->id);
            $scenario = app(RespondentTestingScenario::class);
            $root = $scenario->prepare('%PDF-1.4 sample planning source', '%PDF-1.4 SIMULATED approval only');
            $this->assertSame(5, CommitmentPlan::where('state', 'approved')->count());
            $this->assertSame(6, CommitmentPlan::where('level', 'ipcr')->where('state', 'draft')->count());
            $document = TargetDocument::sole();
            $this->assertSame('planner@respondents.spms.test', User::findOrFail($document->created_by)->email);
            $this->assertSame(3, $document->drafts()->whereNotNull('performance_target_id')->count());
            $this->actingAs(User::findOrFail($document->created_by));
            $this->get(route('target-documents.show', $document))->assertOk()->assertSee('Edit goal');
            $goal = $document->drafts()->firstOrFail();
            $this->patch(route('target-documents.goal', $document), [
                'goal_group' => $goal->id, 'goal_category' => 'Respondent Testing Goals',
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame(3, $document->drafts->filter(fn ($draft) => $draft->fresh()->goalGroupHeading() === 'Respondent Testing Goals')->count());
            $this->patch(route('target-documents.goal', $document), [
                'goal_group' => $goal->id, 'goal_category' => 'Changed weight', 'goal_category_weight' => 80,
            ])->assertSessionHasErrors('goal_category_weight');
            $this->assertSame('Respondent Testing Goals', $goal->fresh()->goalGroupHeading());
            $this->assertSame('approved', $root->fresh()->state);
            $this->assertEquals(100, $root->targets()->sum('weight'));
            auth()->forgetGuards();
            Storage::disk('local')->assertExists($document->path);
            $this->assertSame(0, PlanningOutput::count());
            $engine = app(CommitmentPlanning::class);
            foreach (CommitmentPlan::where('level', 'ipcr')->get() as $plan) {
                $this->assertNotEmpty($plan->targets);
                $this->assertEquals(100, $plan->targets->sum('weight'));
                $this->assertNotSame($plan->employee_id, $plan->reviewer_id);
                $plan->update(['agreed_at' => now()]);
                $engine->submit($plan->fresh(), $plan->employee);
                $engine->approve($plan->fresh(), $plan->reviewer);
            }
            $employee = User::role('Employee')->sole();
            $plan = CommitmentPlan::where('employee_id', $employee->id)->sole();
            $target = $plan->targets()->sole();
            $this->actingAs($employee)->post(route('planning.output', $target), [
                'reference' => 'RESP-SESSION-001', 'details' => 'One synthetic session with attendance records.',
                'quantity' => 1, 'submission_mode' => 'incremental', 'evidence' => UploadedFile::fake()->image('sample-attendance.png'),
            ])->assertRedirect()->assertSessionHasNoErrors();
            $output = PlanningOutput::sole();
            $this->actingAs($plan->reviewer)->post(route('planning.output-validate', $output))->assertRedirect()->assertSessionHasNoErrors();
            foreach ([$target, $target->parentTarget, $target->parentTarget->parentTarget, $root->targets()->where('unit', 'sessions')->sole()] as $line) {
                $this->assertEquals(1, $engine->summary($line)['validated']);
            }
            $this->assertSame($root->id, $scenario->prepare('%PDF-1.4 unchanged source', '%PDF-1.4 unchanged approval')->id);
            $this->assertSame(11, CommitmentPlan::count());
            $this->assertSame(1, PlanningOutput::count());
            $this->actingAs(User::role('Administrator')->sole());
            $this->assertSame('draft', $root->report->fresh()->status);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
