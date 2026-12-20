<?php

namespace Tests\Feature;

use App\Models\{Ipcr, Office, OfficeTarget, TargetMov, User};
use App\Services\ReportEvidence;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Http, Storage};
use Tests\TestCase;

class MovQuestionnaireWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test']);
        $user = User::factory()->create(['office_id' => Office::factory()->create()->id])->assignRole('Employee');
        $target = OfficeTarget::create(['title' => 'University articles', 'success_indicator' => '44 articles submitted to the university platform', 'target_value' => 44, 'unit_of_measure' => 'articles', 'weight' => 10, 'deadline' => '2026-12-31', 'priority' => 'medium', 'created_by' => $user->id]);
        $target->offices()->attach($user->office_id, ['allocated_target_value' => 44]);
        $target->assignedEmployees()->attach($user, ['accepted_at' => now(), 'allocated_target_value' => 2, 'assigned_by' => $user->id]);
        $this->actingAs($user);
        return [$user, $target];
    }

    private function response(array $data): array
    {
        return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($data)]]]]];
    }

    private function questions(): array
    {
        return ['questions' => [['id' => 'q1', 'label' => 'How many articles did you submit?', 'type' => 'number', 'required' => true], ['id' => 'q2', 'label' => 'Which platform published the articles?', 'type' => 'text', 'required' => true]], 'guidance' => 'Attach published articles showing the platform and dates.'];
    }

    private function findings(bool $satisfied): array
    {
        return ['summary' => $satisfied ? 'Two articles are evidenced.' : 'The files do not establish two published articles.', 'user_data_summary' => 'The user reports two university articles.', 'file_findings_summary' => $satisfied ? 'Two distinct dated articles are visible.' : 'Only one article is visible; the other file is unrelated.', 'discrepancies' => $satisfied ? '' : 'The claimed second article is not evidenced.', 'supported' => true, 'satisfies_target' => $satisfied, 'target_assessment' => $satisfied ? 'The two-article allocation is satisfied.' : 'The confirmed allocation requires two articles.', 'statement' => $satisfied ? 'Submitted 2 articles to the university platform.' : 'Submitted 1 evidenced article.', 'source_excerpts' => ['article1.png page 1: publication record.', 'article2.png page 1: supporting record.'], 'limitations' => ''];
    }

    public function test_question_failure_is_visible_to_browser_api_and_native_page(): void
    {
        [, $target] = $this->fixture();
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Unavailable']], 503)]);
        $this->postJson('/api/movs/questions', ['target_ref' => 'office:'.$target->id])
            ->assertUnprocessable()->assertJsonValidationErrors('questions');
        $this->from(route('office-targets.show', $target))
            ->post(route('movs.questions'), ['target_ref' => 'office:'.$target->id])
            ->assertRedirect(route('office-targets.show', $target))->assertSessionHasErrors('questions');
        $this->get(route('office-targets.show', $target))->assertOk()
            ->assertSee('AI could not prepare the questions. Please retry.');
    }

    public function test_employee_can_generate_an_ipcr_draft_with_goals_and_targets_before_uploading_mov(): void
    {
        [$user, $target] = $this->fixture();
        config(['spms.ai.enabled' => false]);
        $cycle = \App\Models\EvaluationCycle::create(['year' => 2026, 'semester' => \App\Models\EvaluationCycle::SECOND_SEMESTER, 'status' => 'open']);
        $target->update(['evaluation_cycle_id' => $cycle->id]);
        $otherTarget = $target->replicate()->fill(['title' => 'Prepare campus newsletter', 'success_indicator' => 'One campus newsletter published']);
        $otherTarget->save();
        $otherTarget->offices()->attach($user->office_id, ['allocated_target_value' => 1]);
        $otherTarget->assignedEmployees()->attach($user, ['accepted_at' => now(), 'allocated_target_value' => 1, 'assigned_by' => $user->id]);
        $document = \App\Models\TargetDocument::create(['created_by' => $user->id, 'evaluation_cycle_id' => $cycle->id,
            'original_name' => 'Planning.pdf', 'path' => 'planning.pdf', 'mime_type' => 'application/pdf']);
        $document->drafts()->create(['office_target_id' => $target->id, 'proposal' => ['goal_hierarchy' => [
            'category' => 'Core Functions', 'goal_title' => 'University communications', 'objective' => 'Publish campus updates',
        ]]]);

        $this->get(route('ipcrs.create', ['office_target_id' => $target->id]))->assertOk()
            ->assertSee('University communications')->assertSee('Publish campus updates');
        $this->post(route('ipcrs.store'), ['office_target_id' => $target->id, 'title' => 'My communication IPCR',
            'success_indicators' => 'I will submit two campus updates.'])->assertSessionHasNoErrors()->assertRedirect();

        $report = Ipcr::sole();
        $this->assertSame(Ipcr::STATUS_DRAFT, $report->status);
        $draft = $this->get(route('reports.show', 'ipcr'))->assertOk()->viewData('forms')[0];
        $this->assertCount(2, $draft['rows']);
        $this->assertStringContainsString('Publish campus updates', implode(' ', array_column($draft['rows'], 0)));
        $this->assertStringContainsString('I will submit two campus updates.', implode(' ', array_column($draft['rows'], 0)));
        $this->assertSame(['', ''], array_column($draft['rows'], 2));
        $this->patch(route('report-workflow.submit', ['ipcr', $report]))->assertSessionHasErrors('mov');

        $this->post(route('target-movs.store', $target), ['accomplishment' => 'Published two campus updates.', 'completed_value' => 2,
            'files' => [$this->movImage('completed-updates.png')]])->assertSessionHasNoErrors();
        $this->patch(route('target-movs.complete', $target))->assertRedirect();
        $generated = $this->get(route('reports.show', 'ipcr'))->assertOk()->viewData('forms')[0];
        $this->assertCount(1, $generated['rows']);
        $this->assertStringContainsString('I will submit two campus updates.', $generated['rows'][0][0]);
        $this->assertSame('Published two campus updates.', $generated['rows'][0][2]);
        $this->assertSame(['completed-updates.png'], array_column($generated['mov_appendix'], 'name'));

        $this->post(route('ipcrs.store'), ['office_target_id' => $otherTarget->id, 'title' => 'My newsletter IPCR',
            'success_indicators' => 'I will publish one campus newsletter.'])->assertSessionHasNoErrors();
        $this->post(route('target-movs.store', $otherTarget), ['accomplishment' => 'Published the campus newsletter.', 'completed_value' => 1,
            'files' => [$this->movImage('newsletter-mov.png')]])->assertSessionHasNoErrors();
        $this->patch(route('target-movs.complete', $otherTarget))->assertRedirect();
        $preview = $this->get(route('reports.show', 'ipcr'))->assertOk();
        $forms = $preview->viewData('forms');
        $this->assertCount(1, $forms);
        $this->assertCount(2, $forms[0]['rows']);
        $this->assertEqualsCanonicalizing(['Published two campus updates.', 'Published the campus newsletter.'], array_column($forms[0]['rows'], 2));
        $this->assertEqualsCanonicalizing(['completed-updates.png', 'newsletter-mov.png'], array_column($forms[0]['mov_appendix'], 'name'));
        foreach (TargetMov::all() as $file) {
            $preview->assertSee('src="'.route('target-movs.preview', $file).'"', false);
        }
        $pdf = $this->get(route('reports.pdf', 'ipcr'))->assertOk()->getContent();
        $this->assertStringContainsString('/Subtype /Image', $pdf);
        $word = $this->get(route('reports.word', 'ipcr'))->assertOk()->getContent();
        foreach (TargetMov::all() as $file) {
            $this->assertStringContainsString('word/media/mov-'.$file->id.'.', $word);
        }
    }

    public function test_report_action_is_outside_mov_and_questions_open_through_browser_api(): void
    {
        [, $target] = $this->fixture();
        $page = $this->get(route('office-targets.show', $target))->assertOk()->getContent();
        $start = strpos($page, '<section id="target-movs"');
        $mov = substr($page, $start, strpos($page, '</section>', $start) - $start);
        $this->assertStringNotContainsString('Choose a report type', $mov);
        $this->assertStringContainsString('Upload MOV files', $mov);
        $report = substr($page, strpos($page, '<section aria-labelledby="target-report-heading"'));
        $this->assertStringContainsString('Choose a report type', $report);
        $this->assertStringContainsString(route('ipcrs.create', ['office_target_id' => $target->id]), $report);
        $this->assertStringNotContainsString(route('upcrs.create'), $report);
        Http::fakeSequence()->push($this->response([...$this->questions(), 'mov_title' => 'Article publication evidence', 'mov_description' => 'Supporting files for the assigned university articles.']));
        $response = $this->postJson('/api/movs/questions', ['target_ref' => 'office:'.$target->id])
            ->assertOk()->assertJsonStructure(['redirect']);
        Http::assertSent(function ($request) {
            // JSON mode checks input messages, not only the top-level instructions.
            $this->assertSame('json_object', $request['text']['format']['type']);
            $this->assertSame('developer', $request['input'][0]['role']);
            $this->assertStringContainsString('JSON', $request['input'][0]['content'][0]['text']);
            $this->assertSame('user', $request['input'][1]['role']);
            $this->assertIsArray(json_decode($request['input'][1]['content'][0]['text'], true));
            return true;
        });
        $this->get($response->json('redirect'))->assertOk()->assertSee('How many articles')->assertSee('name="files[]"', false)
            ->assertSee('Article publication evidence')->assertSee('Supporting files for the assigned university articles.');
    }

    public function test_ipcr_wording_correction_keeps_completed_assignment_and_submitted_mov(): void
    {
        [$employee, $target] = $this->fixture();
        $cycle = \App\Models\EvaluationCycle::create(['year' => 2026, 'semester' => \App\Models\EvaluationCycle::SECOND_SEMESTER, 'status' => 'open']);
        $target->update(['evaluation_cycle_id' => $cycle->id]);
        $head = User::factory()->create(['office_id' => $employee->office_id])->assignRole('Unit Head');
        $employee->office->update(['head_id' => $head->id]);
        $ipcr = Ipcr::create(['office_target_id' => $target->id, 'office_id' => $employee->office_id,
            'employee_id' => $employee->id, 'prepared_by' => $employee->id, 'title' => 'Campus articles', 'status' => Ipcr::STATUS_DRAFT]);
        $route = fn ($action) => route('report-workflow.'.$action, ['ipcr', $ipcr]);
        $upload = ['mov_flow' => 'files-first', 'target_ref' => 'office:'.$target->id, 'completed_value' => 2];
        Http::fakeSequence()->push($this->response([...$this->findings(true), 'mov_title' => 'Articles', 'mov_description' => 'Dated articles',
            'followup_questions' => [], 'verified_completed_value' => 2]));
        $this->post(route('movs.store'), [...$upload, 'files' => [$this->movImage('original.png')]])->assertSessionHasNoErrors();
        $this->patch(route('target-movs.complete', $target))->assertRedirect();
        $this->patch($route('submit'))->assertSessionHasNoErrors();
        $original = \App\Services\ReportCorrection::context($ipcr->fresh());
        $completed = $target->assignedEmployees()->first()->pivot->completed_at;
        $this->actingAs($head)->patch($route('return'), ['correction_type' => 'wording', 'remarks' => 'Use the past tense.'])->assertSessionHasNoErrors();
        $this->assertNotNull($completed);
        $this->assertEquals($completed, $target->assignedEmployees()->first()->pivot->completed_at);
        $this->actingAs($employee)->get(route('office-targets.show', $target))->assertOk()->assertDontSee('Upload revised MOV');
        $this->post(route('movs.store'), [...$upload, 'files' => [$this->movImage('blocked.png')]])->assertUnprocessable();
        $this->put($route('wording'), ['version' => \App\Services\ReportCorrection::current($ipcr->fresh())['version'],
            'lines' => ['office-'.$target->id => ['statement' => 'Published two campus articles.']], 'matches_evidence' => 1])->assertSessionHasNoErrors();
        $this->patch($route('submit'))->assertSessionHasNoErrors();
        $after = \App\Services\ReportCorrection::context($ipcr->fresh());
        $this->assertSame($original['submitted_mov_id'], $after['submitted_mov_id']);
        $this->assertSame('Published two campus articles.', $after['submitted_accomplishment']);
        $this->actingAs($head)->patch($route('approve'), ['quality_rating' => 4, 'efficiency_rating' => 5, 'timeliness_rating' => 3])->assertSessionHasNoErrors();
        $this->assertSame(Ipcr::STATUS_APPROVED, $ipcr->fresh()->status);
        $this->assertEquals(4, $ipcr->fresh()->average_rating);
        Http::assertSentCount(1);
    }

    public function test_returned_ipcr_reopens_mov_and_rated_target_appears_in_accomplishments(): void
    {
        [$employee, $target] = $this->fixture();
        $cycle = \App\Models\EvaluationCycle::create(['year' => 2026, 'semester' => \App\Models\EvaluationCycle::SECOND_SEMESTER, 'status' => 'open']);
        $target->update(['evaluation_cycle_id' => $cycle->id]);
        $head = User::factory()->create(['office_id' => $employee->office_id])->assignRole('Unit Head');
        $employee->office->update(['head_id' => $head->id]);
        $ipcr = Ipcr::create(['office_target_id' => $target->id, 'office_id' => $employee->office_id,
            'employee_id' => $employee->id, 'prepared_by' => $employee->id, 'title' => 'Campus articles', 'status' => Ipcr::STATUS_DRAFT]);
        $reviewRoute = fn ($action) => route('report-workflow.'.$action, ['ipcr', $ipcr]);
        $upload = ['mov_flow' => 'files-first', 'target_ref' => 'office:'.$target->id];
        $findings = [...$this->findings(true), 'mov_title' => 'Article evidence', 'mov_description' => 'Dated articles', 'followup_questions' => []];
        Http::fakeSequence()->push($this->response([...$findings, 'verified_completed_value' => 2]))
            ->push($this->response([...$findings, 'statement' => 'Published three verified articles.', 'verified_completed_value' => 3]));

        $this->post(route('movs.store'), [...$upload, 'completed_value' => 2, 'files' => [$this->movImage('initial.png')]])->assertSessionHasNoErrors();
        $this->patch(route('target-movs.complete', $target))->assertRedirect(route('ipcrs.show', $ipcr));
        $this->patch($reviewRoute('submit'))->assertSessionHasNoErrors();
        $this->get(route('office-targets.show', $target))->assertOk()->assertSee('This IPCR is awaiting review.')->assertDontSee('Upload MOV files');
        $this->post(route('movs.store'), [...$upload, 'completed_value' => 3, 'files' => [$this->movImage('locked.png')]])->assertUnprocessable();

        $this->actingAs($head)->patch($reviewRoute('return'), ['correction_type' => 'mov', 'remarks' => 'Include the third publication.'])->assertSessionHasNoErrors();
        $this->assertSame(Ipcr::STATUS_RETURNED, $ipcr->fresh()->status);
        $this->assertSame('MOV revision required — Include the third publication.', $ipcr->statusHistories()->latest('id')->first()->remarks);
        $this->assertNull($target->assignedEmployees()->first()->pivot->completed_at);
        $this->actingAs($employee)->get(route('office-targets.show', $target))->assertOk()->assertSee('Upload revised MOV');
        $this->patch(route('target-movs.complete', $target))->assertUnprocessable();
        $this->get(route('movs.create', ['office_target_id' => $target->id]))->assertOk()->assertSee('Total accomplished so far');
        $this->post(route('movs.store'), [...$upload, 'completed_value' => 3, 'files' => [$this->movImage('revised.png')]])->assertSessionHasNoErrors();
        $this->patch(route('target-movs.complete', $target))->assertRedirect(route('ipcrs.show', $ipcr));
        $this->patch($reviewRoute('submit'))->assertSessionHasNoErrors();
        $this->assertSame(Ipcr::STATUS_RESUBMITTED, $ipcr->fresh()->status);
        $this->assertEquals(3, $target->assignedEmployees()->first()->pivot->completed_value);
        $this->actingAs($head)->patch($reviewRoute('approve'), ['quality_rating' => 4, 'efficiency_rating' => 5, 'timeliness_rating' => 3])->assertSessionHasNoErrors();
        $this->actingAs($employee)->get(route('accomplishments.index'))->assertOk()->assertSee('My rated targets')
            ->assertSee('Published three verified articles.')->assertSee('Rating 4.00');
    }

    public function test_office_head_report_menu_offers_unit_report_without_an_individual_assignment(): void
    {
        [$employee, $target] = $this->fixture();
        $head = User::factory()->create(['office_id' => $employee->office_id])->assignRole('Unit Head');

        $this->actingAs($head)->get(route('office-targets.show', $target))->assertOk()
            ->assertSee('Choose a report type')
            ->assertSee(route('upcrs.create'), false)
            ->assertDontSee(route('dpcrs.create'), false)
            ->assertDontSee(route('ipcrs.create', ['office_target_id' => $target->id]), false);
    }

    public function test_exhausted_ai_quota_explains_why_upload_questions_cannot_start(): void
    {
        [, $target] = $this->fixture();
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['code' => 'insufficient_quota', 'message' => 'Private provider details']], 429)]);
        $response = $this->postJson('/api/movs/questions', ['target_ref' => 'office:'.$target->id]);
        $response->assertUnprocessable()->assertJsonValidationErrors('questions');
        $this->assertStringContainsString('credits or the project spending limit', $response->json('errors.questions.0'));
        $this->assertStringNotContainsString('Private provider details', $response->getContent());
    }

    public function test_files_first_upload_asks_only_missing_details_then_rechecks_original_files(): void
    {
        [$user, $target] = $this->fixture();
        $question = ['id' => 'q1', 'label' => 'Which campus is shown in the undated record?', 'type' => 'text', 'required' => true];
        $pending = [...$this->findings(true), 'mov_title' => 'Article evidence', 'mov_description' => 'Two article records; campus needs clarification.', 'followup_questions' => [$question], 'verified_completed_value' => 2];
        Http::fakeSequence()->push($this->response($pending))->push($this->response([
            ...$this->findings(false), 'mov_title' => 'Article evidence', 'mov_description' => 'Records reviewed with campus clarification.', 'followup_questions' => [], 'verified_completed_value' => 1,
        ]));
        $this->get(route('movs.create', ['office_target_id' => $target->id]))->assertOk()
            ->assertSee('Upload MOV and analyze files')->assertSee('name="files[]"', false)->assertDontSee('name="questionnaire_token"', false);
        Http::assertNothingSent();
        $this->post(route('movs.store'), ['mov_flow' => 'files-first', 'completed_value' => 2, 'target_ref' => 'office:'.$target->id,
            'files' => [$this->movImage('articles.png'), $this->movImage('support.png')]])->assertSessionHasNoErrors()->assertRedirect();
        $file = TargetMov::with('analysis')->firstOrFail();
        $this->assertFalse($file->analysis->findings['satisfies_target']);
        $this->assertNull($file->analysis->statement);
        $this->assertEquals(2, $target->assignedEmployees()->first()->pivot->completed_value);
        $this->get(route('office-targets.show', $target))->assertOk()->assertSee($question['label']);
        $report = Ipcr::create(['office_target_id' => $target->id, 'employee_id' => $user->id, 'prepared_by' => $user->id, 'title' => 'Test', 'status' => 'draft']);
        $this->assertNotEmpty(app(ReportEvidence::class)->issues($report));
        $url = route('evidence.answers', ['target-mov', $file->id]);
        $version = hash('sha256', json_encode([$question]));
        $this->postJson($url, ['analysis_version' => 'stale', 'answers' => ['q1' => 'Campus 6']])->assertUnprocessable();
        $this->postJson($url, ['analysis_version' => $version, 'answers' => []])->assertUnprocessable();
        $stranger = User::factory()->create()->assignRole('Employee');
        $this->actingAs($stranger)->postJson($url, ['analysis_version' => $version, 'answers' => ['q1' => 'Campus 6']])->assertForbidden();
        $this->actingAs($user)->post($url, ['analysis_version' => $version, 'answers' => ['q1' => 'Campus 6']])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Campus 6', $file->fresh()->submission_context['answers']['q1']);
        foreach (TargetMov::all() as $member) $this->assertSame('Campus 6', $member->submission_context['answers']['q1']);
        $this->assertFalse($file->fresh()->analysis->findings['satisfies_target']);
        $this->assertNotEmpty(app(ReportEvidence::class)->issues($report));
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => str_contains(json_encode($r['input']), 'Campus 6') && str_contains(json_encode($r['input']), 'input_image'));
    }

    public function test_files_first_accepts_overachievement_and_checks_the_full_reported_quantity(): void
    {
        [$user, $target] = $this->fixture();
        $target->assignedEmployees()->updateExistingPivot($user->id, ['allocated_target_value' => 5]);
        $this->get(route('movs.create', ['office_target_id' => $target->id]))->assertOk()
            ->assertSee('Assigned quantity')->assertSee('Total accomplished so far');
        $findings = [...$this->findings(true), 'mov_title' => 'Published article records',
            'mov_description' => 'Dated university articles.', 'followup_questions' => []];
        Http::fakeSequence()->push($this->response([...$findings, 'verified_completed_value' => 10]))
            ->push($this->response([...$findings, 'verified_completed_value' => 5]));
        $this->post(route('movs.store'), ['mov_flow' => 'files-first', 'target_ref' => 'office:'.$target->id,
            'files' => [$this->movImage('missing-quantity.png')]])->assertSessionHasErrors('completed_value');
        $this->assertDatabaseCount('target_movs', 0);
        $this->post(route('movs.store'), ['mov_flow' => 'files-first', 'completed_value' => 10, 'target_ref' => 'office:'.$target->id,
            'files' => [$this->movImage('articles.png')]])->assertSessionHasNoErrors()->assertRedirect();
        $file = TargetMov::with('analysis')->firstOrFail();
        $this->assertEquals(10, $target->assignedEmployees()->first()->pivot->completed_value);
        $this->assertEquals(10, $file->submission_context['reported_completed_value']);
        $this->assertTrue($file->analysis->findings['reported_quantity_supported']);
        $this->assertTrue($file->analysis->findings['satisfies_target']);
        $this->assertNotNull($file->analysis->statement);
        $this->get(route('office-targets.show', $target))->assertOk()->assertSee('Published article records')
            ->assertSee('Mark My Target Complete')->assertDontSee('Save answers and recheck MOV');
        $this->post(route('target-movs.complete', $target), ['_method' => 'PATCH'])->assertRedirect();
        $this->post(route('movs.store'), ['mov_flow' => 'files-first', 'completed_value' => 10, 'target_ref' => 'office:'.$target->id,
            'files' => [$this->movImage('revised.png')]])->assertSessionHasNoErrors()->assertRedirect();
        $revised = TargetMov::with('analysis')->latest('id')->firstOrFail();
        $this->assertFalse($revised->analysis->findings['reported_quantity_supported']);
        $this->assertFalse($revised->analysis->findings['satisfies_target']);
        $this->assertNull($revised->analysis->statement);
        $this->get(route('office-targets.show', $target))->assertOk()->assertSee('The MOV does not yet verify the full reported quantity.');
        Http::assertSentCount(2);
    }

    public function test_unsubstantiated_findings_are_visible_but_cannot_pass_the_target(): void
    {
        [$user, $target] = $this->fixture();
        Http::fakeSequence()->push($this->response([...$this->findings(true),
            'statement' => null, 'source_excerpts' => [], 'limitations' => 'This document contains simulated test evidence.',
            'mov_title' => 'Simulated maintenance evidence', 'mov_description' => 'A simulated test record.', 'followup_questions' => [], 'verified_completed_value' => null,
            'recommended_evidence' => 'Upload a dated record for each completed output.',
        ]));
        $this->post(route('movs.store'), ['mov_flow' => 'files-first', 'completed_value' => 2, 'target_ref' => 'office:'.$target->id,
            'files' => [$this->movImage('simulated.png')]])->assertSessionHasNoErrors();
        $file = TargetMov::with('analysis')->firstOrFail();
        $this->assertSame('completed', $file->analysis->status);
        $this->assertFalse($file->analysis->findings['supported']);
        $this->assertFalse($file->analysis->findings['satisfies_target']);
        $this->assertNull($file->analysis->statement);
        $this->get(route('office-targets.show', $target))->assertOk()->assertSee('This document contains simulated test evidence.')
            ->assertSee('target remains unverified')->assertSee('Upload a dated record for each completed output.')
            ->assertDontSee('Mark My Target Complete');
        $this->patch(route('target-movs.complete', $target))->assertUnprocessable();
        $this->assertNull($target->assignedEmployees()->first()->pivot->completed_at);
        $report = Ipcr::create(['office_target_id' => $target->id, 'employee_id' => $user->id, 'prepared_by' => $user->id, 'title' => 'Test', 'status' => 'draft']);
        $this->assertNotEmpty(app(ReportEvidence::class)->issues($report));
        $this->putJson(route('evidence.statement', ['target-mov', $file->id]), ['statement' => 'Completed the target.'])->assertUnprocessable();
    }

    public function test_unreadable_mov_requests_a_clearer_image_and_blocks_completion(): void
    {
        [$user, $target] = $this->fixture();
        Http::fakeSequence()->push($this->response([...$this->findings(true),
            'mov_title' => 'Blurred record', 'mov_description' => 'Details are unreadable.',
            'unreadable_evidence' => true, 'recommended_evidence' => 'Upload a sharp photo of the signed record.',
            'followup_questions' => [['id' => 'q1', 'label' => 'What is the date?', 'type' => 'date', 'required' => true]],
            'verified_completed_value' => 2,
        ]));

        $this->post(route('movs.store'), ['mov_flow' => 'files-first', 'completed_value' => 2,
            'target_ref' => 'office:'.$target->id, 'files' => [$this->movImage('blurred.png')]])->assertSessionHasNoErrors();

        $this->get(route('office-targets.show', $target))->assertOk()
            ->assertSee('Provide a clearer image')->assertSee('Upload a sharp photo of the signed record.')
            ->assertDontSee('Save answers and recheck MOV')->assertDontSee('Mark My Target Complete');
        $this->patch(route('target-movs.complete', $target))->assertUnprocessable();
        $findings = TargetMov::sole()->analysis->findings;
        $this->assertFalse($findings['satisfies_target']);
        $this->assertNull($findings['verified_completed_value']);
    }

    public function test_report_target_accepts_file_first_batch_and_denies_another_uploaders_target(): void
    {
        [$user] = $this->fixture();
        Storage::fake('public');
        $report = Ipcr::factoryLike()->create(['employee' => $user, 'prepared_by_user' => $user]);
        $target = \App\Models\PerformanceTarget::factoryLike()->create(['targetable' => $report]);
        Http::fakeSequence()->push($this->response([...$this->findings(true), 'mov_title' => 'Report evidence', 'mov_description' => 'Supporting report records.', 'followup_questions' => []]));
        $this->post(route('movs.store'), ['mov_flow' => 'files-first', 'target_ref' => 'report:'.$target->id,
            'files' => [$this->movImage('records.png')]])->assertSessionHasNoErrors()->assertRedirect();
        $file = \App\Models\Mov::sole();
        $this->assertTrue($file->analysis->findings['satisfies_target']);
        $this->get(route('movs.show', $file))->assertOk()->assertSee('Report evidence');
        $this->actingAs(User::factory()->create()->assignRole('Employee'))
            ->postJson(route('movs.store'), ['mov_flow' => 'files-first', 'target_ref' => 'report:'.$target->id,
                'files' => [$this->movImage('foreign.png')]])->assertForbidden();
        $this->assertDatabaseCount('movs', 1);
        Http::assertSentCount(1);
    }

    public function test_files_first_batch_recovers_from_incomplete_findings_without_a_manual_retry(): void
    {
        [, $target] = $this->fixture();
        Http::fakeSequence()
            ->push($this->response(['summary' => 'Partial findings']))
            ->push($this->response([
                ...$this->findings(true), 'mov_title' => 'Four-session MOV',
                'mov_description' => 'Supporting records for the assigned target.', 'followup_questions' => [], 'verified_completed_value' => 2,
            ]));

        $this->post(route('movs.store'), [
            'mov_flow' => 'files-first', 'completed_value' => 2, 'target_ref' => 'office:'.$target->id,
            'files' => array_map(fn ($number) => $this->movImage('session-'.$number.'.png'), range(1, 4)),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $files = TargetMov::with('analysis')->get();
        $this->assertCount(4, $files);
        foreach ($files as $file) {
            $this->assertSame('completed', $file->analysis->status);
            $this->assertSame($files->modelKeys(), $file->analysis->findings['batch_evidence_ids']);
        }
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertTrue($request['text']['format']['strict']);
            $this->assertCount(4, array_filter($request['input'][0]['content'], fn ($item) => $item['type'] === 'input_image'));
        }
    }

    public function test_questions_answers_and_multiple_files_are_analyzed_together_and_summarized_separately(): void
    {
        [$user, $target] = $this->fixture();
        config(['spms.target_assistance.enabled' => true]);
        Http::fakeSequence()->push($this->response($this->questions()))->push($this->response($this->findings(true)));
        $start = $this->post(route('movs.questions'), ['target_ref' => 'office:'.$target->id])->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($start->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get($start->headers->get('Location'))->assertOk()->assertSee('How many articles')->assertSee('Which platform')->assertSee('name="files[]"', false);
        // The questionnaire upload must work without typing a title or description.
        $data = ['target_ref' => 'office:'.$target->id, 'questionnaire_token' => $query['questionnaire_token'], 'completed_value' => 2];
        $this->post(route('movs.store'), [...$data, 'answers' => ['q1' => 2], 'files' => [$this->movImage('article1.png')]])->assertSessionHasErrors('answers.q2');
        $this->assertDatabaseCount('target_movs', 0);
        $this->post(route('movs.store'), [...$data, 'answers' => ['q1' => 2, 'q2' => 'University platform'], 'files' => [$this->movImage('article1.png'), $this->movImage('article2.png')]])->assertSessionHasNoErrors()->assertRedirect();
        $files = TargetMov::with('analysis')->get();
        $this->assertCount(2, $files);
        foreach ($files as $file) {
            $this->assertStringContainsString('Evidence for: University articles', $file->accomplishment);
            $this->assertSame('completed', $file->analysis->status);
            $this->assertTrue($file->analysis->findings['satisfies_target']);
            $this->assertCount(2, $file->analysis->findings['batch_evidence_ids']);
            $this->assertEquals(2, $file->submission_context['answers']['q1']);
        }
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => str_contains($request['instructions'], 'Inspect ALL') && count(array_filter($request['input'][0]['content'], fn ($c) => $c['type'] === 'input_image')) === 2 && str_contains(json_encode($request['input']), 'University platform'));
        $response = $this->get(route('office-targets.show', $target))->assertOk()
            ->assertSee('User-provided data')->assertSee('Findings from uploaded files')->assertSee('Your submitted answers')
            ->assertSee('article1.png')->assertSee('article2.png');
        $this->assertSame(1, substr_count($response->getContent(), '>Evidence review</h3>'));

        $later = TargetMov::create([
            'office_target_id' => $target->id, 'user_id' => $user->id, 'office_id' => $user->office_id,
            'accomplishment' => 'Later submission', 'path' => 'later.pdf', 'original_name' => 'later.pdf',
        ]);
        $response = $this->get(route('office-targets.show', $target))->assertOk()
            ->assertSee('Latest submission')->assertDontSee('Earlier submission')
            ->assertDontSee('article1.png')->assertDontSee('article2.png')->assertSee('later.pdf');
        $this->assertMatchesRegularExpression('/<details[^>]*\bopen\b[^>]*>\s*<summary[^>]*>\s*Latest submission/', $response->getContent());
        $later->delete();
        $report = Ipcr::create(['office_target_id' => $target->id, 'employee_id' => $user->id, 'prepared_by' => $user->id, 'title' => 'Articles IPCR', 'status' => 'draft']);
        $this->assertSame([], app(ReportEvidence::class)->issues($report));
        Storage::disk('local')->delete($files->last()->path);
        $this->assertNotEmpty(app(ReportEvidence::class)->issues($report->fresh()));
    }

    public function test_missing_questionnaire_changed_allocation_and_unrelated_evidence_do_not_pass(): void
    {
        [$user, $target] = $this->fixture();
        Http::fakeSequence()->push($this->response($this->questions()))->push($this->response($this->findings(false)));
        $base = ['target_ref' => 'office:'.$target->id, 'title' => 'Article files', 'completed_value' => 2, 'answers' => ['q1' => 2, 'q2' => 'University platform']];
        $this->post(route('movs.store'), [...$base, 'files' => [$this->movImage('proof.png')]])->assertSessionHasErrors('questionnaire_token');
        $start = $this->post(route('movs.questions'), ['target_ref' => 'office:'.$target->id]);
        parse_str(parse_url($start->headers->get('Location'), PHP_URL_QUERY), $query);
        $target->assignedEmployees()->updateExistingPivot($user->id, ['allocated_target_value' => 3]);
        $this->post(route('movs.store'), [...$base, ...$query, 'files' => [$this->movImage('proof.png')]])->assertSessionHasErrors('questions');
        $target->assignedEmployees()->updateExistingPivot($user->id, ['allocated_target_value' => 2]);
        $this->post(route('movs.store'), [...$base, ...$query, 'files' => [$this->movImage('proof.png')]])->assertSessionHasNoErrors();
        $this->assertFalse(TargetMov::sole()->analysis->findings['satisfies_target']);
        $report = Ipcr::create(['office_target_id' => $target->id, 'employee_id' => $user->id, 'prepared_by' => $user->id, 'title' => 'IPCR', 'status' => 'draft']);
        $this->patch(route('report-workflow.submit', ['ipcr', $report]))->assertSessionHasErrors('mov');
        $this->assertSame('draft', $report->fresh()->status);
    }

    public function test_report_mov_answers_are_private_and_expired_questions_restart_the_flow(): void
    {
        [$user] = $this->fixture();
        Storage::fake('public');
        $report = Ipcr::factoryLike()->create(['employee' => $user, 'prepared_by_user' => $user]);
        $target = \App\Models\PerformanceTarget::factoryLike()->create(['targetable' => $report]);
        $target->update(['quantity' => 2, 'unit' => 'articles']);
        Http::fakeSequence()->push($this->response($this->questions()))->push($this->response($this->findings(true)));
        $start = $this->post(route('movs.questions'), ['target_ref' => 'report:'.$target->id])->assertSessionHasNoErrors();
        parse_str(parse_url($start->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->post(route('movs.store'), ['target_ref' => 'report:'.$target->id, ...$query, 'answers' => ['q1' => 2, 'q2' => 'University platform'], 'title' => 'Private evidence answers', 'files' => [$this->movImage('articles.png')]])->assertSessionHasNoErrors()->assertRedirect();
        $mov = \App\Models\Mov::sole();
        $this->assertSame('completed', $mov->analysis->status);
        $this->get(route('movs.show', $mov))->assertOk()->assertSee('University platform')->assertSee('User-provided data');
        $other = User::factory()->create()->assignRole('Employee');
        $this->actingAs($other)->get(route('movs.show', $mov))->assertForbidden();
        $this->get(route('movs.download', $mov))->assertForbidden();
        $this->post(route('movs.questions'), ['target_ref' => 'report:'.$target->id])->assertForbidden();
        $this->actingAs($user);
        \Illuminate\Support\Carbon::withTestNow(now()->addHours(3), function () use ($query) {
            $this->get(route('movs.create', $query))->assertRedirect(route('movs.create'))->assertSessionHasErrors('questions');
        });
        Http::assertSentCount(2);
    }
    private function movImage(string $filename): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($filename, file_get_contents(public_path('images/logoslsu.png')));
    }
}
