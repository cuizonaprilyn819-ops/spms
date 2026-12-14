<?php

namespace Tests\Feature;

use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\User;
use App\Services\CommitmentPlanning;
use App\Services\FacultyIpcr;
use App\Services\IpcrIndicatorReview;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FacultyIpcrTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    private User $other;

    private EvaluationCycle $cycle;

    private array $plans = [];

    private CommitmentPlanning $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();
        $this->engine = app(CommitmentPlanning::class);
        $this->cycle = EvaluationCycle::create(['year' => 2027, 'semester' => '1st Semester', 'status' => 'open', 'planning_enabled' => true]);
        $reviewer = User::factory()->create();
        $reviewer->assignRole('Administrator');
        $office = $parent = null;
        foreach (['opcr' => 'office', 'dpcr' => 'division', 'upcr' => 'unit'] as $level => $type) {
            $office = Office::factory()->create(['planning_level' => $type, 'campus' => 6, 'parent_office_id' => $office?->id, 'mandate' => 'Teaching', 'hierarchy_verified_at' => now(), 'planning_reviewer_id' => $reviewer->id]);
            $head = User::factory()->create(['office_id' => $office->id]);
            $head->assignRole($type === 'office' ? 'Campus Director' : 'Supervisor');
            $office->update(['head_id' => $head->id]);
            $parent = $this->plans[$level] = $this->engine->createPlan($head, $this->cycle, $office->fresh(), $level, $parent);
        }
        foreach (['employee', 'other'] as $key) {
            $this->$key = User::factory()->create(['office_id' => $office->id, 'planning_duties' => 'Teach laboratory classes']);
            $this->$key->assignRole('Employee');
        }
        $this->actingAs($this->employee);
    }

    private function source(string $type = 'count', bool $driver = true, ?User $person = null)
    {
        $person ??= $this->employee;
        $parent = null;
        $data = ['target' => 'Laboratory '.$type.' '.$person->id, 'quantity' => 10, 'measurement' => $type, 'weight' => 20, 'unit' => $type === 'rate' ? '%' : 'classes', 'whole_numbers' => true, 'standards' => 'Attendance recorded', 'deadline' => '2027-06-15', 'source_evidence' => 'Schedule', 'success_indicator' => 'Deliver scheduled classes'];
        foreach ($this->plans as $plan) {
            if ($parent) {
                DB::table('target_eligibilities')->insert(['performance_target_id' => $parent->id, 'office_id' => $plan->office_id, 'reason' => 'Teaching', 'confirmed_by' => $plan->prepared_by]);
            }
            $parent = $this->engine->addTarget($plan, $plan->office->head, $data, $parent);
        }
        $keys = ['performance_target_id' => $parent->id, 'office_id' => $person->office_id, 'employee_id' => $person->id, 'confirmed_by' => $plan->prepared_by];
        DB::table('target_eligibilities')->insert($keys + ['reason' => 'Teaching']);
        if ($driver) {
            DB::table('planning_drivers')->insert($keys + ['value' => 4, 'capacity' => 4, 'valid_until' => today()->addYear()->toDateString(), 'name' => 'Teaching load', 'source' => 'Schedule']);
        }

        return $parent;
    }

    private function choice()
    {
        return app(FacultyIpcr::class)->choices($this->employee->fresh())[0];
    }

    private function generate(array $extra = [])
    {
        return $this->post(route('planning.generate-ipcr', $this->cycle), $extra + ['token' => $this->choice()['token']]);
    }

    private function draft()
    {
        return CommitmentPlan::where('employee_id', $this->employee->id)->sole();
    }

    public function test_employee_can_generate_all_eligible_targets_once_under_draft_parents(): void
    {
        $source = $this->source();
        $rate = $this->source('rate', false);
        $private = $this->source('count', true, $this->other);
        foreach (['planning.index', 'ipcrs.create', 'ipcrs.index'] as $route) {
            $this->get(route($route))->assertOk()->assertSee('Generate My IPCR')->assertDontSee($private->target);
        }
        $token = $this->choice()['token'];
        $this->generate(['employee_id' => $this->other->id, 'shares' => [$source->id => 9], 'with_ai' => 1])->assertSessionHasNoErrors()->assertSessionHas('suggest_for_ipcr');
        $draft = $this->draft();
        $this->assertSame('draft', $draft->state);
        $this->assertSame($this->plans['upcr']->report_id, $draft->report->upcr_id);
        $this->assertSame(2, $draft->targets()->count());
        $line = $draft->targets()->where('parent_target_id', $source->id)->sole();
        $this->assertSame($source->root_target_id, $line->root_target_id);
        $this->assertSame($source->parent_target_id, $line->allocation_basis['dpcr_target_id']);
        $this->assertEquals(4, $line->quantity);
        $this->assertEquals(10, $draft->targets()->where('parent_target_id', $rate->id)->sole()->quantity);
        $this->assertEquals(20, $line->weight);
        $this->assertEquals($source->deadline, $line->deadline);
        $this->assertNull($draft->agreed_at);
        $this->get(route('planning.show', $draft))->assertOk()->assertSee('Save reviewed indicators')->assertDontSee($private->target);
        $this->generate(['token' => $token])->assertRedirect(route('planning.show', $draft))->assertSessionMissing('suggest_for_ipcr');
        $this->assertSame(2, $this->draft()->targets()->count());
        Http::assertNothingSent();
    }

    public function test_manual_inputs_are_atomic_and_shared_contributions_are_not_counted(): void
    {
        $this->source('rate', false);
        $manual = $this->source('count', false);
        $shared = $this->source('shared', false);
        $this->generate()->assertSessionHasErrors('shares');
        $this->assertDatabaseMissing('commitment_plans', ['employee_id' => $this->employee->id]);
        $params = ['shared' => [$shared->id => 'contributor'], 'reasons' => [$manual->id => 'Schedule']];
        $this->generate($params + ['shares' => [$manual->id => 11]])->assertSessionHasErrors();
        $this->generate($params + ['shares' => [$manual->id => 3]])->assertSessionHasNoErrors();
        $draft = $this->draft();
        $this->assertEquals(3, $draft->targets()->where('parent_target_id', $manual->id)->sole()->quantity);
        $this->assertEquals(0, $draft->targets()->where('parent_target_id', $shared->id)->sole()->quantity);
    }

    public function test_changed_workload_and_missing_duties_block_generation(): void
    {
        $source = $this->source();
        $token = $this->choice()['token'];
        DB::table('planning_drivers')->where('performance_target_id', $source->id)->update(['capacity' => 2]);
        $this->generate(['token' => $token])->assertSessionHasErrors('ipcr');
        $this->employee->update(['planning_duties' => null]);
        $this->get(route('planning.index'))->assertDontSee('Generate My IPCR');
        $this->post(route('planning.generate-ipcr', $this->cycle), compact('token'))->assertSessionHasErrors('ipcr');
        $this->actingAs($this->plans['upcr']->office->head)->post(route('planning.generate-ipcr', $this->cycle), compact('token'))->assertForbidden();
        $this->assertDatabaseMissing('commitment_plans', ['employee_id' => $this->employee->id]);
    }

    public function test_existing_draft_gains_only_missing_lines_and_preserves_personal_edits(): void
    {
        $source = $this->source();
        $this->generate()->assertSessionHasNoErrors();
        $plan = $this->draft();
        $line = $plan->targets()->sole();
        $review = app(IpcrIndicatorReview::class);
        $review->save($this->employee, $plan, $review->preview($this->employee, $plan)['signature'], [$line->id => 'Guide students']);
        $this->source('rate', false);
        $this->generate()->assertSessionHasNoErrors();
        $this->assertSame(2, $this->draft()->targets()->count());
        $this->assertStringStartsWith('Guide students', $line->fresh()->success_indicator);
        $signature = $review->preview($this->employee, $plan)['signature'];
        $source->update(['standards' => 'Updated schedule']);
        $this->post(route('planning.ipcr-review', $plan), ['signature' => $signature, 'actions' => [$line->id => 'Change wording']])->assertSessionHasErrors('ipcr');
        $this->assertNull($review->preview($this->employee, $plan));
        $this->post(route('planning.transition', [$plan, 'submit']))->assertSessionHasErrors();
        $this->assertSame('draft', $plan->fresh()->state);
    }

    public function test_revoked_eligibility_cannot_be_reused_from_an_old_page(): void
    {
        $source = $this->source();
        $token = $this->choice()['token'];
        DB::table('target_eligibilities')->where('performance_target_id', $source->id)->delete();
        $this->post(route('planning.generate-ipcr', $this->cycle), compact('token'))->assertSessionHasErrors('ipcr');
        $this->assertDatabaseMissing('commitment_plans', ['employee_id' => $this->employee->id]);
    }

    public function test_wording_is_advisory_scoped_and_reviewed_before_submission(): void
    {
        $source = $this->source();
        $other = $this->source('count', true, $this->other);
        $this->generate()->assertSessionHasNoErrors();
        $draft = $this->draft();
        $line = $draft->targets()->sole();
        $signature = app(IpcrIndicatorReview::class)->preview($this->employee, $draft)['signature'];
        $url = route('planning.ipcr-wording', $draft);
        $save = route('planning.ipcr-review', $draft);
        $this->actingAs($this->other)->postJson($url, compact('signature'))->assertForbidden();
        $this->actingAs($this->employee)->postJson($url, compact('signature'))->assertUnprocessable()->assertJsonValidationErrors('ai');
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'gpt-5.2']);
        $text = json_encode(['actions' => [$line->id => 'Guide laboratory classes', 999 => 'Other']]);
        Http::fake(['api.openai.com/*' => Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]]])]);
        $this->postJson($url, compact('signature'))->assertOk()->assertExactJson(['actions' => [$line->id => 'Guide laboratory classes']]);
        Http::assertSent(fn ($r) => $r['model'] === 'gpt-5.2' && str_contains($r['input'], 'Teach laboratory') && ! str_contains($r['input'], $other->target) && ! str_contains($r['input'], $this->employee->email));
        $this->assertSame($source->success_indicator, $line->fresh()->allocation_basis['upcr_indicator']);
        $this->assertSame('4 classes by Jun 15, 2027. Attendance recorded', $line->fresh()->success_indicator);
        $this->post($save, ['signature' => $signature, 'actions' => [$line->id => 'Teach 99 classes']])->assertSessionHasErrors();
        $payload = ['signature' => $signature, 'actions' => [$line->id => 'Teach laboratory classes']];
        $this->post($save, $payload)->assertSessionHasNoErrors();
        $this->assertSame('Teach laboratory classes — 4 classes by Jun 15, 2027. Attendance recorded', $line->fresh()->success_indicator);
        $this->assertSame('Deliver scheduled classes', $source->fresh()->success_indicator);
        $this->post($save, $payload)->assertSessionHasErrors('ipcr');
        $this->post(route('planning.transition', [$draft, 'submit']))->assertSessionHasNoErrors();
        $this->assertSame('submitted', $draft->fresh()->state);
        $this->post($save, $payload)->assertSessionHasErrors('ipcr');
    }

    public function test_weight_edit_preserves_personal_action_and_requires_new_agreement(): void
    {
        $source = $this->source();
        $this->generate()->assertSessionHasNoErrors();
        $plan = $this->draft();
        $line = $plan->targets()->sole();
        $review = app(IpcrIndicatorReview::class);
        $signature = $review->preview($this->employee, $plan)['signature'];
        $this->post(route('planning.ipcr-review', $plan), ['signature' => $signature, 'actions' => [$line->id => 'Guide mapping exercises']])->assertSessionHasNoErrors();
        $token = $plan->fresh()->agreementToken();
        $this->post(route('planning.target-update', $line), ['source_target_id' => $source->id, 'weight' => 15, 'quantity' => 4, 'override_reason' => 'Update weight only'])->assertSessionHasNoErrors();
        $line->refresh();
        $this->assertSame('Guide mapping exercises', $line->allocation_basis['personal_action']);
        $this->assertStringStartsWith('Guide mapping exercises — 4 classes', $line->success_indicator);
        $url = route('planning.transition', [$plan, 'agree']);
        $this->post($url, ['confirmed' => 1, 'agreement_token' => $token])->assertSessionHasErrors('agreement');
        $this->assertNull($plan->fresh()->agreed_at);
        $this->post($url, ['confirmed' => 1, 'agreement_token' => $plan->fresh()->agreementToken()])->assertSessionHasNoErrors();
        $this->assertNotNull($plan->fresh()->agreed_at);
    }

    public function test_personal_quota_and_returned_plan_have_one_clear_next_action(): void
    {
        $source = $this->source();
        $source->update(['success_indicator' => 'Conduct 10 laboratory classes by June']);
        $this->generate()->assertSessionHasNoErrors();
        $plan = $this->draft();
        $line = $plan->targets()->sole();
        $this->assertSame('4 classes by Jun 15, 2027. Attendance recorded', $line->success_indicator);
        $this->assertSame($source->success_indicator, $line->allocation_basis['upcr_indicator']);
        $this->get(route('planning.index'))->assertOk()->assertSee('Resume my IPCR')->assertDontSee('No office targets assigned yet')->assertDontSee('No parent');
        $this->post(route('planning.transition', [$plan, 'submit']))->assertSessionHasNoErrors();
        $before = $this->employee->notifications()->count();
        $this->actingAs($plan->reviewer)->post(route('planning.transition', [$plan, 'return']), ['reason' => 'Correct the teaching schedule'])->assertSessionHasNoErrors();
        $this->assertSame($before + 1, $this->employee->notifications()->count());
        $this->actingAs($this->employee)->get(route('planning.show', $plan))->assertOk()
            ->assertSeeInOrder(['Returned for correction', 'Correct the teaching schedule', 'Review my success indicators', 'Resubmit commitments for review']);
        $this->get(route('planning.index'))->assertOk()->assertSee('Correct my IPCR');
        $this->post(route('planning.transition', [$plan, 'submit']))->assertSessionHasNoErrors();
        $this->assertNull($plan->fresh()->latestCorrection());
    }

    public function test_current_capacity_and_changes_to_the_parent_are_checked_before_submission(): void
    {
        $source = $this->source();
        $this->generate()->assertSessionHasNoErrors();
        $plan = $this->draft();
        $this->actingAs($this->plans['upcr']->office->head)->post(route('planning.driver', $source), [
            'office_id' => $plan->office_id, 'employee_id' => $this->employee->id, 'name' => 'Teaching load', 'value' => 4, 'capacity' => 2, 'source' => 'New schedule', 'valid_until' => today()->addYear()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->employee)->get(route('planning.index'))->assertSee('exceeds recorded capacity of 2');
        $this->post(route('planning.transition', [$plan, 'submit']))->assertSessionHasErrors('planning');
        $this->actingAs($this->plans['upcr']->office->head)->post(route('planning.target-update', $source), [
            'source_target_id' => $source->parent_target_id, 'quantity' => 9, 'weight' => 20, 'override_reason' => 'Reallocate one class',
        ])->assertSessionHasNoErrors();
        $line = $plan->targets()->sole();
        $this->assertTrue($line->needs_reconciliation);
        $this->actingAs($this->employee)->get(route('planning.show', $plan))->assertOk()->assertSee('Current source');
        $this->post(route('planning.target-update', $line), ['source_target_id' => $source->id, 'quantity' => 2, 'weight' => 20, 'override_reason' => 'Confirmed capacity'])->assertSessionHasNoErrors();
        $this->assertFalse($line->fresh()->needs_reconciliation);
        $this->post(route('planning.transition', [$plan, 'submit']))->assertSessionHasNoErrors();
    }

    public function test_second_owner_can_switch_to_contributor_after_return(): void
    {
        $source = $this->source('shared', false);
        DB::table('target_eligibilities')->insert(['performance_target_id' => $source->id, 'office_id' => $this->other->office_id, 'employee_id' => $this->other->id, 'reason' => 'Same team', 'confirmed_by' => $this->plans['upcr']->prepared_by]);
        foreach ($this->plans as $parent) {
            $this->engine->submit($parent, $parent->office->head);
            $this->engine->approve($parent->fresh(), $parent->reviewer, ['pmt_reviewer' => 'Test PMT', 'university_approver' => 'Test approver', 'approved_on' => '2026-11-01', 'evidence' => 'test-only.pdf']);
        }
        foreach ([$this->employee, $this->other] as $person) {
            $info = app(FacultyIpcr::class)->choices($person)[0];
            $this->actingAs($person)->post(route('planning.generate-ipcr', $this->cycle), ['token' => $info['token'], 'shared' => [$source->id => 'owner']])->assertSessionHasNoErrors();
            $p = CommitmentPlan::where('employee_id', $person->id)->sole();
            $this->post(route('planning.transition', [$p, 'agree']), ['confirmed' => 1, 'agreement_token' => $p->fresh()->agreementToken()])->assertSessionHasNoErrors();
            $this->post(route('planning.transition', [$p, 'submit']))->assertSessionHasNoErrors();
        }
        $first = $this->draft();
        $this->actingAs($first->reviewer)->post(route('planning.transition', [$first, 'approve']))->assertSessionHasNoErrors();
        $this->post(route('planning.transition', [$p, 'approve']))->assertSessionHasErrors();
        $this->post(route('planning.transition', [$p, 'return']), ['reason' => 'Switch to contributor'])->assertSessionHasNoErrors();
        $this->actingAs($this->other)->get(route('planning.show', $p))->assertOk()->assertSee('name="shared_role"', false);
        $line = $p->targets()->sole();
        $this->post(route('planning.target-update', $line), ['source_target_id' => $source->id, 'weight' => 20, 'quantity' => 1, 'shared_role' => 'contributor', 'override_reason' => 'Owner confirmed'])->assertSessionHasNoErrors();
        $this->assertTrue($line->fresh()->contributes_only);
        $this->assertEquals(0, $line->fresh()->quantity);
        $this->post(route('planning.transition',[$p, 'submit']))->assertSessionHasNoErrors();
        $this->assertSame('submitted',$p->fresh()->state);
    }

    public function test_manual_and_generated_shares_use_the_same_personal_measure(): void
    {
        $source = $this->source();
        $source->update(['success_indicator' => 'Conduct 10 laboratory classes']);
        $plan = $this->engine->createPlan($this->employee, $this->cycle, $this->employee->office, 'ipcr', $this->plans['upcr'], $this->employee);
        $this->post(route('planning.target', $plan), [
            'parent_target_id' => $source->id, 'quantity' => 4, 'weight' => 15, 'override_reason' => 'Four scheduled sessions',
        ])->assertSessionHasNoErrors();
        $line = $plan->targets()->sole();
        $this->assertSame('4 classes by Jun 15, 2027. Attendance recorded', $line->success_indicator);
        $this->assertSame($source->success_indicator, $line->allocation_basis['upcr_indicator']);
        $this->post(route('planning.transition', [$plan, 'submit']))->assertSessionHasNoErrors();
    }
}
