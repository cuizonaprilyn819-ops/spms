<?php

namespace Tests\Feature;

use App\Jobs\PreparePcrSuggestions;
use App\Jobs\ScanTargetConflicts;
use App\Models\Campus;
use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\PerformanceTarget;
use App\Models\PlanningGrant;
use App\Models\PlanningOutput;
use App\Models\TargetConflictScan;
use App\Models\TargetProposal;
use App\Models\TargetScopeDraft;
use App\Models\User;
use App\Notifications\TargetProposalNotification;
use App\Notifications\TargetConflictNotification;
use App\Services\AiAssistant;
use App\Services\CommitmentPlanning;
use App\Services\GuidedTargetPlanning;
use App\Services\PlanningOrganization;
use App\Services\TargetConflictReview;
use App\Services\TargetConflictRules;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CampusPlanningFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $employee;

    private Office $university;

    private Office $campus;

    private Office $otherCampus;

    private Office $department;

    private Office $unit;

    private EvaluationCycle $cycle;

    private CommitmentPlanning $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->engine = app(CommitmentPlanning::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Administrator');
        $this->university = $this->office('office', null, null);
        $north = Campus::create(['name' => 'North campus', 'code' => 'NORTH']);
        $south = Campus::create(['name' => 'South campus', 'code' => 'SOUTH']);
        $this->campus = $this->office('office', $this->university, $north);
        $this->otherCampus = $this->office('office', $this->university, $south);
        $this->department = $this->office('division', $this->campus, $north);
        $this->unit = $this->office('unit', $this->department, $north);
        $this->employee = User::factory()->create(['office_id' => $this->unit->id, 'planning_duties' => 'Arrange international student exchange deployments']);
        $this->employee->assignRole('Employee');
        $this->cycle = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::FIRST_SEMESTER, 'status' => 'open',
            'planning_enabled' => true, 'multi_campus_enabled' => true, 'planning_root_level' => 'campus']);
    }

    private function office(string $level, ?Office $parent, ?Campus $campus): Office
    {
        $office = Office::factory()->create(['campus' => null, 'campus_id' => $campus?->id, 'organization_scope' => $campus ? 'campus' : 'university',
            'planning_level' => $level, 'parent_office_id' => $parent?->id, 'mandate' => 'Manage international student exchange deployments',
            'hierarchy_verified_at' => now(), 'planning_reviewer_id' => $this->admin->id]);
        $head = User::factory()->create(['office_id' => $office->id, 'planning_duties' => 'Manage and verify international student exchange deployments']);
        $head->assignRole(match ($level) {
            'office' => 'Campus Director',
            'division' => 'Division Head',
            'unit' => 'Unit Head',
        });
        $office->update(['head_id' => $head->id]);

        return $office->fresh();
    }

    private function data(): array
    {
        return ['target' => '2 exchange students deployed abroad', 'success_indicator' => 'Deploy two students with verified documents by the deadline',
            'measurement' => 'count', 'quantity' => 2, 'unit' => 'students', 'whole_numbers' => true, 'weight' => 10, 'deadline' => '2027-06-30',
            'standards' => 'Verified exchange and travel documents', 'source_evidence' => 'Synthetic training target only',
            'coverage' => 'campus', 'campus_ids' => [$this->campus->campus_id], 'recipient_ids' => [$this->department->id],
            'quantity_basis' => 'total', 'matching_reason' => 'Recorded exchange deployment duties'];
    }

    private function root(): CommitmentPlan
    {
        return $this->engine->createPlan($this->campus->head, $this->cycle, $this->campus, 'opcr', null);
    }

    private function workspacePlanner(): User
    {
        $planner = User::factory()->create(['office_id' => $this->unit->id])->assignRole('Planning Officer');
        PlanningGrant::create(['user_id' => $planner->id, 'scope' => 'campus', 'campus_id' => $this->campus->campus_id,
            'granted_by' => $this->admin->id, 'reason' => 'Campus planning']);
        $this->campus->update(['planning_reviewer_id' => $planner->id]);
        $this->department->update(['planning_reviewer_id' => $this->campus->head_id]);
        return $planner;
    }

    private function uploadOpcr(User $user, string $name = 'Main Campus OPCR.pdf')
    {
        return $this->actingAs($user)->post(route('target-documents.store'), [
            'evaluation_cycle_id' => $this->cycle->id,
            'file' => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\nCampus OPCR synthetic test"),
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_shared_opcr_director_upload_planner_analysis_and_alternating_assignments(): void
    {
        $planner = $this->workspacePlanner();
        $director = $this->campus->head;
        $this->actingAs($director)->get(route('planning.index'))->assertOk()->assertSee('Shared campus OPCR')
            ->assertSee('Upload document')->assertDontSee('Add a target manually');
        $this->uploadOpcr($director);
        $doc = \App\Models\TargetDocument::sole();
        $this->assertSame($this->campus->id, $doc->workspace_office_id);
        $this->assertSame($director->id, $doc->created_by);
        $this->uploadOpcr($planner, 'renamed.pdf')->assertRedirect(route('target-documents.show', $doc));
        $this->assertDatabaseCount('target_documents', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles('target-documents'));
        $this->get(route('planning.index'))->assertOk()->assertSee($doc->original_name);
        $this->get(route('target-documents.download', $doc))->assertOk();
        $this->delete(route('target-documents.destroy', $doc))->assertForbidden();
        $this->mock(\App\Services\TargetDocumentAi::class, fn ($mock) => $mock->shouldReceive('analyze')->once()->andReturn([
            'summary' => 'Two campus targets', 'targets' => [
                ['title' => 'Deploy students', 'target_value' => 2],
                ['title' => 'Report exchange visits', 'target_value' => 2],
            ],
        ]));
        $this->post(route('target-documents.analyze', $doc))->assertSessionHasNoErrors();
        [$first, $second] = $doc->drafts()->orderBy('id')->get();
        $this->get(route('target-documents.show', $doc))->assertOk()->assertSee('Campus OPCR uploaded')
            ->assertSee('AI document analysis generated')->assertDontSee('Delete document')
            ->assertDontSee($this->otherCampus->head->name)->assertSee($this->employee->name);
        $payload = [...$this->data(), 'confirmed' => 1, 'person_shares' => [$this->employee->id => 2]];
        $this->actingAs($director)->post(route('target-drafts.assign-inline', $first), $payload)
            ->assertSessionHasNoErrors()->assertRedirect(route('target-documents.show', $doc).'#assign-target-'.$second->id);
        $this->assertDatabaseCount('performance_targets', 4);
        $this->assertDatabaseHas('commitment_plans', ['level' => 'opcr', 'reviewer_id' => $planner->id,
            'assignment_approved_by' => $director->id, 'approval_method' => 'campus_director_assignment']);
        $personal = CommitmentPlan::where('level', 'ipcr')->sole();
        $this->assertTrue($personal->isPlannerAssigned());
        $this->assertSame($this->employee->id, $personal->report->prepared_by);
        $this->assertFalse($personal->isAssignedReviewer($this->employee));
        $opcr = CommitmentPlan::where('level', 'opcr')->sole();
        $this->assertFalse($opcr->isAssignedReviewer($director));
        $this->assertTrue($opcr->isAssignedReviewer($planner));
        $this->assertSame($this->department->head_id, CommitmentPlan::where('level', 'dpcr')->sole()->report->prepared_by);
        foreach ([$director, $planner, $this->admin] as $viewer) {
            $page = $this->actingAs($viewer)->get('/dashboard')->assertOk()->assertSee('1 of 2 assigned · 1 remaining')
                ->assertSee('Shared OPCR assignments')->assertSee('50%');
            $this->assertSame(['Campus OPCR', 'DPCR', 'UPCR', 'IPCR'], $page->viewData('monitor')['levels']->keys()->all());
        }
        foreach ([$this->employee, $this->otherCampus->head] as $viewer) {
            $this->actingAs($viewer)->get('/dashboard')->assertOk()->assertDontSee('Shared OPCR assignments');
        }
        $this->actingAs($planner)->get(route('target-documents.index'))->assertOk()->assertSee('1 of 2 assigned');
        $this->get(route('target-documents.show', $doc))->assertOk()->assertSee('OPCR target reviewed and assigned');
        $this->post(route('target-drafts.assign-inline', $first), $payload)->assertSessionHas('status', fn ($v) => str_contains($v, 'already assigned'));
        $this->assertDatabaseCount('performance_targets', 4);
        $this->post(route('target-drafts.assign-inline', $second), [...$payload, 'target' => 'Report exchange visits',
            'success_indicator' => 'Submit two reports', 'source_evidence' => 'Reports on visits'])
            ->assertSessionHasNoErrors()->assertRedirect(route('target-documents.show', $doc).'#assignment-complete');
        $this->assertDatabaseCount('performance_targets', 8);
        $this->assertDatabaseCount('commitment_plans', 4);
        foreach ([$director, $planner] as $actor) {
            $this->assertDatabaseHas('workflow_audits', ['subject_id' => $doc->id, 'action' => 'OPCR target reviewed and assigned', 'actor_id' => $actor->id]);
        }
        $this->actingAs($director)->delete(route('target-documents.destroy', $doc))->assertSessionHasErrors('document');
        Storage::disk('local')->assertExists($doc->path);
    }

    public function test_shared_opcr_is_bound_to_the_verified_campus_and_preserves_private_uploads(): void
    {
        $planner = $this->workspacePlanner();
        $director = $this->campus->head;
        $this->uploadOpcr($planner);
        $doc = \App\Models\TargetDocument::sole();
        $doc->update(['status' => 'review']);
        $draft = $doc->drafts()->create(['proposal' => ['title' => 'Deploy students', 'target_value' => 2]]);
        $private = \App\Models\TargetDocument::create(['created_by' => $planner->id, 'evaluation_cycle_id' => $this->cycle->id,
            'original_name' => 'Private source.pdf', 'path' => 'old.pdf', 'mime_type' => 'application/pdf', 'status' => 'review']);
        $show = route('target-documents.show', $doc);
        $assign = route('target-drafts.assign-inline', $draft);
        $this->actingAs($this->employee)->get($show)->assertForbidden();
        $this->actingAs($this->otherCampus->head)->get($show)->assertForbidden();
        $this->get(route('target-documents.index'))->assertOk()->assertDontSee($doc->original_name);
        $this->post($assign)->assertForbidden();
        $this->get(route('target-documents.download', $doc))->assertForbidden();
        $this->actingAs($director)->get(route('target-documents.show', $private))->assertForbidden();
        $this->get(route('target-documents.index'))->assertOk()->assertSee($doc->original_name)->assertDontSee($private->original_name);
        $this->post(route('target-drafts.manual'))->assertForbidden();
        $this->post(route('target-documents.approve-assignments', $doc))->assertForbidden();
        $foreign = $this->engine->createPlan($this->otherCampus->head, $this->cycle, $this->otherCampus, 'opcr', null);
        $payload = [...$this->data(), 'confirmed' => 1, 'recipient_type' => 'office', 'office_shares' => [$this->unit->id => 2]];
        $this->post($assign, [...$payload, 'plan_id' => $foreign->id])->assertForbidden();
        $this->post($assign, [...$payload, 'office_shares' => [$this->otherCampus->id => 2]])->assertSessionHasErrors('assignment');
        $this->post($assign, [...$payload, 'proposal_version' => 'stale'])->assertSessionHas('status', fn ($v) => str_contains($v, 'changed'));
        $this->assertDatabaseCount('performance_targets', 0);
        $this->post($assign, [...$payload, 'proposal_version' => $draft->fresh()->proposalVersion()])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('performance_targets', 3);
        $this->assertDatabaseCount('ipcrs', 0);
        PlanningGrant::where('user_id', $planner->id)->delete();
        $this->actingAs($planner)->get($show)->assertForbidden();
        $this->get(route('target-documents.show', $private))->assertOk();
        $this->cycle->update(['status' => 'closed']);
        $this->actingAs($director)->post($assign, $payload)->assertSessionHasErrors('evaluation_cycle_id');
        $this->assertDatabaseCount('performance_targets', 3);
    }

    public function test_shared_opcr_director_analysis_uses_only_the_verified_campus_catalogue(): void
    {
        $planner = $this->workspacePlanner();
        $this->uploadOpcr($planner);
        $doc = \App\Models\TargetDocument::sole();
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test-key', 'spms.ai.model' => 'test-model']);
        $this->mock(\App\Services\PlanningPdfPages::class, fn ($mock) => $mock->shouldReceive('content')->once()
            ->andReturn([['type' => 'input_text', 'text' => 'Main Campus OPCR. Exchange students.']]));
        $target = ['source_layout' => 'other', 'title' => 'Exchange visits', 'success_indicator' => 'Two visits',
            'target_value' => 2, 'unit_of_measure' => 'visits', 'weight' => 10, 'weight_reason' => 'Printed',
            'deadline' => '2027-06-30', 'source_excerpt' => 'Exchange visits', 'cd_only' => false,
            'classification_reason' => 'Campus work', 'suggested_offices' => [['office_id' => $this->unit->id, 'reason' => 'Visits']],
            'suggested_people' => [['user_id' => $this->employee->id, 'quantity' => 2, 'reason' => 'Assigned duties']]];
        $result = ['summary' => 'For this campus', 'warnings' => '', 'targets' => [$target]];
        $content = [['type' => 'output_text', 'text' => json_encode($result)]];
        Http::fakeSequence()->push(['status' => 'completed', 'output' => [['type' => 'message', 'content' => $content]]]);
        $this->actingAs($this->campus->head)->post(route('target-documents.analyze', $doc))->assertRedirect();
        $this->assertSame('review', $doc->fresh()->status, $doc->fresh()->error ?? '');
        Http::assertSent(function ($request) {
            $context = collect($request['input'][0]['content'])
                ->map(fn ($item) => json_decode($item['text'] ?? '', true))
                ->first(fn ($item) => isset($item['evaluation_period'], $item['offices']));
            if (!$context) return false;
            $offices = array_column($context['offices'], 'id');
            return $context['evaluation_period']['selected_campus'] === 'North campus'
                && in_array($this->unit->id, $offices) && !in_array($this->otherCampus->id, $offices)
                && in_array($this->employee->id, array_column($context['personnel'], 'user_id'));
        });
        $this->actingAs($planner)->post(route('target-drafts.assign-inline', $doc->drafts()->sole()),
            [...$this->data(), 'confirmed' => 1, 'person_shares' => [$this->employee->id => 2]])->assertSessionHasNoErrors();
        $this->assertSame($this->campus->head_id, CommitmentPlan::where('level', 'opcr')->sole()->report->prepared_by);
    }

    private function approve(CommitmentPlan $plan): void
    {
        $this->engine->submit($plan, User::findOrFail($plan->prepared_by));
        if ($plan->employee_id) {
            $plan->update(['agreed_at' => now()]);
        }
        $this->engine->approve($plan->fresh(), $this->admin, ['pmt_reviewer' => 'Test PMT', 'university_approver' => 'Test approver', 'approved_on' => '2026-11-01', 'evidence' => 'test-only.pdf']);
        $plan->refresh();
    }

    public function test_director_can_view_approved_peer_plans_in_the_same_campus(): void
    {
        $peer = $this->office('office', $this->university, $this->campus->campusRecord);
        $peerPlan = $this->engine->createPlan($peer->head, $this->cycle, $peer, 'opcr', null);
        $foreignPlan = $this->engine->createPlan($this->otherCampus->head, $this->cycle, $this->otherCampus, 'opcr', null);
        $director = $this->campus->head;
        $organization = app(PlanningOrganization::class);

        $this->assertFalse($organization->canView($director, $peerPlan));
        $peerPlan->update(['state' => 'approved']);
        $foreignPlan->update(['state' => 'approved']);
        $this->assertTrue($organization->canView($director, $peerPlan));
        $this->assertFalse($organization->canPrepare($director, $peerPlan));
        $this->assertFalse($organization->canView($director, $foreignPlan));
        $this->assertSame([$peerPlan->id], $organization->visiblePlans($director)->pluck('id')->all());
    }

    public function test_campus_root_runs_the_full_downward_chain_without_a_university_opcr(): void
    {
        $root = $this->root();
        $line = $this->engine->addTarget($root, $this->campus->head, app(GuidedTargetPlanning::class)->normalize($root, $this->data()));
        $this->assertNull($root->parent_id);
        $this->assertSame('Campus OPCR', $root->level_label);
        $this->approve($root);
        $plans = [$root];
        $targets = [$line];
        foreach ([['dpcr', $this->department, null], ['upcr', $this->unit, null], ['ipcr', $this->unit, $this->employee]] as [$level, $office, $person]) {
            DB::table('target_eligibilities')->updateOrInsert(['performance_target_id' => $line->id, 'office_id' => $office->id, 'employee_id' => $person?->id], ['reason' => 'Verified exchange duties', 'confirmed_by' => $this->admin->id]);
            $parent = end($plans);
            $actor = $person ?? $office->head;
            $plan = $this->engine->createPlan($actor, $this->cycle, $office, $level, $parent, $person);
            $line = $this->engine->addTarget($plan, $actor, ['target' => 'Arrange the assigned student exchanges', 'quantity' => 2, 'weight' => 10], $line);
            $this->approve($plan);
            $plans[] = $plan;
            $targets[] = $line;
        }
        $this->actingAs($this->employee)->post(route('planning.output', $line), ['reference' => 'DEMO-BATCH-2', 'quantity' => 2, 'details' => 'Two simulated exchange deployments', 'evidence' => UploadedFile::fake()->create('demo.png', 1, 'image/png')])->assertRedirect()->assertSessionHasNoErrors();
        $output = PlanningOutput::sole();
        $this->actingAs($this->admin)->post(route('planning.output-validate', $output))->assertRedirect()->assertSessionHasNoErrors();
        foreach ($targets as $target) {
            $this->assertEquals(2, $this->engine->summary($target)['validated']);
            $this->assertEquals($targets[0]->id, $target->root_target_id);
        }
        $this->assertSame(4, CommitmentPlan::count());
        $this->assertSame(1, PlanningOutput::count());
        $this->get(route('planning.show', $root))->assertOk()->assertSee('Campus OPCR')->assertDontSee('University OPCR');
        $export = $this->get(route('planning.export', [$root, 'excel']))->assertOk();
        $this->assertStringContainsString('Campus OPCR', $export->streamedContent());
        $this->assertSame('draft', $root->report->fresh()->status);
    }

    public function test_manual_and_document_targets_share_the_opcr_review_route(): void
    {
        $root = $this->root();
        $planner = $this->admin;
        $data = $this->data();
        $entry = ['evaluation_cycle_id' => $this->cycle->id, 'title' => $data['target'], 'success_indicator' => $data['success_indicator'], 'target_value' => $data['quantity'], 'unit_of_measure' => $data['unit']];
        $this->actingAs($planner)->post(route('target-drafts.manual'), $entry)->assertSessionHasNoErrors()->assertRedirect();
        $manual = \App\Models\TargetDocument::sole()->drafts()->sole();
        $source = \App\Models\TargetDocument::create(['created_by' => $planner->id, 'evaluation_cycle_id' => $this->cycle->id,
            'original_name' => 'plan.pdf', 'path' => 'plan.pdf', 'mime_type' => 'application/pdf', 'status' => 'review']);
        $document = $source->drafts()->create(['proposal' => [...$manual->proposal, 'source_excerpt' => 'Approved source passage for review']]);

        foreach ([$manual, $document] as $input) {
            $review = route('target-drafts.review', ['draft' => $input, 'plan' => $root->id]);
            $this->get($review)->assertOk()->assertSee('Review target')->assertSee('Responsible departments')->assertDontSee('Assign to offices');
            $this->from($review)->post(route('planning.scope-store', $root), [...$data, 'document_draft_id' => $input->id, 'unified_review' => 1])
                ->assertSessionHasNoErrors()->assertRedirect($review);
            $this->get($review)->assertOk()->assertSee('Calculated commitment')->assertSee('Add to OPCR draft');
            $scope = TargetScopeDraft::where('document_draft_id', $input->id)->sole();
            $this->post(route('planning.scope-confirm', $scope), ['confirmed' => 1])->assertSessionHasNoErrors()->assertRedirect();
            $this->assertNotNull($input->fresh()->performance_target_id);
        }
        $this->assertSame('draft', $root->fresh()->state);
        $this->assertSame($data['source_evidence'], PerformanceTarget::findOrFail($manual->fresh()->performance_target_id)->source_evidence);
        $this->assertStringContainsString('Approved source passage for review', PerformanceTarget::findOrFail($document->fresh()->performance_target_id)->source_evidence);
    }

    public function test_document_prefill_maps_supported_units_to_verified_branches_and_confirms_edited_values_once(): void
    {
        $root = $this->root();
        $document = \App\Models\TargetDocument::create(['created_by' => $this->admin->id, 'evaluation_cycle_id' => $this->cycle->id,
            'original_name' => 'source.pdf', 'path' => 'source.pdf', 'mime_type' => 'application/pdf', 'status' => 'review']);
        $input = $document->drafts()->create(['proposal' => ['title' => 'Extracted title', 'success_indicator' => 'Two documented deployments',
            'source_excerpt' => 'Source passage', 'suggested_offices' => [
                ['office_id' => $this->unit->id, 'reason' => 'Recorded deployment duties'],
                ['office_id' => $this->otherCampus->id, 'reason' => 'Outside this campus'],
            ]]]);
        $prefill = app(GuidedTargetPlanning::class)->documentPrefill($root, $input->proposal);
        $this->assertSame([$this->department->id], $prefill['recipient_ids']);
        $this->assertSame([$this->campus->campus_id], $prefill['campus_ids']);
        $this->assertStringContainsString('Recorded deployment duties', $prefill['matching_reason']);
        $this->assertSame('Two documented deployments', $prefill['standards']);
        $this->assertSame([], $prefill['allocation_quantities']);
        $direct = app(GuidedTargetPlanning::class)->documentPrefill($root, ['suggested_offices' => [
            ['office_id' => $this->department->id, 'reason' => 'Source allocation', 'allocated_target_value' => 2],
        ]]);
        $this->assertSame([$this->department->id => 2], $direct['allocation_quantities']);
        $data = [...$this->data(), 'document_draft_id' => $input->id, 'confirm_now' => 1, 'target' => 'Human edited title',
            'allocation_quantities' => [$this->department->id => 2]];
        $this->actingAs($this->admin)->post(route('planning.scope-store', $root), $data)->assertSessionHasErrors('confirmed');
        $this->assertDatabaseCount('target_scope_drafts', 0);
        $this->post(route('planning.scope-store', $root), [...$data, 'confirmed' => 1])->assertSessionHasNoErrors()->assertRedirect(route('planning.show', $root));
        $target = PerformanceTarget::findOrFail($input->fresh()->performance_target_id);
        $this->assertSame('Human edited title', $target->target);
        $this->assertEquals(2, $target->scope_metadata['allocation_quantities'][$this->department->id]);
        $this->assertSame('draft', $root->fresh()->state);
        $this->assertDatabaseHas('target_eligibilities', ['performance_target_id' => $target->id, 'office_id' => $this->department->id]);
        $this->post(route('planning.scope-store', $root), [...$data, 'confirmed' => 1])->assertForbidden();
        $this->assertDatabaseCount('performance_targets', 1);
        $this->assertDatabaseCount('target_scope_drafts', 1);
    }

    public function test_reviewed_department_shares_cannot_exceed_total_or_include_another_branch(): void
    {
        $root = $this->root();
        $this->actingAs($this->admin);
        foreach ([[$this->department->id => 3], [$this->otherCampus->id => 1], [$this->department->id => 1.5]] as $shares) {
            $this->post(route('planning.scope-store', $root), [...$this->data(), 'allocation_quantities' => $shares,
                'confirm_now' => 1, 'confirmed' => 1])->assertSessionHasErrors('scope');
        }
        $this->assertDatabaseCount('performance_targets', 0);
        $this->assertDatabaseCount('target_scope_drafts', 0);
    }

    public function test_document_page_assigns_distinct_personnel_shares_through_linked_drafts_and_stays_on_document(): void
    {
        $root = $this->root();
        $planner = User::factory()->create(['office_id' => $this->campus->id]);
        $planner->assignRole('Planning Officer');
        PlanningGrant::create(['user_id' => $planner->id, 'scope' => 'campus', 'campus_id' => $this->campus->campus_id,
            'granted_by' => $this->admin->id, 'reason' => 'Testing document assignment']);
        $doc = \App\Models\TargetDocument::create(['created_by' => $planner->id, 'evaluation_cycle_id' => $this->cycle->id,
            'original_name' => 'targets.pdf', 'path' => 'targets.pdf', 'mime_type' => 'application/pdf', 'status' => 'review']);
        $proposal = ['title' => 'Two deployments', 'success_indicator' => 'Two documented deployments', 'source_excerpt' => 'Source',
            'target_value' => 2, 'unit_of_measure' => 'students', 'deadline' => '2027-06-30', 'weight' => 10];
        $draft = $doc->drafts()->create(['proposal' => $proposal]);
        $next = $doc->drafts()->create(['proposal' => $proposal]);
        $this->actingAs($planner)->get(route('target-documents.show', $doc))->assertOk()->assertSee('Assign and next target')
            ->assertSee('More details')->assertDontSee('Choose an editable OPCR');
        $payload = [...$this->data(), 'person_shares' => [$this->employee->id => 1, $this->unit->head_id => 1], 'confirmed' => 1];
        $this->post(route('target-drafts.assign-inline', $draft), $payload)->assertSessionHasNoErrors()
            ->assertRedirect(route('target-documents.show', $doc).'#assign-target-'.$next->id);
        $this->assertNotNull($draft->fresh()->performance_target_id);
        $this->assertSame($proposal, $draft->fresh()->proposal['original_extraction']);
        $this->assertDatabaseCount('commitment_plans', 5);
        $this->assertDatabaseCount('performance_targets', 5);
        $this->assertDatabaseCount('target_eligibilities', 4);
        foreach (CommitmentPlan::all() as $plan) {
            $this->assertSame('approved', $plan->state);
            $this->assertTrue($plan->isPlannerAssigned());
            $this->assertNull($plan->agreed_at);
            $this->assertSame('draft', $plan->report->status);
        }
        $this->assertEquals(2, CommitmentPlan::where('level', 'upcr')->sole()->targets()->sole()->quantity);
        $this->post(route('target-drafts.assign-inline', $draft), $payload)
            ->assertRedirect(route('target-documents.show', $doc).'#assign-target-'.$next->id)
            ->assertSessionHas('status', 'This target was already assigned. No changes were made. Continue with the next target.');
        $this->assertSame('approved', $root->fresh()->state);
        $this->assertNull($next->fresh()->performance_target_id);
        $this->assertDatabaseCount('performance_targets', 5);
        $invalid = [...$payload, 'person_shares' => [$this->employee->id => 3]];
        $this->post(route('target-drafts.assign-inline', $next), $invalid)->assertSessionHasErrors('assignment');
        $this->assertNull($next->fresh()->performance_target_id);
        $this->assertDatabaseCount('performance_targets', 5);
        CommitmentPlan::where('level', 'upcr')->update(['state' => 'approved', 'approval_method' => null]);
        $this->post(route('target-drafts.assign-inline', $next), [...$payload, 'target' => 'Different source target', 'source_evidence' => 'Different source passage'])->assertSessionHasErrors('planning');
        $this->assertNull($next->fresh()->performance_target_id);
        $this->assertDatabaseCount('performance_targets', 5);
        $this->assertSame('approved', CommitmentPlan::where('level', 'upcr')->sole()->state);
        $planner->forceFill(['is_demo' => true])->save();
        $this->employee->forceFill(['is_demo' => true])->save();
        $this->unit->head->forceFill(['is_demo' => true])->save();
        $recipients = app(\App\Services\DocumentTargetAssignment::class)->recipients($planner);
        $this->assertEqualsCanonicalizing([$this->employee->id, $this->unit->head_id], $recipients->modelKeys());
    }

    public function test_personnel_only_target_gets_an_editable_office_suggestion_without_mutating_the_draft(): void
    {
        $this->root();
        $doc = \App\Models\TargetDocument::create(['created_by' => $this->admin->id, 'evaluation_cycle_id' => $this->cycle->id,
            'original_name' => 'targets.pdf', 'path' => 'targets.pdf', 'mime_type' => 'application/pdf', 'status' => 'review']);
        $proposal = ['title' => 'Two deployments', 'source_responsibility' => 'Employee', 'target_value' => 2, 'suggested_offices' => []];
        $draft = $doc->drafts()->create(['proposal' => $proposal]);
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.document_model' => 'test']);
        $response = fn ($id) => ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text',
            'text' => json_encode(['matches' => [['draft_id' => $draft->id, 'office_id' => $id, 'reason' => 'Deployment support']]])]]]]];
        Http::fakeSequence()->push($response($this->unit->id))->push($response($this->otherCampus->id));
        $url = route('target-documents.suggest-offices', $doc);
        $this->actingAs($this->admin)->post($url)->assertSessionHasNoErrors()->assertRedirect();
        $this->get(route('target-documents.show', $doc))->assertOk()->assertSee('AI suggested office')->assertSee('Deployment support');
        $this->post($url)->assertSessionHasErrors('office');
        $this->assertSame($proposal, $draft->fresh()->proposal);
        $this->assertDatabaseCount('performance_targets', 0);
    }

    public function test_inline_director_and_direct_division_employee_assignments(): void
    {
        $planner = User::factory()->create(['office_id' => $this->campus->id]);
        $planner->assignRole('Planning Officer');
        PlanningGrant::create(['user_id' => $planner->id, 'scope' => 'campus', 'campus_id' => $this->campus->campus_id,
            'granted_by' => $this->admin->id, 'reason' => 'Document assignment']);
        $this->campus->update(['planning_reviewer_id' => $planner->id]);
        $this->root();
        $doc = \App\Models\TargetDocument::create(['created_by' => $planner->id, 'evaluation_cycle_id' => $this->cycle->id,
            'original_name' => 'targets.pdf', 'path' => 'targets.pdf', 'mime_type' => 'application/pdf', 'status' => 'review']);
        $draft = $doc->drafts()->create(['proposal' => ['title' => 'Meetings', 'target_value' => 6, 'cd_only' => true]]);
        $this->actingAs($planner)->get(route('target-documents.show', $doc))->assertOk()
            ->assertDontSee('Campus Director only')->assertSee($this->campus->head->name)->assertSee('Assign and next target')
            ->assertSee('AI suggestion only')->assertSee('DPCR · Division')->assertSee('UPCR · Unit office');
        $url = route('target-drafts.assign-inline', $draft);
        $data = [...$this->data(), 'recipient_type' => 'individual', 'quantity' => 6, 'confirmed' => 1];
        $this->post($url, [...$data, 'person_shares' => [$this->otherCampus->head_id => 6]])->assertSessionHasErrors('assignment');
        $this->assertDatabaseCount('performance_targets', 0);
        $this->post($url, [...$data, 'person_shares' => [$this->campus->head_id => 6]])->assertSessionHasNoErrors()->assertRedirect();
        $rate = $doc->drafts()->create(['proposal' => ['title' => 'Reviews', 'cd_only' => true]]);
        $this->post(route('target-drafts.assign-inline', $rate), [...$data, 'target' => 'Reviews', 'measurement' => 'rate',
            'quantity' => 100, 'unit' => '%', 'person_shares' => [$this->campus->head_id => 100]])->assertSessionHasNoErrors();
        $personal = CommitmentPlan::where('level', 'ipcr')->sole();
        $this->assertSame($this->campus->head_id, $personal->employee_id);
        $this->assertSame($planner->id, $personal->reviewer_id);
        $this->assertSame('opcr', $personal->parent->level);
        $this->assertEquals([6, 100], $personal->targets()->orderBy('id')->pluck('quantity')->all());
        $this->assertDatabaseCount('commitment_plans', 2);
        $this->employee->update(['office_id' => $this->department->id]);
        $ordinary = $doc->drafts()->create(['proposal' => ['title' => 'ICT assistance', 'cd_only' => true]]);
        $this->post(route('target-drafts.assign-inline', $ordinary), [...$data, 'target' => 'ICT assistance',
            'person_shares' => [$this->employee->id => 6]])->assertSessionHasNoErrors();
        $this->assertSame('dpcr', CommitmentPlan::where('employee_id', $this->employee->id)->sole()->parent->level);
        $this->assertFalse($ordinary->fresh()->proposal['cd_only']);
        $this->assertTrue($ordinary->fresh()->proposal['original_extraction']['cd_only']);
        $mixed = $doc->drafts()->create(['proposal' => ['title' => 'Joint activity', 'cd_only' => true]]);
        $this->post(route('target-drafts.assign-inline', $mixed), [...$data, 'target' => 'Joint activity',
            'person_shares' => [$this->employee->id => 4, $this->campus->head_id => 2]])->assertSessionHasNoErrors();
        $this->assertEquals(2, $personal->targets()->where('target', 'Joint activity')->sole()->quantity);
        foreach ([$this->department, $this->unit] as $office) {
            $title = 'Office activity '.$office->id;
            $draft = $doc->drafts()->create(['proposal' => ['title' => $title, 'cd_only' => true]]);
            $this->post(route('target-drafts.assign-inline', $draft), [...$data, 'target' => $title,
                'recipient_type' => 'office', 'office_shares' => [$office->id => 6]])->assertSessionHasNoErrors();
            $this->assertFalse($draft->fresh()->proposal['cd_only']);
            $this->assertFalse($personal->targets()->where('target', $title)->exists());
            $this->assertTrue(CommitmentPlan::where('office_id', $office->id)->whereNull('employee_id')->sole()->targets()->where('target', $title)->exists());
        }
    }

    public function test_document_office_assignment_requires_a_root_and_stops_at_the_selected_unit(): void
    {
        $planner = User::factory()->create(['office_id' => $this->campus->id]);
        $planner->assignRole('Planning Officer');
        PlanningGrant::create(['user_id' => $planner->id, 'scope' => 'campus', 'campus_id' => $this->campus->campus_id,
            'granted_by' => $this->admin->id, 'reason' => 'Document assignment']);
        $doc = \App\Models\TargetDocument::create(['created_by' => $planner->id, 'evaluation_cycle_id' => $this->cycle->id,
            'original_name' => 'targets.pdf', 'path' => 'targets.pdf', 'mime_type' => 'application/pdf', 'status' => 'review']);
        $draft = $doc->drafts()->create(['proposal' => ['title' => 'Two deployments', 'target_value' => 2,
            'suggested_offices' => [['office_id' => $this->unit->id, 'allocated_target_value' => 2, 'reason' => 'Source unit match']]]]);
        $this->campus->update(['hierarchy_verified_at' => null, 'planning_reviewer_id' => $planner->id]);
        $this->actingAs($planner)->get(route('target-documents.show', $doc))->assertOk()->assertSee('Preview only');
        $this->campus->update(['hierarchy_verified_at' => now()]);
        $this->get(route('target-documents.show', $doc))->assertOk()->assertSee('will create the campus OPCR');
        $this->assertDatabaseCount('commitment_plans', 0);
        $this->get(route('target-documents.show', $doc))->assertOk()->assertSee('Source unit match')->assertDontSee('Preview only');
        $this->unit->update(['hierarchy_verified_at' => null]);
        $unassigned = User::factory()->create(['office_id' => null, 'name' => 'Registered without an office']);
        $this->get(route('target-documents.show', $doc))->assertOk()->assertSee('Add recipient (optional)')
            ->assertSee('Only one office is available')->assertDontSee('rows.office.length >=', false)
            ->assertDontSee('Registered without an office')->assertSee($this->employee->name)
            ->assertSee('Verify the office hierarchy for IPCR assignment.')->assertDontSee('rows.ipcr.length >=', false);
        $this->post(route('target-drafts.assign-inline', $draft), [...$this->data(), 'confirmed' => 1,
            'recipient_type' => 'individual', 'person_shares' => [$unassigned->id => 2]])->assertSessionHasErrors('assignment');
        $this->unit->update(['hierarchy_verified_at' => now()]);
        $payload = [...$this->data(), 'recipient_type' => 'office', 'confirmed' => 1];
        $url = route('target-drafts.assign-inline', $draft);
        $this->post($url, [...$payload, 'office_shares' => [$this->campus->id => 2]])->assertSessionHasErrors('assignment');
        $this->post($url, [...$payload, 'office_shares' => [$this->unit->id => 1, $this->department->id => 1]])->assertSessionHasErrors('assignment');
        $this->assertDatabaseCount('commitment_plans', 0);
        $this->post($url, [...$payload, 'office_shares' => [$this->unit->id => 2]])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('commitment_plans', 3);
        $this->assertDatabaseMissing('commitment_plans', ['level' => 'ipcr']);
        $this->post($url, [...$payload, 'office_shares' => [$this->unit->id => 2]])
            ->assertRedirect(route('target-documents.show', $doc).'#assignment-complete');
        $this->assertDatabaseCount('performance_targets', 3);
        $this->assertEquals($planner->id, CommitmentPlan::where('level', 'opcr')->sole()->reviewer_id);
        $this->assertEquals(2, CommitmentPlan::where('level', 'upcr')->sole()->targets()->sole()->quantity);
    }

    private function officeDraft(): \App\Models\TargetDocumentDraft
    {
        $planner = $this->workspacePlanner();
        $this->actingAs($planner);
        $document = \App\Models\TargetDocument::create(['created_by' => $planner->id, 'evaluation_cycle_id' => $this->cycle->id,
            'workspace_office_id' => $this->campus->id, 'original_name' => 'Office tests.pdf', 'path' => 'test.pdf',
            'mime_type' => 'application/pdf', 'status' => 'review']);
        return $document->drafts()->create(['proposal' => ['title' => 'Two deployments', 'target_value' => 2,
            'unit_of_measure' => 'students', 'success_indicator' => 'Deploy two students', 'source_excerpt' => 'Synthetic',
            'weight' => 10, 'deadline' => '2027-06-30', 'suggested_offices' => [['office_id' => $this->unit->id, 'reason' => 'Unit duty']]]]);
    }

    public function test_pcr_picker_uses_the_head_appointment_and_excludes_headless_and_unrelated_offices(): void
    {
        $draft = $this->officeDraft();
        $hr = $this->office('division', $this->campus, $this->campus->campusRecord);
        $hr->head->syncRoles('HR Head');
        $headless = $this->office('unit', $this->department, $this->campus->campusRecord);
        $excluded = $headless->head;
        $headless->update(['head_id' => null]);
        $page = $this->get(route('target-documents.show', $draft->document))->assertOk()
            ->assertSeeInOrder(['OPCR · Campus office', 'DPCR · Division', 'UPCR · Unit office', 'IPCR · Individual'])
            ->assertDontSee($headless->name)->assertDontSee($excluded->name)->assertDontSee($this->otherCampus->name);
        $html = $page->getContent();
        foreach (['opcr' => [$this->campus], 'dpcr' => [$this->department], 'upcr' => [$this->unit, $hr]] as $level => $offices) {
            $options = str(explode('data-recipient-level="'.$level.'"', $html, 2)[1])->before('</select>')->toString();
            foreach ([$this->campus, $this->department, $this->unit, $hr] as $candidate) {
                $this->assertSame(in_array($candidate, $offices, true), str_contains($options, e($candidate->name).' · '.e($candidate->head->name)));
            }
        }
        $page->assertSee($this->employee->name.' · '.$this->unit->name)->assertSee('Unit duty');
        $url = route('target-drafts.assign-inline', $draft);
        foreach ([['opcr', $hr], ['upcr', $this->department], ['dpcr', $hr], ['upcr', $headless], ['opcr', $this->otherCampus]] as [$level, $office]) {
            $this->post($url, [...$this->data(), 'confirmed' => 1, 'recipient_type' => $level,
                'office_shares' => [$office->id => 2]])->assertSessionHasErrors('assignment');
        }
        $this->assertDatabaseCount('commitment_plans', 0);
        $this->post($url, [...$this->data(), 'confirmed' => 1, 'recipient_type' => 'upcr',
            'office_shares' => [$hr->id => 2]])->assertSessionHasNoErrors();
        $hrPlan = CommitmentPlan::where('office_id', $hr->id)->sole();
        $this->assertSame('upcr', $hrPlan->generationTypeFor($hr->head->fresh()));
        $this->assertSame('opcr', $hrPlan->parent->level);
        $this->actingAs($hr->head)->get('/my-targets')->assertOk()->assertSee('UPCR');
        $this->get(route('planning.show', $hrPlan))->assertOk()->assertSee('Review all targets in this UPCR');
        $this->assertDatabaseMissing('commitment_plans', ['level' => 'ipcr']);
    }

    public function test_ipcr_selection_routes_a_campus_employee_directly_without_creating_an_extra_office(): void
    {
        $draft = $this->officeDraft();
        $staff = User::factory()->create(['office_id' => $this->campus->id, 'planning_duties' => 'Support campus events'])->assignRole('Employee');
        $this->post(route('target-drafts.assign-inline', $draft), [...$this->data(), 'confirmed' => 1,
            'recipient_type' => 'ipcr', 'person_shares' => [$staff->id => 2]])->assertSessionHasNoErrors();
        $plan = CommitmentPlan::where('level', 'ipcr')->sole();
        $this->assertSame($staff->id, $plan->employee_id);
        $this->assertSame('opcr', $plan->parent->level);
        $this->assertSame($this->campus->planning_reviewer_id, $plan->reviewer_id);
        $this->assertDatabaseCount('commitment_plans', 2);
        $this->actingAs($staff)->get('/my-targets')->assertOk()->assertSee('Review and accept');
    }

    public function test_head_can_split_an_accepted_office_target_once_and_employee_mov_rolls_up(): void
    {
        $this->unit->update(['planning_reviewer_id' => $this->department->head_id]);
        $draft = $this->officeDraft();
        $this->post(route('target-drafts.assign-inline', $draft), [...$this->data(), 'confirmed' => 1,
            'recipient_type' => 'upcr', 'office_shares' => [$this->unit->id => 2]])->assertSessionHasNoErrors();
        $parent = CommitmentPlan::where('level', 'upcr')->sole();
        $this->assertSame($this->department->head_id, $parent->reviewer_id);
        $target = $parent->targets()->sole();
        $second = User::factory()->create(['office_id' => $this->unit->id, 'planning_duties' => 'Student deployments'])->assignRole('Employee');
        $another = User::factory()->create(['office_id' => $this->department->id, 'planning_duties' => 'Other duties'])->assignRole('Employee');
        $url = route('planning.delegate', $target);
        $payload = ['confirmed' => 1, 'allocations' => [$this->employee->id => 1, $second->id => 1]];
        $this->actingAs($this->department->head)->post($url, $payload)->assertForbidden();
        $this->actingAs($this->employee)->post($url, $payload)->assertForbidden();
        $this->actingAs($this->unit->head)->post($url, $payload)->assertSessionHasErrors('assignment');
        $this->post(route('planning.transition', [$parent, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors();
        $this->get('/my-targets')->assertOk()->assertSee('Assign to employees');
        $this->get(route('planning.show', $parent))->assertOk()->assertSee($url, false)
            ->assertSee($second->name)->assertDontSee($another->name)
            ->assertDontSee('Confirm eligible offices or personnel')->assertDontSee('Confirm allocation input')
            ->assertDontSee('I checked the employees, their duties and allocations.')
            ->assertSee('type="submit" name="confirmed" value="1" :aria-busy="sending"', false);
        $this->assertDatabaseMissing('target_eligibilities', ['performance_target_id' => $target->id, 'employee_id' => $this->employee->id]);
        $this->post($url, ['allocations' => $payload['allocations']])->assertSessionHasErrors('confirmed');
        foreach ([[$another->id => 2], [$this->employee->id => 1], [$this->employee->id => 3],
            [$this->employee->id => 0.5, $second->id => 1.5], [$this->unit->head_id => 2]] as $shares) {
            $this->post($url, ['confirmed' => 1, 'allocations' => $shares])->assertSessionHasErrors('assignment');
        }
        $this->assertDatabaseMissing('commitment_plans', ['level' => 'ipcr']);
        $this->post($url, $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('target_eligibilities', ['performance_target_id' => $target->id, 'employee_id' => $this->employee->id,
            'office_id' => $this->unit->id, 'confirmed_by' => $this->unit->head_id]);
        $this->assertDatabaseCount('planning_drivers', 0);
        $this->post($url, $payload)->assertSessionHasErrors('assignment');
        $this->get(route('planning.show', $parent))->assertOk()->assertSee('Awaiting acceptance')
            ->assertSee($second->name)->assertDontSee($url, false);
        $this->get('/my-targets')->assertOk()->assertSee('Assigned to your team')->assertDontSee('Assign to employees')->assertDontSee('Upload MOV');
        $this->post(route('planning.output', $target), ['quantity' => 2, 'evidence' => $this->proofImage()])->assertStatus(422);
        $this->assertSame(2, CommitmentPlan::where('level', 'ipcr')->count());
        $this->assertEquals(0, $this->engine->summary($target)['unallocated']);
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test', 'spms.mov.connection' => 'sync']);
        Http::fake(['api.openai.com/*' => Http::response($this->quantityAiResponse(1, true, assigned: 1))]);
        foreach ([$this->employee, $second] as $person) {
            $this->actingAs($person);
            $plan = CommitmentPlan::where('employee_id', $person->id)->sole();
            $this->assertSame($parent->id, $plan->parent_id);
            $this->assertSame('office_head_assignment', $plan->approval_method);
            $this->assertSame($this->unit->head_id, $plan->reviewer_id);
            $this->assertSame($person->id, $plan->report->prepared_by);
            $this->assertNull($plan->agreed_at);
            $this->assertTrue($person->notifications->contains(fn ($n) => $n->data['plan_id'] === $plan->id));
            $child = $plan->targets()->sole();
            $this->assertSame($target->id, $child->parent_target_id);
            $this->assertEquals(1, $child->quantity);
            $this->assertEquals($target->deadline, $child->deadline);
            $this->assertEquals($target->weight, $child->weight);
            $this->get('/my-targets')->assertOk()->assertSee('Review and accept');
            $this->post(route('planning.transition', [$plan, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors();
            $this->post(route('planning.output', $child), ['quantity' => 1, 'evidence' => $this->proofImage()])->assertSessionHasNoErrors();
            $this->patch(route('report-workflow.submit', ['ipcr', $plan->report_id]))->assertSessionHasNoErrors()
                ->assertSessionHas('status', 'IPCR submitted for review. We notified '.$this->unit->head->name.'.');
            $notices = fn (User $user) => $user->notifications()->where('type', \App\Notifications\ReportWorkflowNotification::class)
                ->where('data->report_type', 'ipcr')->where('data->report_id', $plan->report_id);
            $this->assertSame('IPCR report submitted', $notices($this->unit->head)->sole()->data['title']);
            $this->assertSame(0, $notices($this->department->head)->count());
        }
        $this->assertEquals(2, $this->engine->summary($target)['reported']);
        $this->assertEquals(2, $this->engine->summary(PerformanceTarget::findOrFail($target->root_target_id))['reported']);
        $this->assertEquals(0, $this->engine->summary($target)['validated']);
        $this->actingAs($this->unit->head)->get(route('planning.show', $parent))->assertOk()
            ->assertSee($this->employee->name)->assertDontSee('Awaiting acceptance');
        $this->get(route('notifications.recent'), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee('IPCR report submitted');
    }

    public function test_delegation_validates_duties_and_capacity_and_preserves_existing_eligibility(): void
    {
        $draft = $this->officeDraft();
        $this->post(route('target-drafts.assign-inline', $draft), [...$this->data(), 'confirmed' => 1,
            'recipient_type' => 'upcr', 'office_shares' => [$this->unit->id => 2]])->assertSessionHasNoErrors();
        $plan = CommitmentPlan::where('level', 'upcr')->sole();
        $target = $plan->targets()->sole();
        $url = route('api.planning.delegate', $target);
        $payload = ['confirmed' => 1, 'allocations' => [$this->employee->id => 2]];
        $this->actingAs($this->unit->head)->post(route('planning.transition', [$plan, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors();
        $this->employee->update(['planning_duties' => null]);
        $this->postJson($url, $payload)->assertUnprocessable()->assertSee('no recorded duties');
        $this->assertDatabaseMissing('target_eligibilities', ['performance_target_id' => $target->id, 'employee_id' => $this->employee->id]);
        $this->employee->update(['planning_duties' => 'Arrange student exchanges']);
        $settings = route('planning.advanced-settings', ['target_id' => $target->id]);
        $this->get($settings)->assertOk()->assertSee($this->employee->name)->assertSee('Confirm relevance');
        $recipient = ['office_id' => $this->unit->id, 'employee_id' => $this->employee->id];
        $this->post(route('planning.eligibility', $target), $recipient + ['reason' => 'Exchange coordinator'])->assertRedirect($settings);
        $this->post(route('planning.driver', $target), $recipient + ['name' => 'Requests', 'source' => 'Prior term',
            'value' => 5, 'capacity' => 1, 'valid_until' => today()->addWeek()->toDateString()])->assertRedirect($settings);
        $this->get(route('planning.show', $plan))->assertOk()->assertViewHas('capacities',
            fn ($caps) => $caps->get($target->id)->sole()->capacity == 1);
        $this->postJson($url, $payload)->assertUnprocessable()->assertSee('recorded capacity');
        $this->assertDatabaseMissing('commitment_plans', ['level' => 'ipcr']);
        DB::table('planning_drivers')->where('performance_target_id', $target->id)->update(['valid_until' => today()->subDay()->toDateString()]);
        $this->postJson($url, $payload)->assertSuccessful();
        $this->assertDatabaseHas('target_eligibilities', $recipient + ['performance_target_id' => $target->id, 'reason' => 'Exchange coordinator']);
        $this->assertDatabaseCount('planning_drivers', 1);
        $ipcr = CommitmentPlan::where('level', 'ipcr')->sole();
        $this->get(route('planning.advanced-settings', ['target_id' => $ipcr->targets()->sole()->id]))->assertForbidden();
    }

    public function test_campus_office_receives_opcr_without_personal_assignment_and_can_delegate_a_rate(): void
    {
        $draft = $this->officeDraft();
        $this->post(route('target-drafts.assign-inline', $draft), [...$this->data(), 'confirmed' => 1,
            'recipient_type' => 'opcr', 'measurement' => 'rate', 'unit' => '%', 'quantity' => 90,
            'office_shares' => [$this->campus->id => 90]])->assertSessionHasNoErrors();
        $plan = CommitmentPlan::sole();
        $this->assertSame('opcr', $plan->level);
        $line = $plan->targets()->sole();
        $this->assertArrayNotHasKey('director_id', $line->scope_metadata);
        $person = User::factory()->create(['office_id' => $this->campus->id, 'planning_duties' => 'Student support'])->assignRole('Employee');
        $this->actingAs($this->campus->head)->post(route('planning.transition', [$plan, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors();
        $this->post(route('planning.delegate', $line), ['confirmed' => 1, 'allocations' => [$person->id => 45]])->assertSessionHasErrors('assignment');
        $this->post(route('planning.delegate', $line), ['confirmed' => 1, 'allocations' => [$person->id => 90]])->assertSessionHasNoErrors();
        $this->assertEquals(90, CommitmentPlan::where('employee_id', $person->id)->sole()->targets()->sole()->quantity);
    }

    public function test_division_head_can_delegate_to_a_secondary_employee_only_in_the_open_period(): void
    {
        $draft = $this->officeDraft();
        $this->post(route('target-drafts.assign-inline', $draft), [...$this->data(), 'confirmed' => 1,
            'recipient_type' => 'dpcr', 'office_shares' => [$this->department->id => 2]])->assertSessionHasNoErrors();
        $plan = CommitmentPlan::where('level', 'dpcr')->sole();
        $line = $plan->targets()->sole();
        $role = \Spatie\Permission\Models\Role::findByName('Employee');
        $this->employee->secondaryOfficeAppointment()->create(['office_id' => $this->department->id, 'role_id' => $role->id]);
        $key = $this->employee->id.'_office_'.$this->department->id.'_'.$role->id;
        $this->actingAs($this->department->head)->post(route('planning.transition', [$plan, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors();
        $url = '/api/planning/targets/'.$line->id.'/delegate';
        $data = ['confirmed' => 1, 'allocations' => [$key => 2]];
        $this->cycle->update(['status' => 'closed']);
        $this->postJson($url, $data)->assertUnprocessable();
        $this->assertDatabaseMissing('commitment_plans', ['level' => 'ipcr']);
        $this->cycle->update(['status' => 'open']);
        $this->postJson($url, $data)->assertSuccessful();
        $ipcr = CommitmentPlan::where('level', 'ipcr')->sole();
        $this->assertSame($plan->id, $ipcr->parent_id);
        $this->assertSame($this->department->head_id, $ipcr->reviewer_id);
        $this->assertSame($this->department->id, $ipcr->office_id);
        $this->assertSame($this->employee->id, $ipcr->employee_id);
        $this->actingAs($this->employee)->get('/my-targets')->assertDontSee($line->target);
        $this->withSession(['use_secondary_office' => [$this->department->id, $role->id]])
            ->get('/my-targets')->assertSee($line->target)->assertSee('Review and accept');
    }

    public function test_division_delegation_checks_employee_appointment_and_existing_work(): void
    {
        $draft = $this->officeDraft();
        $this->post(route('target-drafts.assign-inline', $draft), [...$this->data(), 'confirmed' => 1,
            'recipient_type' => 'dpcr', 'office_shares' => [$this->department->id => 2]])->assertSessionHasNoErrors();
        $plan = CommitmentPlan::where('level', 'dpcr')->sole();
        $line = $plan->targets()->sole();
        $role = \Spatie\Permission\Models\Role::findByName('Employee');
        $this->employee->secondaryOfficeAppointment()->create(['office_id' => $this->department->id, 'role_id' => $role->id]);
        $key = $this->employee->id.'_office_'.$this->department->id.'_'.$role->id;
        $this->actingAs($this->department->head)->post(route('planning.transition', [$plan, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors();
        $this->get(route('planning.show', $plan))->assertOk()->assertSee($key);
        $this->post(route('planning.delegate', $line), ['confirmed' => 1, 'allocations' => [$this->employee->id => 2]])->assertSessionHasErrors('assignment');
        $this->post(route('planning.output', $line), ['quantity' => 1, 'evidence' => $this->proofImage()])->assertSessionHasNoErrors();
        $this->post(route('planning.delegate', $line), ['confirmed' => 1, 'allocations' => [$key => 2]])->assertSessionHasErrors('assignment');
        $this->assertDatabaseMissing('commitment_plans', ['level' => 'ipcr']);
        $this->assertDatabaseCount('planning_outputs', 1);
    }

    public function test_inline_rate_assignment_inherits_the_standard_without_summing_percentages(): void
    {
        $root = $this->root();
        $planner = User::factory()->create(['office_id' => $this->campus->id])->assignRole('Planning Officer');
        PlanningGrant::create(['user_id' => $planner->id, 'scope' => 'campus', 'campus_id' => $this->campus->campus_id,
            'granted_by' => $this->admin->id, 'reason' => 'Testing rate assignment']);
        $doc = \App\Models\TargetDocument::create(['created_by' => $planner->id, 'evaluation_cycle_id' => $this->cycle->id,
            'original_name' => 'rates.pdf', 'path' => 'rates.pdf', 'mime_type' => 'application/pdf', 'status' => 'review']);
        $draft = $doc->drafts()->create(['proposal' => ['title' => 'Process 90% on time', 'source_excerpt' => '90% standard']]);
        $data = [...$this->data(), 'measurement' => 'rate', 'unit' => '%', 'quantity' => 90, 'plan_id' => $root->id,
            'person_shares' => [$this->employee->id => 90, $this->unit->head_id => 90], 'confirmed' => 1];
        $this->actingAs($planner)->post(route('target-drafts.assign-inline', $draft), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('performance_targets', 5);
        foreach (PerformanceTarget::all() as $target) {
            $this->assertEquals(90, $target->quantity);
            $this->assertSame('rate', $target->measurement);
        }
    }

    private function assignedEmployeeScenario(): array
    {
        $root = $this->root();
        $planner = User::factory()->create(['office_id' => $this->campus->id])->assignRole('Planning Officer');
        PlanningGrant::create(['user_id' => $planner->id, 'scope' => 'campus', 'campus_id' => $this->campus->campus_id,
            'granted_by' => $this->admin->id, 'reason' => 'Testing approval at assignment']);
        $document = \App\Models\TargetDocument::create(['created_by' => $planner->id, 'evaluation_cycle_id' => $this->cycle->id,
            'original_name' => 'assignment.pdf', 'path' => 'assignment.pdf', 'mime_type' => 'application/pdf', 'status' => 'review']);
        $draft = $document->drafts()->create(['proposal' => ['title' => 'Two deployments', 'source_excerpt' => 'Test source']]);
        $this->actingAs($planner)->post(route('target-drafts.assign-inline', $draft), [...$this->data(),
            'person_shares' => [$this->employee->id => 2], 'confirmed' => 1])->assertSessionHasNoErrors();
        $personal = CommitmentPlan::where('employee_id', $this->employee->id)->sole();

        return [$document, $planner, $personal, $personal->targets()->sole()];
    }

    private function readyForReview(): array
    {
        [, , $plan, $target] = $this->assignedEmployeeScenario();
        $this->actingAs($this->employee)->post(route('planning.transition', [$plan, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors();
        $output = $target->outputs()->create([
            'root_target_id' => $target->root_target_id, 'submitted_by' => $this->employee->id,
            'details' => 'Synthetic deployments', 'reference' => 'synthetic-1',
            'quantity' => 2, 'submission_mode' => 'cumulative',
            'evidence' => ['name' => 'proof.png', 'path' => 'planning-outputs/proof.png'],
        ]);
        Storage::disk('local')->put('planning-outputs/proof.png', file_get_contents(public_path('images/logoslsu.png')));
        $output->analysis()->create(['status' => 'completed', 'statement' => 'Two students deployed on June 12, 2027.',
            'findings' => ['supported' => true, 'satisfies_target' => true, 'reported_quantity_supported' => true,
                'verified_completed_value' => 2, 'source_excerpts' => ['Two signed deployment records dated June 12.'],
                'target_assessment' => 'Both records show completed deployments.']]);
        $this->patch(route('report-workflow.submit', ['ipcr', $plan->report_id]))->assertSessionHasNoErrors();
        $this->actingAs($plan->reviewer);
        return [$plan, $target, $output];
    }

    public function test_reviewer_gets_ai_draft_after_validation_and_verifies_edited_scores_before_saving(): void
    {
        [$plan, $target, $output] = $this->readyForReview();
        $url = route('planning.rating-suggestions', $plan);
        $context = ['workspace' => $plan->reviewer->workspaceKey(), 'revision' => $plan->revision];
        $status = "drafts.{$target->id}.status";
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'mock', 'spms.ai.model' => 'test']);
        Queue::fake([PreparePcrSuggestions::class]);
        $this->postJson($url, $context)->assertOk()->assertJsonPath($status, 'waiting');
        $this->post(route('planning.output-validate', $output))->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('planning.show', $plan))->assertOk()->assertSee('AI is preparing scores');
        $this->postJson($url, $context)->assertOk()->assertJsonPath($status, 'pending');
        $this->postJson($url, [...$context, 'workspace' => 'other'])->assertStatus(409);
        $this->postJson($url, [...$context, 'retry_id' => 99999])->assertStatus(422);
        $this->actingAs($this->employee)->postJson($url, $context)->assertForbidden();
        $this->actingAs($plan->reviewer);

        Http::fake(['api.openai.com/*' => Http::response(['status' => 'completed', 'output' => [[
            'type' => 'message', 'content' => [['type' => 'output_text',
                'text' => '{"rows":[{"key":"t0","q":4.25,"e":4,"t":5,"reason":"Both signed deployments were early."}]}']],
        ]]])]);
        $jobs = Queue::pushed(PreparePcrSuggestions::class)->filter(fn ($job) => $job->review);
        $job = $jobs->sole();
        $job->handle(app(\App\Services\TargetDocumentAi::class));
        Http::assertSent(fn ($request) => $request['text']['format']['name'] === 'draft_pcr_ratings'
            && str_contains($request['input'][0]['content'][0]['text'], 'Two signed deployment records')
            && !str_contains($request['input'][0]['content'][0]['text'], 'proof.png'));
        $this->postJson($url, $context)->assertOk()->assertJsonPath($status, 'ready')
            ->assertJsonPath("drafts.{$target->id}.q", 4.25);
        $this->get(route('planning.show', $plan))->assertSee('Quality 4.25')->assertSee('I checked the scores');
        $scores = ['quality_rating' => 3.75, 'efficiency_rating' => 4, 'timeliness_rating' => 5, 'remarks' => 'My verified remarks'];
        $this->postJson(route('planning.rate', $target), $scores)->assertJsonValidationErrors('verified_ratings');
        $this->assertDatabaseCount('evaluations', 0);
        $this->post(route('planning.rate', $target), [...$scores, 'verified_ratings' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('evaluations', ['performance_target_id' => $target->id, 'quality_rating' => 3.75, 'rated_by' => $plan->reviewer_id]);
        $this->assertTrue($plan->events()->latest('id')->first()->data['ai_draft_verified']);
        $this->postJson($url, $context)->assertExactJson(['drafts' => []]);
        $this->get(route('planning.show', $plan))->assertSee('My verified remarks')->assertDontSee('Both signed deployments were early.');
        Http::assertSentCount(1);
    }

    public function test_failed_rating_can_be_retried_without_saving_or_repeating_successful_calls(): void
    {
        [$plan, $target, $output] = $this->readyForReview();
        $this->post(route('planning.output-validate', $output))->assertRedirect()->assertSessionHasNoErrors();
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'mock', 'spms.ai.model' => 'test',
            'queue.connections.target-assistance' => ['driver' => 'sync']]);
        Http::fake(['api.openai.com/*' => Http::sequence()->pushStatus(503)->push(['status' => 'completed', 'output' => [[
            'type' => 'message', 'content' => [['type' => 'output_text',
                'text' => '{"rows":[{"key":"t0","q":4,"e":4,"t":null,"reason":"Check the completion date."}]}']],
        ]]])]);
        $url = route('planning.rating-suggestions', $plan);
        $context = ['workspace' => $plan->reviewer->workspaceKey(), 'revision' => $plan->revision];
        $this->postJson($url, [...$context, 'retry_id' => $target->id])->assertJsonPath("drafts.{$target->id}.status", 'failed');
        $this->postJson($url, $context)->assertJsonPath("drafts.{$target->id}.status", 'failed');
        Http::assertSentCount(1);
        foreach ([1, 2] as $attempt) {
            $this->postJson($url, [...$context, 'retry_id' => $target->id])->assertOk()
                ->assertJsonPath("drafts.{$target->id}.status", 'ready')
                ->assertJsonPath("drafts.{$target->id}.t", null);
        }
        Http::assertSentCount(2);
        $this->assertDatabaseCount('evaluations', 0);
    }

    public function test_document_assignment_queues_one_review_and_notifies_only_affected_accounts(): void
    {
        config(['spms.target_assistance.enabled' => true, 'spms.ai.enabled' => true, 'spms.ai.api_key' => null]);
        Queue::fake();
        [$document, $planner, $personal, $line] = $this->assignedEmployeeScenario();
        $scan = TargetConflictScan::sole();
        $this->assertTrue($scan->published);
        $this->assertSame('pending', $scan->status);
        $this->assertSame($line->root_target_id, CommitmentPlan::findOrFail($scan->subject_id)->targets()->sole()->id);
        $this->assertCount(4, $scan->snapshot);
        $this->assertDatabaseCount('target_conflicts', 0);
        $this->get(route('target-documents.show', $document))->assertOk()->assertSee('Last assignment saved')->assertSee('View check');
        $status = route('target-conflicts.assignment-status', $scan);
        $this->getJson($status)->assertOk()->assertExactJson(['status' => 'pending', 'findings' => []]);
        $this->post(route('target-drafts.assign-inline', $document->drafts()->sole()), [...$this->data(),
            'person_shares' => [$this->employee->id => 2], 'confirmed' => 1])->assertRedirect();
        Queue::assertPushed(ScanTargetConflicts::class, 1);
        $this->assertDatabaseCount('target_conflict_scans', 1);
        $result = ['code' => 'duty_mismatch', 'title' => 'Confirm recipient duties', 'explanation' => 'Check this assignment.',
            'recommendation' => 'Verify with the unit head.', 'references' => ['target:'.$line->id], 'blocking' => true];
        $this->mock(AiAssistant::class, fn ($mock) => $mock->shouldReceive('draft')->once()->andReturn(json_encode(['findings' => [$result]])));
        $job = Queue::pushed(ScanTargetConflicts::class)->sole();
        $job->handle(app(TargetConflictReview::class), app(AiAssistant::class));
        $this->assertSame('completed', $scan->fresh()->status);
        $this->assertFalse($scan->findings()->sole()->blocking);
        $this->getJson($status)->assertOk()->assertExactJson(['status' => 'review',
            'findings' => [['title' => 'Confirm recipient duties', 'recommendation' => 'Verify with the unit head.']]]);
        $this->assertSame('approved', $personal->fresh()->state);
        $this->assertSame(1, $this->employee->notifications()->where('type', TargetConflictNotification::class)->count());
        $this->assertSame(0, $this->otherCampus->head->notifications()->where('type', TargetConflictNotification::class)->count());
        $notification = $this->employee->notifications()->where('type', TargetConflictNotification::class)->sole();
        $this->actingAs($this->employee)->get($notification->data['url'])->assertOk()->assertSee('Confirm recipient duties')
            ->assertSee('Back to notifications')->assertDontSee('All target conflict checks')->assertDontSee('Record reviewer response');
        $this->get(route('target-conflicts.index'))->assertForbidden();
        $this->getJson($status)->assertForbidden();
        $this->actingAs($this->otherCampus->head)->get($notification->data['url'])->assertForbidden();
        $this->getJson($status)->assertForbidden();
    }

    public function test_a_failed_assignment_rolls_back_the_cascade_and_returns_to_the_same_target(): void
    {
        config(['spms.target_assistance.enabled' => true]);
        Queue::fake();
        $this->root();
        $planner = User::factory()->create(['office_id' => $this->campus->id])->assignRole('Planning Officer');
        PlanningGrant::create(['user_id' => $planner->id, 'scope' => 'campus', 'campus_id' => $this->campus->campus_id,
            'granted_by' => $this->admin->id, 'reason' => 'Testing conflict review']);
        $doc = \App\Models\TargetDocument::create(['created_by' => $planner->id, 'evaluation_cycle_id' => $this->cycle->id,
            'original_name' => 'targets.pdf', 'path' => 'targets.pdf', 'mime_type' => 'application/pdf', 'status' => 'review']);
        $doc->drafts()->create(['proposal' => ['title' => 'Other target']]);
        $draft = $doc->drafts()->create(['proposal' => ['title' => 'Two deployments']]);
        $url = route('target-drafts.assign-inline', $draft);
        $page = route('target-documents.show', $doc);
        $data = [...$this->data(), 'recipient_type' => 'office', 'inline_draft' => $draft->id, 'confirmed' => 1];
        $this->actingAs($planner)->from($page)->post($url, $data + ['office_shares' => [$this->unit->id => 3]])
            ->assertSessionHasErrors('assignment')->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('Target not assigned')->assertSee('Reduce the allocations by 1')
            ->assertSee('active: '.$draft->id, false)->assertSee('assignmentReview(', false);
        $this->postJson('/api/target-drafts/'.$draft->id.'/assign-inline', $data + ['office_shares' => [$this->unit->id => 1]])
            ->assertUnprocessable()->assertJsonValidationErrors('assignment');
        $this->post($url, [...$data, 'measurement' => 'rate', 'quantity' => 90, 'office_shares' => [$this->unit->id => 45]])
            ->assertSessionHasErrors('assignment');
        $this->post($url, [...$data, 'deadline' => '2027-07-02', 'office_shares' => [$this->unit->id => 2]])
            ->assertSessionHasErrors('deadline');
        $this->partialMock(TargetConflictRules::class, function ($mock) {
            $mock->shouldReceive('inspect')->andReturnUsing(fn ($plan) => $plan->level === 'upcr'
                ? [['blocking' => true, 'title' => 'Invalid deadline', 'recommendation' => 'Check the parent plan.']] : []);
        });
        $this->post($url, $data + ['office_shares' => [$this->unit->id => 2]])->assertSessionHasErrors('assignment');
        $this->assertDatabaseCount('target_conflict_scans', 0);
        $this->assertDatabaseCount('performance_targets', 0);
        $this->assertDatabaseCount('commitment_plans', 1);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertNull($draft->fresh()->performance_target_id);
        Queue::assertNothingPushed();
        $this->app->forgetInstance(TargetConflictRules::class);
        $this->post($url, $data + ['office_shares' => [$this->unit->id => 2]])->assertSessionHasNoErrors()->assertRedirect();
        $this->get($page)->assertOk()->assertSee('AI check was unavailable');
        $this->assertSame('failed', TargetConflictScan::sole()->status);
        $this->assertDatabaseCount('performance_targets', 3);
    }

    public function test_planner_can_assign_only_the_balance_to_the_next_ipcr_without_reusing_evidence(): void
    {
        [, $planner, $personal, $line] = $this->assignedEmployeeScenario();
        PlanningOutput::create(['performance_target_id' => $line->id, 'root_target_id' => $line->root_target_id,
            'reference' => 'First deployment', 'details' => 'One exchange student', 'quantity' => 1,
            'submitted_by' => $this->employee->id, 'evidence' => [], 'validated_at' => now()]);
        $next = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::SECOND_SEMESTER,
            'status' => 'closed', 'planning_enabled' => true, 'multi_campus_enabled' => true, 'planning_root_level' => 'campus']);
        $this->actingAs($this->admin)->patch(route('evaluation-cycles.open', $next))->assertRedirect();
        $this->engine->createPlan($this->campus->head, $next->refresh(), $this->campus, 'opcr', null);
        $row = \App\Models\PeriodTargetBalance::sole();
        $this->assertEquals(1, $row->details['remaining']);
        $this->actingAs($planner)->post(route('planning.carry-forward', $row))->assertRedirect();
        $draft = $row->refresh()->draft;
        $this->assertEquals(5, $draft->proposal['weight']);
        $this->assertEquals($this->employee->id, $draft->proposal['suggested_people'][0]['user_id']);
        $this->get(route('target-drafts.review', $draft))->assertOk()->assertSee('Review remaining work')
            ->assertSee('Assign remaining work');
        $this->post(route('target-drafts.assign-inline', $draft), [...$this->data(),
            'target' => 'Remaining exchange deployment', 'success_indicator' => 'Deploy one student by December',
            'quantity' => 1, 'deadline' => '2027-12-31', 'weight' => 5,
            'person_shares' => [$this->employee->id => 1], 'confirmed' => 1])->assertSessionHasNoErrors();

        $new = CommitmentPlan::where('employee_id', $this->employee->id)->where('evaluation_cycle_id', $next->id)->sole();
        $this->assertSame('approved', $new->state);
        $this->assertEquals(1, $new->targets()->sole()->quantity);
        $this->assertEquals(2, $personal->targets()->sole()->quantity);
        $this->assertEquals($line->id, PlanningOutput::sole()->performance_target_id);
        $this->assertSame(0, \App\Models\PeriodTargetBalance::pending()->count());
    }

    public function test_accepted_personal_and_office_plans_generate_drafts_before_evidence(): void
    {
        [, $planner, $personal] = $this->assignedEmployeeScenario();
        foreach (CommitmentPlan::all() as $plan) {
            $owner = $plan->employee ?? $plan->office->head;
            $this->assertTrue($owner->notifications->contains(fn ($n) => ($n->data['plan_id'] ?? null) === $plan->id));
            $this->actingAs($owner)->post(route('planning.transition', [$plan, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors();
            $page = $this->get(route('planning.show', $plan))->assertOk()->assertSee('Generate '.strtoupper($plan->level).' draft');
            if ($plan->level === 'ipcr') {
                $page->assertSee('Record accomplishment and upload MOV');
            } else {
                $page->assertSee('assigned to a lower level')->assertDontSee('Record accomplishment and upload MOV');
            }
            $params = ['type' => $plan->level, 'plan' => $plan->id];
            $this->get(route('reports.show', $params))->assertOk()->assertSee(route('reports.pdf', $params));
            $this->get(route('reports.pdf', $params))->assertOk()->assertHeader('content-type', 'application/pdf');
            $this->get(route('reports.word', $params))->assertOk()->assertHeader('content-type', \App\Services\WordReport::MIME);
            $this->get(route('reports.excel', $params))->assertOk();
            $this->assertSame('draft', $plan->fresh()->report->status);
            $this->patch(route('report-workflow.submit', [$plan->level, $plan->report_id]))->assertSessionHasErrors('mov');
        }
        $this->actingAs($this->otherCampus->head)->get(route('reports.pdf', ['type'=>'ipcr','plan'=>$personal->id]))->assertNotFound();
    }

    public function test_secondary_assignment_is_scoped_to_its_office_and_notifies_the_same_account(): void
    {
        [$doc, $planner] = $this->assignedEmployeeScenario();
        $other = $this->office('unit', $this->department, $this->campus->campusRecord);
        $role = \Spatie\Permission\Models\Role::findByName('Employee');
        $this->employee->secondaryOfficeAppointment()->create(['office_id' => $other->id, 'role_id' => $role->id]);
        $key = $this->employee->id.'_office_'.$other->id.'_'.$role->id;
        $draft = $doc->drafts()->create(['proposal'=>['title'=>'Secondary work']]);
        $this->actingAs($planner)->get(route('target-documents.show', $doc))->assertOk()->assertSee($key)->assertSee('(secondary)');
        $url = route('target-drafts.assign-inline', $draft);
        $payload = [...$this->data(), 'target'=>'Secondary work', 'confirmed'=>1];
        $this->post($url, [...$payload, 'person_shares'=>[$key.'0'=>2]])->assertSessionHasErrors('assignment');
        $this->post($url, [...$payload, 'person_shares'=>[$key=>2]])->assertSessionHasNoErrors();
        $plan = CommitmentPlan::where('employee_id',$this->employee->id)->where('office_id',$other->id)->sole();
        $this->assertTrue($this->employee->notifications()->get()->contains(fn ($n) => $n->data['plan_id'] === $plan->id));
        $accept = route('planning.transition', [$plan,'agree']);
        $this->actingAs($this->employee)->post($accept, ['confirmed'=>1])->assertForbidden();
        $this->withSession(['use_secondary_office'=>[$other->id,$role->id]])->post($accept, ['confirmed'=>1])->assertSessionHasNoErrors();
        $this->assertNotNull($plan->fresh()->agreed_at);
    }

    private function quantityAiResponse(int $verified, bool $claimSupported, int $assigned = 2): array
    {
        return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode([
            'summary' => 'Synthetic file analysis.', 'statement' => 'Documented '.$verified.' deployments.',
            'supported' => true, 'satisfies_target' => $verified >= $assigned, 'target_assessment' => 'Synthetic quantity comparison.',
            'source_excerpts' => ['proof.png: dated deployment records'], 'limitations' => '',
            'verified_completed_value' => $verified, 'reported_quantity_supported' => $claimSupported,
        ])]]]]];
    }

    private function proofImage(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Zl1sAAAAASUVORK5CYII='));
    }

    public function test_employee_accepts_planner_approved_targets_then_reports_extra_output_and_prepares_ipcr(): void
    {
        $this->unit->update(['planning_reviewer_id' => $this->department->head_id]);
        [$document, $planner, $personal, $target] = $this->assignedEmployeeScenario();
        $this->assertSame($this->unit->head_id, $personal->reviewer_id);
        $this->assertSame($this->employee->id, $personal->report->prepared_by);
        $this->actingAs($this->employee)->get(route('planning.show', $personal))->assertOk()
            ->assertSee('Accept assigned targets')->assertDontSee('Submit commitments for review');
        $this->post(route('planning.output', $target), [])->assertStatus(422);
        $this->post(route('planning.transition', [$personal, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors();
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test', 'spms.mov.connection' => 'sync']);
        Http::fake(['api.openai.com/*' => Http::response($this->quantityAiResponse(3, true))]);
        $this->post(route('planning.output', $target), ['submission_mode' => 'incremental', 'quantity' => 3, 'evidence' => $this->proofImage()])->assertStatus(422);
        $this->post(route('planning.output', $target), ['quantity' => 3, 'evidence' => [
            $this->proofImage(), UploadedFile::fake()->create('invalid.txt', 1, 'text/plain'),
        ]])->assertSessionHasErrors('files.1');
        $this->assertDatabaseCount('planning_outputs', 0);
        $this->post(route('planning.output', $target), ['submission_mode' => 'cumulative', 'quantity' => 3,
            'evidence' => [$this->proofImage(), $this->proofImage()]])->assertSessionHasNoErrors();
        $output = PlanningOutput::sole();
        $this->assertCount(1, $output->evidence['attachments']);
        $this->get(route('planning.output-download', [$output, 'attachment'=>0]))->assertOk();
        $this->assertTrue($output->analysis->isReady());
        $this->assertTrue($output->analysis->findings['reported_quantity_supported']);
        $this->assertEquals(1, $this->engine->summary($target)['extra']);
        $this->assertEquals(0, $this->engine->summary($target)['validated']);
        $this->assertEquals(2, $target->fresh()->quantity);
        $this->assertSame([], app(\App\Services\ReportEvidence::class)->issues($personal->report->fresh()));
        $preview = $this->get(route('reports.show', ['type' => 'ipcr', 'plan' => $personal->id]))->assertOk()->assertSee('AI-supported: 3');
        $this->assertCount(2, $preview->viewData('forms')[0]['mov_appendix']);
        Http::assertSent(function ($request) {
            $format = $request['text']['format'];
            $this->assertSame('json_schema', $format['type']);
            $this->assertTrue($format['strict']);
            $this->assertContains('verified_completed_value', $format['schema']['required']);
            $this->assertContains('reported_quantity_supported', $format['schema']['required']);
            $content = collect($request['input'][0]['content']);
            $this->assertCount(2, $content->where('type', 'input_image'));
            $claim = json_decode($content->last()['text'], true, flags: JSON_THROW_ON_ERROR);

            return $claim['reported_quantity'] == 3 && $claim['assigned_quantity'] == 2 && $request['store'] === false;
        });
        $this->patch(route('report-workflow.submit', ['ipcr', $personal->report_id]))->assertSessionHasNoErrors();
        $this->assertSame('submitted', $personal->report->fresh()->status);
        $this->assertNull($output->validated_at);
        $approval = route('report-workflow.approve', ['ipcr', $personal->report_id]);
        $this->patch($approval)->assertForbidden();
        $this->actingAs($this->department->head)->patch($approval)->assertForbidden();
        $this->actingAs($personal->reviewer)->post(route('planning.output-validate', $output))->assertRedirect();
        $this->post(route('planning.rate', $target), ['quality_rating'=>4, 'efficiency_rating'=>5, 'timeliness_rating'=>3])->assertSessionHasNoErrors()->assertRedirect();
        $this->patch($approval)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('approved', $personal->report->fresh()->status);
        $this->actingAs($this->employee)->get(route('reports.finished.pdf', ['ipcr', $personal->report_id]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_ipcr_with_no_separate_recipient_stays_editable_without_a_false_submission_record(): void
    {
        [, , $plan, $target] = $this->assignedEmployeeScenario();
        $this->actingAs($this->employee)->post(route('planning.transition', [$plan, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors();
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test', 'spms.mov.connection' => 'sync']);
        Http::fake(['api.openai.com/*' => Http::response($this->quantityAiResponse(2, true))]);
        $this->post(route('planning.output', $target), ['quantity' => 2, 'evidence' => $this->proofImage()])->assertSessionHasNoErrors();
        $plan->update(['reviewer_id' => $this->employee->id]);
        $this->patch(route('report-workflow.submit', ['ipcr', $plan->report_id]))->assertSessionHasErrors('reviewer');
        $this->assertSame('draft', $plan->report->status);
        $this->assertNull($plan->report->submitted_at);
        $this->assertSame(0, $plan->report->statusHistories()->count());
    }

    public function test_unsupported_extra_claim_blocks_ipcr_and_supplement_rechecks_all_images(): void
    {
        [$document, $planner, $personal, $target] = $this->assignedEmployeeScenario();
        $this->actingAs($this->employee)->post(route('planning.transition', [$personal, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors();
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test', 'spms.mov.connection' => 'sync']);
        Http::fakeSequence()->push($this->quantityAiResponse(2, true))->push($this->quantityAiResponse(3, true));
        $this->post(route('planning.output', $target), ['submission_mode' => 'cumulative', 'quantity' => 3, 'evidence' => $this->proofImage()])->assertSessionHasNoErrors();
        $output = PlanningOutput::sole();
        $this->assertFalse($output->analysis->findings['reported_quantity_supported']);
        $this->assertTrue($output->analysis->findings['satisfies_target']);
        $this->patch(route('report-workflow.submit', ['ipcr', $personal->report_id]))->assertSessionHasErrors('mov');
        $this->actingAs($this->admin)->post(route('planning.output-validate', $output))->assertForbidden();
        $this->actingAs($this->unit->head)->post(route('planning.output-validate', $output))->assertStatus(422);
        $report = $personal->report->fresh();
        $report->update(['status' => 'submitted']);
        $this->patch(route('report-workflow.approve', ['ipcr', $report->id]))->assertSessionHasErrors('mov');
        $report->update(['status' => 'draft']);
        $this->actingAs($this->employee)->post(route('planning.output-evidence', $output), ['evidence' => $this->proofImage()])->assertSessionHasNoErrors();
        Http::assertSentCount(2);
        $this->assertTrue($output->fresh()->analysis->findings['reported_quantity_supported']);
        Http::assertSent(fn ($request) => count(collect($request['input'][0]['content'])->where('type', 'input_image')) === 2);
        $this->assertDatabaseCount('planning_outputs', 1);
        $this->assertSame([], app(\App\Services\ReportEvidence::class)->issues($personal->report->fresh()));
    }

    public function test_next_assignment_stays_approved_preserves_old_targets_and_requires_fresh_acceptance(): void
    {
        [$document, $planner, $personal, $target] = $this->assignedEmployeeScenario();
        $this->actingAs($this->employee)->post(route('planning.transition', [$personal, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors();
        $next = $document->drafts()->create(['proposal' => ['title' => 'A separate deliverable', 'source_excerpt' => 'Separate source']]);
        $this->actingAs($planner)->post(route('target-drafts.assign-inline', $next), [...$this->data(),
            'target' => 'A separate deliverable', 'source_evidence' => 'Separate source', 'quantity' => 1,
            'person_shares' => [$this->employee->id => 1], 'confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('commitment_plans', 4);
        $this->assertDatabaseCount('performance_targets', 8);
        $this->assertEquals(2, $target->fresh()->quantity);
        $this->assertSame('approved', $personal->fresh()->state);
        $this->assertNull($personal->fresh()->agreed_at);
        $this->assertSame(2, $personal->targets()->count());
    }

    public function test_only_authorized_planner_can_confirm_previously_assigned_drafts_without_inventing_external_approvals(): void
    {
        [$document, $planner, $personal, $target] = $this->assignedEmployeeScenario();
        CommitmentPlan::query()->update(['state' => 'draft', 'approval_method' => null, 'assignment_approved_by' => null, 'approved_revision' => null, 'approved_at' => null]);
        $ids = PerformanceTarget::pluck('id')->all();
        $this->actingAs($this->employee)->get(route('planning.show', $personal))->assertOk()->assertSee('activate approval for these older assignments once')->assertDontSee('Submit commitments for review');
        $this->actingAs($this->employee)->post(route('target-documents.approve-assignments', $document), ['confirmed' => 1])->assertForbidden();
        $this->actingAs($planner)->post(route('target-documents.approve-assignments', $document), ['confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertSame('approved', $personal->fresh()->state);
        $this->assertSame($ids, PerformanceTarget::pluck('id')->all());
        $this->assertSame($planner->id, $personal->fresh()->assignment_approved_by);
        $this->assertNull($personal->fresh()->agreed_at);
        $this->assertFalse($personal->events()->where('action', 'Commitments approved')->exists());
    }

    public function test_employee_can_correct_an_unvalidated_claim_but_cannot_change_a_validated_one(): void
    {
        [$document, $planner, $personal, $target] = $this->assignedEmployeeScenario();
        $this->actingAs($this->employee)->post(route('planning.transition', [$personal, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors();
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test', 'spms.mov.connection' => 'sync']);
        Http::fakeSequence()->push($this->quantityAiResponse(2, false))->push($this->quantityAiResponse(2, true));
        $this->post(route('planning.output', $target), ['submission_mode' => 'cumulative', 'quantity' => 3, 'evidence' => $this->proofImage()])->assertSessionHasNoErrors();
        $output = PlanningOutput::sole();
        $this->patch(route('planning.output-claim', $output), ['quantity' => 2])->assertSessionHasNoErrors();
        $this->assertEquals(2, $output->fresh()->quantity);
        $this->assertSame([], app(\App\Services\ReportEvidence::class)->issues($personal->report->fresh()));
        $this->assertTrue($personal->events()->where('action', 'Reported claim corrected before validation')->exists());
        $this->actingAs($this->unit->head)->post(route('planning.output-validate', $output))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($output->fresh()->validated_at);
        $this->actingAs($this->employee)->patch(route('planning.output-claim', $output), ['quantity' => 1])->assertStatus(422);
    }

    public function test_individual_proposal_moves_unit_department_campus_before_any_parent_plan_exists(): void
    {
        $this->actingAs($this->employee)->post('/api/planning/proposals', [...$this->data(), 'evaluation_cycle_id' => $this->cycle->id])->assertSuccessful();
        $proposal = TargetProposal::sole();
        $this->assertSame(0, CommitmentPlan::count());
        $this->assertSame(0, PerformanceTarget::count());
        $this->assertEquals($this->unit->id, $proposal->review_office_id);
        $this->get(route('planning.index'))->assertOk()->assertSee('My proposals')->assertSee('Proposed quantity')->assertSee('2 students')->assertSee($this->employee->name)->assertSee('Synthetic training target only')->assertDontSee('Record decision');
        $this->post(route('planning.proposal-review', $proposal), ['decision' => 'forward', 'review_notes' => 'Self-review'])->assertForbidden();
        $this->actingAs($this->unit->head)->get(route('planning.index'))
            ->assertOk()->assertSee('Targets to review')->assertSee('Record decision')
            ->assertDontSee('Import targets from a document');
        foreach ([[$this->unit, $this->department], [$this->department, $this->campus]] as [$current, $next]) {
            $this->actingAs($current->head)->post(route('planning.proposal-review', $proposal), ['decision' => 'forward', 'review_notes' => 'Relevant to our recorded exchange duties'])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertEquals($next->id, $proposal->fresh()->review_office_id);
        }
        $this->actingAs($this->campus->head)->post(route('planning.proposal-review', $proposal), ['decision' => 'forward', 'review_notes' => 'Must stop at campus'])->assertUnprocessable();
        $this->assertEquals($this->campus->id, $proposal->fresh()->review_office_id);
        $root = $this->root();
        $this->post(route('planning.proposal-review', $proposal), ['decision' => 'materialize', 'root_plan_id' => $root->id, 'review_notes' => 'Review the campus quantity and responsible department'])->assertRedirect(route('planning.scope-create', ['plan' => $root, 'proposal_id' => $proposal->id]));
        $this->post(route('planning.scope-store', $root), [...$this->data(), 'proposal_id' => $proposal->id])->assertRedirect()->assertSessionHasNoErrors();
        $draft = TargetScopeDraft::sole();
        $this->post(route('planning.scope-confirm', $draft), ['confirmed' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('planning.scope-confirm', $draft), ['confirmed' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('accepted', $proposal->fresh()->state);
        $this->assertEquals($root->id, $proposal->fresh()->root_plan_id);
        $this->assertSame(1, PerformanceTarget::count());
        $this->assertEquals(2, PerformanceTarget::sole()->quantity);
        $this->assertSame('draft', $root->fresh()->state);
    }

    public function test_campus_root_without_a_university_office_is_verified(): void
    {
        $this->campus->update(['parent_office_id' => null]);
        $root = $this->root();
        $this->assertNull($root->parent_id);
        $this->assertSame('campus', $root->office->organization_scope);
    }

    public function test_campus_root_rejects_a_university_parent_and_another_campus_recipient(): void
    {
        $otherDepartment = $this->office('division', $this->otherCampus, $this->otherCampus->campusRecord);
        $root = $this->root();
        $this->actingAs($this->campus->head)->post(route('planning.scope-store', $root), [...$this->data(), 'recipient_ids' => [$otherDepartment->id], 'campus_ids' => [$this->otherCampus->campus_id]])->assertSessionHasErrors();
        $this->post(route('planning.scope-store', $root), [...$this->data(), 'coverage' => 'university'])->assertSessionHasErrors();
        $this->actingAs($this->university->head)->post(route('planning.store'), ['evaluation_cycle_id' => $this->cycle->id, 'office_id' => $this->university->id, 'level' => 'opcr'])->assertSessionHasErrors();
        $this->assertSame(1, CommitmentPlan::count());
        $this->assertSame(0, PerformanceTarget::count());
    }

    public function test_another_campus_planner_cannot_review_or_read_the_proposal(): void
    {
        $this->actingAs($this->employee)->post(route('planning.proposal'), [...$this->data(), 'evaluation_cycle_id' => $this->cycle->id])->assertRedirect();
        $proposal = TargetProposal::sole();
        $planner = User::factory()->create();
        $planner->assignRole('Planning Officer');
        PlanningGrant::create(['user_id' => $planner->id, 'scope' => 'campus', 'campus_id' => $this->otherCampus->campus_id, 'reason' => 'South only', 'granted_by' => $this->admin->id]);
        $this->actingAs($planner)->get(route('planning.index'))->assertOk()->assertDontSee('Proposal #'.$proposal->id.' ·');
        $this->post('/api/planning/proposals/'.$proposal->id.'/review', ['decision' => 'forward', 'review_notes' => 'Wrong campus'])->assertForbidden();
        $this->assertEquals($this->unit->id, $proposal->fresh()->review_office_id);
    }

    public function test_campus_head_proposal_stays_at_campus_and_notifies_an_independent_scoped_reviewer(): void
    {
        $planner = User::factory()->create();
        $planner->assignRole('Planning Officer');
        PlanningGrant::create(['user_id' => $planner->id, 'scope' => 'campus', 'campus_id' => $this->campus->campus_id, 'reason' => 'Campus planning', 'granted_by' => $this->admin->id]);
        $this->campus->update(['planning_reviewer_id' => $planner->id]);
        $this->actingAs($this->campus->head)->post(route('planning.proposal'), [...$this->data(), 'evaluation_cycle_id' => $this->cycle->id])->assertRedirect()->assertSessionHasNoErrors();
        $proposal = TargetProposal::sole();
        $this->assertEquals($this->campus->id, $proposal->review_office_id);
        $this->assertSame(1, $planner->notifications()->where('type', TargetProposalNotification::class)->count());
        $this->assertSame(0, $this->university->head->notifications()->where('type', TargetProposalNotification::class)->count());
        $this->actingAs($planner)->post(route('planning.proposal-review', $proposal), ['decision' => 'return', 'review_notes' => 'Clarify the source'])->assertRedirect();
        $this->actingAs($this->campus->head)->post(route('planning.proposal-resubmit', $proposal), $this->data())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals($this->campus->id, $proposal->fresh()->review_office_id);
        $this->assertSame('pending', $proposal->fresh()->state);
    }

    public function test_new_campus_period_requires_campus_grants_but_no_university_or_central_grant(): void
    {
        $new = EvaluationCycle::create(['year' => 2028, 'semester' => EvaluationCycle::FIRST_SEMESTER, 'status' => 'open']);
        $payload = ['planning_root_level' => 'campus', 'planning_readiness' => 'Verified campus reporting lines, duties, reviewers and allocation inputs', 'confirmed' => 1];
        $this->actingAs($this->admin)->post(route('planning.campus-activate', $new), $payload)->assertUnprocessable();
        $planner = User::factory()->create();
        $planner->assignRole('Planning Officer');
        foreach ([$this->campus, $this->otherCampus] as $office) {
            PlanningGrant::create(['user_id' => $planner->id, 'scope' => 'campus', 'campus_id' => $office->campus_id, 'reason' => 'Verified assignment', 'granted_by' => $this->admin->id]);
        }
        $this->post(route('planning.campus-activate', $new), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('campus', $new->fresh()->planning_root_level);
        $this->assertFalse($new->fresh()->usesUniversityOpcr());
        $this->assertNull($new->fresh()->university_office_id);
        $this->assertSame('open', $this->cycle->fresh()->status);
        $this->post(route('planning.campus-activate', $new), [...$payload, 'planning_root_level' => 'university', 'university_office_id' => $this->university->id])->assertUnprocessable();
        $this->assertSame('campus', $new->fresh()->planning_root_level);
    }

    public function test_existing_university_period_keeps_its_original_five_level_behavior(): void
    {
        $this->cycle->update(['planning_root_level' => null, 'university_office_id' => $this->university->id]);
        $this->assertTrue($this->cycle->usesUniversityOpcr());
        $this->assertEquals($this->university->id, app(PlanningOrganization::class)->nextProposalOffice($this->cycle, $this->campus)->id);
        $this->actingAs($this->campus->head)->post(route('planning.store'), ['evaluation_cycle_id' => $this->cycle->id, 'office_id' => $this->campus->id, 'level' => 'opcr'])->assertSessionHasErrors();
        $this->assertSame(0, CommitmentPlan::count());
    }

    public function test_campus_combined_and_per_department_quantities_and_overallocation_are_checked(): void
    {
        $other = $this->office('division', $this->campus, $this->campus->campusRecord);
        $root = $this->root();
        $payload = [...$this->data(), 'recipient_ids' => [$this->department->id, $other->id]];
        $guided = app(GuidedTargetPlanning::class);
        $this->assertEquals(4, $guided->normalize($root, [...$payload, 'quantity_basis' => 'per_department'])['quantity']);
        $target = $this->engine->addTarget($root, $this->campus->head, $guided->normalize($root, $payload));
        $this->approve($root);
        foreach ([[$this->department, 1], [$other, 2]] as [$office, $quantity]) {
            $plan = $this->engine->createPlan($office->head, $this->cycle, $office, 'dpcr', $root);
            $this->engine->addTarget($plan, $office->head, ['target' => $target->target, 'quantity' => $quantity, 'weight' => 10], $target);
            if ($quantity === 1) {
                $this->approve($plan);
                $this->assertEquals(1, $this->engine->summary($target)['unallocated']);
            } else {
                $this->engine->submit($plan, $office->head);
                $this->actingAs($this->admin)->post(route('planning.transition', [$plan, 'approve']))->assertSessionHasErrors();
                $this->assertSame('submitted', $plan->fresh()->state);
            }
        }
        $this->assertEquals(1, $this->engine->summary($target)['unallocated']);
    }

    public function test_rejected_individual_proposal_never_becomes_a_commitment(): void
    {
        $this->actingAs($this->employee)->post(route('planning.proposal'), [...$this->data(), 'evaluation_cycle_id' => $this->cycle->id])->assertRedirect();
        $proposal = TargetProposal::sole();
        $this->actingAs($this->unit->head)->post(route('planning.proposal-review', $proposal), ['decision' => 'reject', 'review_notes' => 'Source evidence needs verification'])->assertRedirect();
        $this->assertSame('rejected', $proposal->fresh()->state);
        $this->post(route('planning.proposal-review', $proposal), ['decision' => 'forward', 'review_notes' => 'Cannot forward rejected work'])->assertUnprocessable();
        $this->assertSame(0, CommitmentPlan::count());
        $this->assertSame(0, PerformanceTarget::count());
    }
}
