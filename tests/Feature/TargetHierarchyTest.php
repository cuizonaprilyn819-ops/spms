<?php

namespace Tests\Feature;

use App\Models\{EvaluationCycle, Office, OfficeTarget, TargetDocument, User};
use App\Services\TargetDocumentAi;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http, Storage};
use Tests\TestCase;

class TargetHierarchyTest extends TestCase
{
    use RefreshDatabase;

    private function source(): TargetDocument
    {
        $this->mock(\App\Services\PlanningPdfPages::class)->shouldReceive('content')
            ->andReturn([['type' => 'input_image', 'detail' => 'high', 'image_url' => 'data:image/jpeg;base64,fixture']]);
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        Storage::disk('local')->put('scanned.pdf', 'synthetic scanned source');
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test-model', 'spms.ai.document_model' => 'document-reader-model']);
        $owner = User::factory()->create()->assignRole('Planning Officer');
        $this->actingAs($owner);
        $cycle = EvaluationCycle::create(['year' => 2026, 'semester' => EvaluationCycle::SECOND_SEMESTER, 'status' => 'open']);
        return TargetDocument::create(['created_by' => $owner->id, 'evaluation_cycle_id' => $cycle->id, 'original_name' => 'scanned.pdf', 'path' => 'scanned.pdf', 'mime_type' => 'application/pdf']);
    }

