<?php

namespace Tests\Feature;

use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\PerformanceTarget;
use App\Models\PlanningOutput;
use App\Models\User;
use App\Services\CommitmentPlanning;
use App\Services\IpcrPdfFormat;
use App\Services\PcrScoring;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PcrScorecardTest extends TestCase
{
    use RefreshDatabase;

    private CommitmentPlanning $engine;

    private EvaluationCycle $cycle;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RoleSeeder::class);
        $this->engine = app(CommitmentPlanning::class);
        $this->reviewer = User::factory()->create();
        $this->reviewer->assignRole('Administrator');
        $this->cycle = EvaluationCycle::create(['year' => 2027, 'semester' => '1st Semester', 'status' => 'open', 'planning_enabled' => true]);
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    private function office(string $level, ?Office $parent = null): Office
    {
        $o = Office::factory()->create(['planning_level' => $level, 'parent_office_id' => $parent?->id, 'campus' => 6, 'mandate' => 'Verified processing and support responsibilities', 'hierarchy_verified_at' => now(), 'planning_reviewer_id' => $this->reviewer->id]);
        $u = User::factory()->create(['office_id' => $o->id, 'planning_duties' => 'Manage and process assigned cases']);
        $u->assignRole(['office' => 'Campus Director', 'division' => 'Division Head', 'unit' => 'Unit Head'][$level]);
        $o->update(['head_id' => $u->id]);

        return $o->fresh();
    }

    private function plan(Office $office, string $level, ?CommitmentPlan $parent = null, ?User $employee = null, ?string $reason = null): CommitmentPlan
    {
        return $this->engine->createPlan($employee ?? $office->head, $this->cycle, $office, $level, $parent, $employee, $reason);
    }

    private function data(string $measure = 'count', float $quantity = 100): array
    {
        return ['target' => 'Process eligible requests', 'success_indicator' => 'Requests processed correctly and on time', 'measurement' => $measure, 'quantity' => $quantity, 'unit' => $measure === 'rate' ? '%' : 'requests', 'whole_numbers' => true, 'standards' => 'No errors, within two working days', 'deadline' => '2027-06-30', 'source_evidence' => 'Approved work plan, output 1', 'weight' => 25];
    }

    private function root(string $measure = 'count', float $quantity = 100): array
    {
        $office = $this->office('office');
        $plan = $this->plan($office, 'opcr');
        $line = $this->engine->addTarget($plan, $office->head, $this->data($measure, $quantity));
        $this->approve($plan);

        return [$office, $plan->fresh(), $line];
    }

    private function approve(CommitmentPlan $plan): void
    {
        $this->engine->submit($plan, User::findOrFail($plan->prepared_by));
        $plan->refresh();
        if ($plan->employee_id) {
            $plan->update(['agreed_at' => now()]);
        }
        $this->engine->approve($plan, $this->reviewer, ['pmt_reviewer' => 'External PMT', 'university_approver' => 'University approver', 'approved_on' => '2026-10-28', 'evidence' => 'approved.pdf']);
    }

    private function link(CommitmentPlan $parent, PerformanceTarget $source, Office $office, string $level, float $quantity, ?User $person = null): array
    {
        DB::table('target_eligibilities')->insert(['performance_target_id' => $source->id, 'office_id' => $office->id, 'employee_id' => $person?->id, 'reason' => 'Verified duty', 'confirmed_by' => $parent->prepared_by]);
        $plan = $this->plan($office, $level, $parent, $person);
        $line = $this->engine->addTarget($plan, User::findOrFail($plan->prepared_by), ['target' => $source->target, 'quantity' => $quantity, 'weight' => 10], $source);

        return [$plan, $line];
    }

    private function officer(): User
    {
        $person = User::factory()->create();
        $person->assignRole('Supervisor');

        return $person;
    }

    public function test_reviewed_weighted_scorecard_and_final_snapshot(): void
    {
        [$office,$root,$source] = $this->root();
        $dept = $this->office('division', $office);
        [$plan,$line] = $this->link($root, $source, $dept, 'dpcr', 80);
        $head = $dept->head;
        $assessor = $this->officer();
        $pmt = $this->officer();
        $president = $this->officer();
        $config = [
            'version' => 0, 'revision' => 1, 'confirm' => 1,
            'designation' => 'Dean',
            'sections' => [['category' => 'strategic', 'name' => 'Partnerships', 'original' => 90, 'weight' => 90]],
            'rows' => [$line->id => ['section' => 0, 'objective' => 'Industry partnerships', 'accountable' => 'College', 'budget' => 1500]],
            'commitment_approver_id' => $assessor->id, 'assessor_id' => $assessor->id, 'reviewer_id' => $pmt->id, 'approver_id' => $president->id,
        ];
        $url = route('scorecards.configure', $plan);
        $this->actingAs($head)->post($url, $config)->assertForbidden();
        $this->actingAs($this->reviewer)->get(route('scorecards.show', $plan))->assertOk()->assertSee('Configure responsibilities');
        $this->post($url, $config)->assertSessionHasErrors('scorecard');
        $config['sections'][0]['weight'] = 100;
        $this->post($url, $config)->assertSessionHasErrors('scorecard');
        $config['reason'] = 'Confirmed allocation';
        $this->post($url, ['assessor_id' => $head->id] + $config)->assertSessionHasErrors('assessor_id');
        $this->post($url, $config)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $config)->assertStatus(409);
        $this->assertContains($plan->id, $this->engine->organization->visiblePlanIds($assessor));
        $this->assertNotContains($plan->id, $this->engine->organization->visiblePlanIds($this->officer()));
        $this->get(route('scorecards.show', $plan))->assertOk()->assertSee('Partnerships');
        $this->engine->submit($plan, $head);
        $approve = route('planning.transition', [$plan, 'approve']);
        $this->post($approve)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('submitted', $plan->fresh()->state);
        $this->post($approve)->assertForbidden();
        $this->actingAs($assessor)->post($approve)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved', $plan->fresh()->state);
        $this->actingAs($head)->post(route('planning.output', $line), ['reference' => 'QA-1', 'details' => 'Validated roster', 'quantity' => 80, 'evidence' => UploadedFile::fake()->image('list.jpg')])->assertSessionHasNoErrors()->assertRedirect();
        $decide = function ($who, $action, $extra = []) use ($plan) {
            return $this->actingAs($who)->post(route('scorecards.decide', [$plan, $action]), $extra + ['revision' => 1, 'confirm' => 1, 'version' => $plan->fresh()->scorecard->version, 'notes' => 'Confirmed all cases']);
        };
        $this->actingAs($head)->post(route('planning.output', $line), ['reference' => 'Invalid upload', 'quantity' => 1, 'details' => 'Attachment', 'evidence' => UploadedFile::fake()->create('upload.pdf', 2, 'application/pdf')])->assertSessionHasErrors('evidence');
        $decide($head, 'submit')->assertRedirect()->assertSessionHasNoErrors();
        $decide($president, 'approval')->assertForbidden();
        $this->actingAs($this->reviewer)->patch(route('report-workflow.approve', ['dpcr', $plan->report_id]))->assertStatus(422);
        $mark = ['ratings' => [$line->id => ['status' => 'rated', 'q' => 5, 'e' => 4, 't' => 3]]];
        $decide($assessor, 'assessment', $mark)->assertSessionHasErrors('scorecard');
        $this->actingAs($this->reviewer)->post(route('planning.output-validate', PlanningOutput::sole()))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($assessor)->get(route('scorecards.show', $plan))->assertOk()->assertSee('Record assessment');
        $decide($assessor, 'assessment', $mark)->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($head)->post(route('planning.output-evidence', PlanningOutput::sole()), ['evidence' => UploadedFile::fake()->image('more.jpg')])->assertSessionHasNoErrors();
        $decide($pmt, 'review')->assertSessionHasErrors('scorecard');
        $decide($pmt, 'return')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($plan->fresh()->scorecard->assessment);
        $decide($head, 'submit')->assertRedirect()->assertSessionHasNoErrors();
        $decide($assessor, 'assessment', $mark)->assertRedirect()->assertSessionHasNoErrors();
        $decide($pmt, 'review')->assertRedirect()->assertSessionHasNoErrors();
        $decide($president, 'approval')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved', $plan->fresh()->report->status);
        $this->assertEquals(4, $plan->fresh()->scorecard->assessment['total']);
        $this->get(route('scorecards.show', $plan))->assertOk()->assertSee('Very Satisfactory');
        $this->get(route('scorecards.pdf', $plan))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->reviewer)->get(route('reports.finished', ['dpcr', $plan->report_id]))->assertOk()->assertSee('4.000')->assertSee('Industry partnerships');
        $this->get(route('reports.index'))->assertOk()->assertSee(route('scorecards.pdf', $plan));
        $this->actingAs($this->officer())->get(route('scorecards.pdf', $plan))->assertForbidden();
        $decide($president, 'return')->assertStatus(422);
    }

    public function test_multiple_designations_are_independent_of_the_parent_allocation(): void
    {
        [$office,$root,$source] = $this->root();
        $division = $this->office('division', $office);
        [$d,$dt] = $this->link($root, $source, $division, 'dpcr', 10);
        $this->approve($d);
        $unit = $this->office('unit', $division);
        [$u,$ut] = $this->link($d, $dt, $unit, 'upcr', 10);
        $this->approve($u);
        $employee = User::factory()->create(['office_id' => $unit->id, 'planning_duties' => 'Instruction and QA head']);
        $employee->assignRole('Employee');
        [$i,$it] = $this->link($u, $ut, $unit, 'ipcr', 10, $employee);
        $this->actingAs($employee)->post(route('planning.target', $i), ['duty_reason' => 'QA appointment', 'target' => 'QA audit'] + $this->data('count', 1))->assertRedirect()->assertSessionHasNoErrors();
        $duty = $i->targets()->whereNull('parent_target_id')->sole();
        $this->assertSame($duty->id, $duty->root_target_id);
        $config = [
            'revision' => 1, 'version' => 0, 'confirm' => 1, 'designation' => 'Faculty / QA head',
            'sections' => [['name' => 'Instruction', 'category' => 'core', 'weight' => 40, 'original' => 80],
                ['name' => 'Administration', 'category' => 'core', 'weight' => 60, 'original' => 20]],
            'reason' => 'Adjusted for the QA appointment',
            'rows' => [$it->id => ['section' => '0', 'objective' => 'Instruction', 'accountable' => 'Instructor'],
                $duty->id => ['section' => '1', 'objective' => 'QA', 'accountable' => 'QA head']],
            'assessor_id' => $unit->head_id, 'approver_id' => $division->head_id, 'commitment_approver_id' => $division->head_id,
        ];
        $this->actingAs($this->reviewer)->post(route('scorecards.configure', $i), $config)->assertRedirect()->assertSessionHasNoErrors();
        config(['spms.target_assistance.enabled'=>true, 'spms.ai.enabled'=>false]);
        $this->engine->submit($i, $employee);
        $approval = route('planning.transition', [$i, 'approve']);
        $this->post($approval)->assertSessionHasErrors('planning');
        $this->actingAs($employee)->post(route('planning.transition', [$i, 'agree']), ['confirmed' => 1, 'agreement_token' => $i->fresh()->agreementToken()])->assertSessionHasNoErrors();
        $scan = \App\Models\TargetConflictScan::sole();
        $this->assertFalse($scan->findings()->where('blocking',true)->exists());
        $this->actingAs($this->reviewer)->post($approval)->assertSessionHasErrors();
        app(\App\Services\TargetConflictReview::class)->disposition($scan, $this->reviewer, 'manual-review', 'Verified both the allocation and the independent appointment.');
        $this->post($approval)->assertSessionHasErrors();
        $warning = $scan->findings()->sole();
        $this->assertSame('needs_information',$warning->code);
        app(\App\Services\TargetConflictReview::class)->disposition($scan, $this->reviewer, 'addressed', 'The chair confirmed the individual workload and quantity.', $warning);
        $this->post($approval)->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($division->head)->post($approval)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved', $i->fresh()->state);
        $school = app(IpcrPdfFormat::class)->data($i->fresh()->report, $i->targets()->get(), [['Teach'], ['Audit']]);
        $this->assertEquals(100, $school['weights']['Core Functions']);
        $this->assertCount(2, $school['sections']['Core Functions']);
        $this->assertSame('Faculty / QA head', $school['position']);
        $this->assertSame($unit->head->name, $school['reviewer']);
        $this->assertSame($division->head->name, $school['approver']);
        $this->assertDatabaseMissing('office_targets', ['performance_target_id' => $duty->id]);
        $this->assertEquals(10, $this->engine->used($ut));
        $this->actingAs($employee)->post(route('planning.output', $duty), ['reference' => 'No audit', 'details' => 'Postponement order', 'quantity' => 0, 'evidence' => UploadedFile::fake()->image('order.jpg')])->assertRedirect()->assertSessionHasNoErrors();
        $this->engine->amend($i, $employee, 'Reconfirm workload');
        $i->refresh();
        $this->assertSame(2, $i->revision);
        $this->assertSame('preparation', $i->scorecard->stage);
        $this->assertNull($i->scorecard->reviewed_at);
        $this->assertNull($i->agreed_at);
        $this->assertDatabaseCount('pcr_scorecards', 2);
        $loaded = CommitmentPlan::with(['targets','scorecard'])->findOrFail($i->id);
        $this->assertSame(2,$loaded->scorecard->revision);
        $this->assertCount(2,$loaded->targets);
        $this->assertSame([2], $loaded->targets->pluck('plan_revision')->unique()->values()->all());
        $this->assertEquals($i->targets()->orderBy('id')->pluck('id')->all(), array_keys($i->scorecard->layout['rows']));
        $this->get(route('planning.show', $i))->assertOk()->assertSee('QA appointment');
    }

    public function test_exclusions_and_section_weights(): void
    {
        $score = app(PcrScoring::class);
        $layout = ['rows' => [['section' => 0], ['section' => 0], ['section' => 1]], 'sections' => [['name' => 'Core', 'weight' => 75], ['name' => 'Strategic', 'weight' => 25]]];
        $lines = array_fill(0, 3, ['pending' => 0, 'outputs' => [1]]);
        $marks = [['q' => 4, 'e' => 4, 't' => 4], ['status' => 'na', 'remarks' => 'No applicable event'], ['q' => 5, 'e' => 5, 't' => 5]];
        $this->assertEquals(4.25, $score->calculate($layout, $lines, $marks)['total']);
        $marks[0] = $marks[1];
        $this->expectException(ValidationException::class);
        $score->calculate($layout, $lines, $marks);
    }

    public function test_review_queue(): void
    {
        [$office,$root,$source] = $this->root();
        $dept = $this->office('division', $office);
        [$plan,$line] = $this->link($root, $source, $dept, 'dpcr', 80);
        $second = $this->officer();
        $config = ['version' => 0, 'revision' => 1, 'confirm' => 1, 'designation' => 'Dean',
            'sections' => [['category' => 'strategic', 'name' => 'Programs', 'original' => 100, 'weight' => 100]],
            'rows' => [$line->id => ['section' => 0, 'objective' => 'Test', 'accountable' => 'Demo']],
            'commitment_approver_id' => $second->id, 'assessor_id' => $second->id, 'reviewer_id' => $this->officer()->id, 'approver_id' => $this->officer()->id];
        $this->actingAs($this->reviewer)->post(route('scorecards.configure', $plan), $config)->assertSessionHasNoErrors();
        $this->engine->submit($plan, $dept->head);
        $this->post(route('planning.transition', [$plan, 'approve']))->assertSessionHasNoErrors();
        $this->assertSame($second->id, $plan->fresh()->commitmentSigner());
        $this->get(route('planning.index'))->assertOk()->assertDontSee('Review DPCR');
        $this->actingAs($second)->get(route('planning.index'))->assertOk()->assertDontSee('Review DPCR')->assertSee('Approve DPCR');
        $this->get(route('planning.show', $plan))->assertOk()->assertSee('Approve commitments');
    }
}