    private function response(array $data): array
    {
        return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($data)]]]]];
    }

    private function target(): array
    {
        return ['title' => 'Revise curriculum', 'success_indicator' => 'One curriculum revised', 'source_excerpt' => '1 curriculum revised and approved', 'target_value' => 1, 'unit_of_measure' => 'curricula', 'weight' => null, 'weight_reason' => null, 'deadline' => null, 'cd_only' => false, 'classification_reason' => 'Source indicator', 'suggested_offices' => []];
    }

    public function test_opcr_with_program_project_activity_outcomes_keeps_program_and_outcome_under_printed_goal(): void
    {
        $document = $this->source();
        $target = [
            ...$this->target(), 'source_layout' => 'program_outcome', 'program' => 'Strengthen student services',
            'program_outcome' => 'Conduct orientation for new and continuing students',
            'success_indicator' => 'Four orientations conducted within the rating period',
            'goal_hierarchy' => ['category' => 'Strategic Goal No. 1', 'category_weight' => 50, 'goal_title' => 'Student Affairs and Services'],
        ];
        Http::fakeSequence()->push($this->response(['summary' => 'Student services', 'warnings' => '', 'targets' => [$target]]));
        $this->post(route('target-documents.analyze', $document))->assertRedirect();
        $this->assertSame($target['program_outcome'], $document->drafts()->sole()->proposal['program_outcome']);
        $page = $this->get(route('target-documents.show', $document))->assertOk();
        $html = new \DOMDocument;
        @$html->loadHTML($page->getContent());
        $xpath = new \DOMXPath($html);
        $this->assertSame(1, $xpath->query('//details[summary[contains(., "Strategic Goal No. 1")]]/details[summary[contains(., "Student Affairs and Services")]]/details[summary[contains(., "Strengthen student services")]]/details[summary[contains(., "Conduct orientation")]]/article[contains(., "Four orientations")]')->length);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request['instructions'], 'Program/Project/Activity Outcome'));
    }

    public function test_ten_planning_pages_are_extracted_in_three_batches_with_boundary_context(): void
    {
        $document = $this->source();
        $office = Office::factory()->create(['name' => 'Student Services', 'campus' => config('hinunangan.campus_id'), 'is_active' => true]);
        $suggestion = ['office_id' => $office->id, 'reason' => 'Student orientation mandate', 'allocation_percentage' => 100, 'allocated_target_value' => 1];
        $content = [];
        foreach (range(1, 10) as $page) {
            $content[] = ['type' => 'input_text', 'text' => 'Original PDF page '.$page];
            $content[] = ['type' => 'input_image', 'image_url' => 'data:image/jpeg;base64,fixture'];
        }
        $this->mock(\App\Services\PlanningPdfPages::class)->shouldReceive('content')->once()->andReturn($content);
        $sequence = Http::fakeSequence();
        foreach (range(1, 3) as $batch) {
            $sequence->push($this->response(['summary' => 'Planning batch '.$batch, 'warnings' => null, 'targets' => [[
                ...$this->target(), 'title' => 'Target '.$batch, 'source_layout' => 'program_outcome',
                'program' => 'Student services', 'program_outcome' => 'Orientation',
                'source_responsibility' => 'Student Services Coordinator', 'suggested_offices' => [$suggestion],
            ]]]));
        }
        $this->post(route('target-documents.analyze', $document))->assertRedirect();
        $this->assertSame('review', $document->fresh()->status);
        $this->assertSame(['Target 1', 'Target 2', 'Target 3'], $document->drafts()->orderBy('id')->get()->pluck('proposal.title')->all());
        foreach ($document->drafts as $draft) {
            $this->assertSame('Student Services Coordinator', $draft->proposal['source_responsibility']);
            $this->assertEquals([$suggestion], $draft->proposal['suggested_offices']);
        }
        $this->get(route('target-drafts.review', $document->drafts->first()))->assertOk()
            ->assertSee('Student Services Coordinator')->assertSee('Student orientation mandate');
        Http::assertSentCount(3);
        $requests = Http::recorded()->map(fn ($pair) => $pair[0]['input'][0]['content']);
        $this->assertSame([5, 6, 3], $requests->map(fn ($items) => collect($items)->where('type', 'input_image')->count())->all());
        $this->assertStringContainsString('PRECEDING PAGE: context only.', json_encode($requests[1]));
        $this->assertStringContainsString('FOLLOWING PAGE: context only.', json_encode($requests[1]));
        $this->assertStringContainsString($office->name, $requests[1][0]['text']);
    }

    public function test_page_batch_reads_local_ocr_first_and_uses_images_if_text_request_fails(): void
    {
        $document = $this->source();
        $content = [];
        foreach (range(1, 5) as $page) {
            $content[] = ['type' => 'input_text', 'text' => 'Original PDF page '.$page.'. OCR text is unverified source data: '.str_repeat('Conduct one orientation during the period. ', 4)];
            $content[] = ['type' => 'input_image', 'image_url' => 'data:image/jpeg;base64,fixture'];
        }
        $this->mock(\App\Services\PlanningPdfPages::class)->shouldReceive('content')->once()->andReturn($content);
        $result = $this->response(['summary' => 'Read targets', 'warnings' => null, 'targets' => [[
            ...$this->target(), 'source_layout' => 'other',
        ]]]);
        Http::fakeSequence()->pushFailedConnection()->push($result)->push($result);

        $this->post(route('target-documents.analyze', $document))->assertRedirect();
        $this->assertSame('review', $document->fresh()->status);
        $this->assertStringContainsString('Batch 2 was read from OCR text', $document->fresh()->summary);
        $this->assertSame(1, $document->drafts()->count());
        Http::assertSent(fn ($request) => str_contains($request['instructions'], 'Use the provided OCR text.')
            && ! in_array('input_image', array_column($request['input'][0]['content'], 'type'), true));
        Http::assertSent(fn ($request) => in_array('input_image', array_column($request['input'][0]['content'], 'type'), true));
    }

    public function test_review_fills_missing_weights_from_goal_and_preserves_printed_target_weights(): void
    {
        $document = $this->source();
        $document->update(['status' => 'review']);
        $goal = ['category' => 'Core Functions', 'category_weight' => 50];
        $child = [...$goal, 'goal_title' => 'Student services', 'goal_weight' => 20];
        $first = $document->drafts()->create(['proposal' => [...$this->target(), 'goal_hierarchy' => $child]]);
        $document->drafts()->create(['proposal' => [...$this->target(), 'weight' => 8, 'goal_hierarchy' => $child]]);
        $second = $document->drafts()->create(['proposal' => [...$this->target(), 'goal_hierarchy' => $goal]]);
        $document->drafts()->create(['proposal' => [...$this->target(), 'goal_hierarchy' => $goal]]);

        $this->get(route('target-drafts.review', $first))->assertOk()
            ->assertViewHas('draft', fn ($draft) => (float) $draft->proposal['weight'] === 12.0);
        $this->get(route('target-drafts.review', $second))->assertOk()
            ->assertViewHas('draft', fn ($draft) => (float) $draft->proposal['weight'] === 15.0);
        $this->get(route('target-documents.show', $document))->assertOk()->assertSee('50.00%');
    }

    public function test_missing_hierarchy_triggers_focused_source_read_and_keeps_distinct_source_groups(): void
    {
        $document = $this->source();
        Http::fakeSequence()
            ->push($this->response(['summary' => 'Extracted source indicators', 'warnings' => '', 'targets' => [$this->target(), $this->target()]]))
            ->push($this->response(['warnings' => '', 'mappings' => [
                ['target_index' => 1, 'program' => 'Community education', 'program_outcome' => 'Accessible learning'],
                ['target_index' => 0, 'program' => 'Curricular reform', 'program_outcome' => 'Globally competitive graduates'],
            ]]));
        $this->post(route('target-documents.analyze', $document))->assertSessionHasNoErrors();
        $drafts = $document->drafts()->orderBy('id')->get();
        $this->assertCount(2, $drafts);
        $this->assertSame('Curricular reform', $drafts[0]->proposal['program']);
        $this->assertSame('Globally competitive graduates', $drafts[0]->proposal['program_outcome']);
        $this->assertSame('Community education', $drafts[1]->proposal['program']);
        $this->assertEquals(1, $drafts[0]->proposal['target_value']);
        $this->get(route('target-documents.show', $document))->assertOk()->assertSee('Curricular reform')->assertSee('Accessible learning');
        Http::assertSentCount(2);
    }

    public function test_existing_results_can_be_repaired_without_recreating_targets_or_changing_assignments(): void
    {
        $document = $this->source();
        $document->update(['status' => 'review']);
        $target = OfficeTarget::create(['title' => 'Keep assigned target', 'success_indicator' => 'One curriculum', 'target_value' => 1, 'weight' => 10, 'unit_of_measure' => 'curricula', 'priority' => 'medium', 'deadline' => '2026-12-31', 'created_by' => $document->created_by]);
        $draft = $document->drafts()->create(['proposal' => $this->target(), 'office_target_id' => $target->id]);
        $goalHierarchy = ['category' => 'CORE FUNCTIONS', 'category_weight' => 75,
            'goal_title' => 'AS PROGRAM CHAIRPERSON (BSIT)', 'goal_weight' => 35, 'objective' => 'Facilitates enrollment'];
        Http::fakeSequence()->push($this->response(['warnings' => '', 'mappings' => [
            ['target_index' => 0, 'program' => null, 'program_outcome' => null, 'goal_hierarchy' => $goalHierarchy],
        ]]));
        $other = User::factory()->create()->assignRole('Planning Officer');
        $this->actingAs($other)->post(route('target-documents.hierarchy', $document))->assertForbidden();
        $this->actingAs(User::findOrFail($document->created_by))->post(route('target-documents.hierarchy', $document))->assertRedirect();
        $this->assertSame('review', $document->fresh()->status);
        $this->assertSame($goalHierarchy, $draft->fresh()->proposal['goal_hierarchy']);
        $this->assertSame($target->id, $draft->fresh()->office_target_id);
        $this->assertDatabaseCount('office_targets', 1);
        $this->assertDatabaseCount('target_document_drafts', 1);
        $this->get(route('target-documents.show', $document))->assertOk()->assertSee('Re-read goal hierarchy')
            ->assertSeeInOrder(['CORE FUNCTIONS (75%)', 'AS PROGRAM CHAIRPERSON (BSIT) (35%)', 'Facilitates enrollment']);
        Http::assertSentCount(1);
    }

    public function test_planner_can_rename_a_whole_goal_and_keep_it_after_rereading(): void
    {
        $document = $this->source();
        $document->update(['status' => 'review']);
        $selected = $document->drafts()->create(['proposal' => [...$this->target(), 'weight' => 12]]);
        $sameGroup = $document->drafts()->create(['proposal' => $this->target()]);
        $untouched = $document->drafts()->create(['proposal' => [...$this->target(),
            'goal_hierarchy' => ['category' => 'Core Functions', 'category_weight' => 30]]]);
        $otherDocument = $document->replicate();
        $otherDocument->save();
        $foreign = $otherDocument->drafts()->create(['proposal' => $this->target()]);
        $url = route('target-documents.goal', $document);
        $data = ['goal_group' => $selected->id, 'goal_category' => 'Strategic Objectives', 'goal_category_weight' => 60];

        $this->get(route('target-documents.show', $document))->assertOk()->assertSee('Edit goal')->assertDontSee('draft_ids[]');
        $this->patch($url, [...$data, 'goal_group' => $foreign->id])->assertSessionHasErrors('goal_group');
        $this->patch($url, [...$data, 'goal_category' => 'Core Functions', 'goal_category_weight' => 30])->assertSessionHasErrors('goal_category');
        $this->assertArrayNotHasKey('goal_hierarchy', $selected->fresh()->proposal);
        $this->actingAs(User::factory()->create()->assignRole('Planning Officer'))->patch($url, $data)->assertForbidden();
        $this->actingAs(User::findOrFail($document->created_by))->patch($url, $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Strategic Objectives', $selected->fresh()->proposal['goal_hierarchy']['category']);
        $this->assertEquals(60, $selected->fresh()->proposal['goal_hierarchy']['category_weight']);
        $this->assertEquals(12, $selected->fresh()->proposal['weight']);
        $this->assertSame('Strategic Objectives (60%)', $sameGroup->fresh()->goalGroupHeading());
        $this->assertSame('Core Functions (30%)', $untouched->fresh()->goalGroupHeading());

        Http::fakeSequence()->push($this->response(['warnings' => '', 'mappings' => [
            ['target_index' => 0, 'program' => null, 'program_outcome' => null,
                'goal_hierarchy' => ['category' => 'Different AI guess', 'category_weight' => 30, 'objective' => 'Review curriculum']],
            ['target_index' => 1, 'program' => null, 'program_outcome' => null],
            ['target_index' => 2, 'program' => null, 'program_outcome' => null],
        ]]));
        $this->post(route('target-documents.hierarchy', $document))->assertRedirect();
        $this->assertSame('Strategic Objectives', $selected->fresh()->proposal['goal_hierarchy']['category']);
        $this->assertSame('Review curriculum', $selected->fresh()->proposal['goal_hierarchy']['objective']);
        $this->get(route('target-documents.show', $document))->assertOk()
            ->assertSee('Strategic Objectives (60%)')->assertDontSee('Goal not identified');
        $this->assertDatabaseCount('office_targets', 0);
    }

    public function test_assigned_goal_can_be_renamed_with_its_existing_weight_preserved(): void
    {
        $document = $this->source();
        $document->update(['status' => 'review']);
        $target = OfficeTarget::create(['title' => 'Existing assigned target', 'success_indicator' => 'One curriculum',
            'target_value' => 1, 'unit_of_measure' => 'curricula', 'deadline' => '2026-12-31', 'weight' => 20, 'created_by' => $document->created_by]);
        $proposal = [...$this->target(), 'goal_hierarchy' => ['category' => 'Original goal', 'category_weight' => 60]];
        $draft = $document->drafts()->create(['office_target_id' => $target->id, 'proposal' => $proposal]);
        $unassigned = $document->drafts()->create(['proposal' => $proposal]);
        $data = ['goal_group' => $draft->id, 'goal_category' => 'Corrected goal'];
        $this->get(route('target-documents.show', $document))->assertOk()->assertSee('Edit goal')->assertSee('Goal weight is fixed');
        $this->patch(route('target-documents.goal', $document), $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Corrected goal (60%)', $draft->fresh()->goalGroupHeading());
        $this->assertSame('Corrected goal (60%)', $unassigned->fresh()->goalGroupHeading());
        $this->assertEquals(20, $target->fresh()->weight);
        $this->assertSame($target->id, $draft->fresh()->office_target_id);
        $this->patch(route('target-documents.goal', $document), [...$data, 'goal_category_weight' => 30])
            ->assertSessionHasErrors('goal_category_weight');
    }

    public function test_invalid_or_failed_hierarchy_read_preserves_previous_drafts(): void
    {
        $document = $this->source();
        $document->update(['status' => 'review']);
        $proposal = [...$this->target(), 'program' => 'Existing program', 'program_outcome' => 'Existing outcome'];
        $draft = $document->drafts()->create(['proposal' => $proposal]);
        Http::fakeSequence()->push($this->response(['warnings' => '', 'mappings' => [['target_index' => 99, 'program' => 'Incorrect', 'program_outcome' => 'Incorrect']]]));
        $this->post(route('target-documents.hierarchy', $document))->assertRedirect();
        $this->assertSame($proposal, $draft->fresh()->proposal);
        $this->assertSame('review', $document->fresh()->status);
        $this->assertStringContainsString('could not reliably match', $document->fresh()->error);
    }

    public function test_genuinely_blank_outcomes_remain_null_with_a_reading_note(): void
    {
        $document = $this->source();
        Http::fakeSequence()->push($this->response(['warnings' => 'Outcome cell is empty for target_index 0.', 'mappings' => [['target_index' => 0, 'program' => 'Faculty training', 'program_outcome' => null]]]));
        $result = app(TargetDocumentAi::class)->hierarchy($document, [$this->target()]);
        $this->assertNull($result['mappings'][0]['program_outcome']);
        $this->assertStringContainsString('Outcome cell is empty', $result['warnings']);
    }

    public function test_section_headers_and_copied_indicators_are_retried_instead_of_used_as_labels(): void
    {
        $document = $this->source();
        Http::fakeSequence()
            ->push($this->response(['warnings' => '', 'mappings' => [['target_index' => 0, 'program' => 'Programs', 'program_outcome' => 'One curriculum revised']]]))
            ->push($this->response(['warnings' => '', 'mappings' => [['target_index' => 0, 'program' => 'Curricular reform', 'program_outcome' => 'Competitive graduates']]]));
        $result = app(TargetDocumentAi::class)->hierarchy($document, [$this->target()]);
        $this->assertSame('Curricular reform', $result['mappings'][0]['program']);
        $this->assertSame('Competitive graduates', $result['mappings'][0]['program_outcome']);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['input'][0]['content'][0]['detail'] === 'high' && $request['model'] === 'document-reader-model');
    }

    public function test_repeated_strategic_headings_are_flagged_rather_than_presented_as_a_program(): void
    {
        $document = $this->source();
        $wrong = $this->response(['warnings' => '', 'mappings' => [['target_index' => 0, 'program' => 'Strategic Goal 1: Education', 'program_outcome' => 'Strategic Objective 1: Quality']]]);
        Http::fakeSequence()->push($wrong)->push($wrong);
        $result = app(TargetDocumentAi::class)->hierarchy($document, [$this->target()]);
        $this->assertNull($result['mappings'][0]['program']);
        $this->assertNull($result['mappings'][0]['program_outcome']);
        $this->assertStringContainsString('rejected', $result['warnings']);
    }

    public function test_multi_page_sources_can_keep_more_than_forty_distinct_indicators(): void
    {
        $document = $this->source();
        $targets = [];
        for ($index = 1; $index <= 41; $index++) {
            $targets[] = [...$this->target(), 'title' => 'Indicator '.$index, 'success_indicator' => 'Deliver output '.$index, 'source_excerpt' => 'Deliver output '.$index, 'program' => 'Curricular reform', 'program_outcome' => 'Competitive graduates'];
        }
        Http::fakeSequence()->push($this->response(['summary' => 'All source rows', 'warnings' => '', 'targets' => $targets]));
        $result = app(TargetDocumentAi::class)->analyze($document);
        $this->assertCount(41, $result['targets']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['max_output_tokens'] === 32000);
    }
}
