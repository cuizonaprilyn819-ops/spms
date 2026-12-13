<?php

namespace Tests\Feature;

use App\Models\{EvaluationCycle, Ipcr, Office, OfficeTarget, TargetDocument, User};
use App\Services\{ReportTargetContext, TargetDocumentAi};
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReportTargetWordingTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $this->seed(RoleSeeder::class);
        $office = Office::factory()->create(['campus' => 6]);
        $user = User::factory()->create(['office_id' => $office->id])->assignRole('Supervisor');
        $cycle = EvaluationCycle::create(['year' => 2026, 'semester' => EvaluationCycle::SECOND_SEMESTER, 'status' => 'open']);
        $target = OfficeTarget::create(['title' => 'Articles', 'success_indicator' => '44 articles submitted', 'target_value' => 44, 'unit_of_measure' => 'articles', 'weight' => 10, 'deadline' => '2026-12-31', 'priority' => 'medium', 'created_by' => $user->id, 'evaluation_cycle_id' => $cycle->id]);
        $target->offices()->attach($office, ['allocated_target_value' => 44]);
        $target->assignedEmployees()->attach($user, ['allocated_target_value' => 2, 'accepted_at' => now(), 'assigned_by' => $user->id]);
        $document = TargetDocument::create(['created_by' => $user->id, 'evaluation_cycle_id' => $cycle->id, 'original_name' => 'source.pdf', 'path' => 'source.pdf', 'mime_type' => 'application/pdf', 'status' => 'review']);
        $document->drafts()->create(['office_target_id' => $target->id, 'proposal' => ['program' => 'SPOTLIGHT', 'program_outcome' => 'Stronger university visibility', 'source_excerpt' => 'SPOTLIGHT: 44 articles submitted']]);
        $ipcr = Ipcr::create(['office_target_id' => $target->id, 'employee_id' => $user->id, 'prepared_by' => $user->id, 'title' => 'Articles IPCR', 'success_indicators' => '44 articles submitted', 'targets' => '44 articles submitted', 'status' => 'draft']);
        return compact('user', 'target', 'ipcr');
    }

    public function test_existing_report_paraphrases_hierarchy_and_uses_personal_quantity_with_source_retained(): void
    {
        extract($this->fixture());
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test']);
        Http::fake(['*' => Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['strategic_program' => 'SPOTLIGHT university communications', 'program_outcome' => 'Increase the university’s public visibility', 'success_indicators' => 'Submit 2 articles for university publication.'])]]]]])]);
        $this->actingAs($user)->get(route('report-workflow.edit', ['ipcr', $ipcr]))->assertOk()->assertSee('SPOTLIGHT')->assertSee('Program Outcome');
        $this->post(route('report-workflow.paraphrase', ['ipcr', $ipcr]))->assertSessionHasNoErrors();
        $ipcr->refresh();
        $this->assertSame('Submit 2 articles for university publication.', $ipcr->success_indicators);
        $context = app(ReportTargetContext::class)->display($ipcr);
        $this->assertSame('SPOTLIGHT', $context['source']['strategic_program']);
        $this->assertSame('44 articles submitted', $context['source']['success_indicators']);
        $this->assertEquals(2, $context['source']['quantity']);
        $this->get(route('reports.show', 'ipcr'))->assertOk()->assertSee('SPOTLIGHT university communications')->assertSee('Increase the university');
        $this->get(route('reports.excel', 'ipcr'))->assertOk();
        $ipcr->update(['status' => 'approved']);
        $this->post(route('report-workflow.paraphrase', ['ipcr', $ipcr]))->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_wrong_quantity_and_unreadable_hierarchy_do_not_invent_source_fields(): void
    {
        $this->fixture();
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test']);
        Http::fake(['*' => Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['strategic_program' => 'Invented', 'program_outcome' => 'Invented', 'success_indicators' => 'Submit 44 articles.'])]]]]])]);
        $this->expectException(\RuntimeException::class);
        app(TargetDocumentAi::class)->reportWording(['strategic_program' => null, 'program_outcome' => null, 'quantity' => 2, 'unit_of_measure' => 'articles']);
    }

    public function test_adviser_wording_preview_supports_program_and_outcome_without_overwriting_source(): void
    {
        extract($this->fixture());
        config(['spms.target_assistance.enabled' => true]);
        $this->mock(\App\Services\AiAssistant::class, fn ($mock) => $mock->shouldReceive('draft')->twice()->andReturn('Improve university visibility'));
        $values = ['title' => $ipcr->title, 'strategic_program' => 'University communications', 'program_outcome' => 'Better public visibility'];
        foreach (['strategic_program', 'program_outcome'] as $field) {
            $this->actingAs($user)->postJson(route('target-assistance.preview'), [
                'action' => route('report-workflow.update', ['ipcr', $ipcr]), 'values' => $values, 'field' => $field,
            ])->assertOk()->assertSee('Improve university visibility');
        }
        $this->assertNull($ipcr->fresh()->target_context);
        $this->assertSame('SPOTLIGHT', app(ReportTargetContext::class)->source($ipcr)['strategic_program']);
        $this->assertDatabaseCount('target_assistances', 2);
    }

    public function test_employee_can_save_an_accepted_wording_suggestion_through_the_ipcr_api(): void
    {
        extract($this->fixture());
        $ipcr->delete();
        $user->syncRoles(['Employee']);
        config(['spms.target_assistance.enabled' => true, 'spms.ai.enabled' => false]);
        $this->mock(\App\Services\AiAssistant::class, fn ($mock) => $mock->shouldReceive('draft')->once()
            ->andReturn('University articles IPCR'));
        $payload = ['office_target_id' => $target->id, 'employee_id' => $user->id, 'title' => 'Articles IPCR', 'success_indicators' => '44 articles submitted'];
        $this->actingAs($user)->postJson(route('target-assistance.preview'), [
            'action' => route('ipcrs.store'), 'values' => $payload, 'field' => 'title',
        ])->assertOk();
        $suggestion = \App\Models\TargetAssistance::sole();

        $response = $this->postJson('/api/ipcrs', [...$payload, 'title' => $suggestion->suggestion, 'ai_assistance' => [$suggestion->id]])
            ->assertOk()->assertJsonStructure(['redirect']);
        $report = Ipcr::sole();
        $response->assertJsonPath('redirect', route('ipcrs.show', $report));
        $this->assertSame('University articles IPCR', $report->title);
        $this->assertNotNull($suggestion->fresh()->accepted_at);
    }

    public function test_ipcr_creation_keeps_submitted_wording_when_automatic_rewrite_fails_validation(): void
    {
        extract($this->fixture());
        $ipcr->delete();
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test']);
        Http::fake(['*' => Http::response(['status' => 'completed', 'output' => [
            ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode([
                'strategic_program' => 'SPOTLIGHT', 'program_outcome' => 'University visibility',
                'success_indicators' => 'Submit two articles for publication.',
            ])]]],
        ]])]);

        $this->actingAs($user)->postJson('/api/ipcrs', [
            'office_target_id' => $target->id,
            'title' => 'My articles',
            'success_indicators' => 'Submit 2 articles.',
            'targets' => 'Prepare 2 articles for review.',
        ])->assertOk()->assertJsonPath('message', 'IPCR saved with your wording. The automatic rewrite could not be verified.');

        $report = Ipcr::sole();
        $context = app(ReportTargetContext::class)->display($report);
        $this->assertSame('Submit 2 articles.', $report->success_indicators);
        $this->assertSame('Prepare 2 articles for review.', $report->targets);
        $this->assertEquals(2, $context['source']['quantity']);
        $this->assertArrayNotHasKey('paraphrased_at', $context);
        Http::assertSentCount(1);
    }

    public function test_new_ipcr_from_an_assigned_target_is_already_paraphrased(): void
    {
        extract($this->fixture());
        $ipcr->delete();
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test']);
        $this->mock(TargetDocumentAi::class, fn ($mock) => $mock->shouldReceive('reportWording')->once()
            ->withArgs(fn ($source) => $source['strategic_program'] === 'SPOTLIGHT' && (float) $source['quantity'] === 2.0)
            ->andReturn(['strategic_program' => 'SPOTLIGHT communications', 'program_outcome' => 'Improve public visibility', 'success_indicators' => 'Submit 2 articles for publication.']));
        $this->actingAs($user)->post(route('ipcrs.store'), ['office_target_id' => $target->id, 'title' => 'My articles', 'success_indicators' => '44 articles submitted'])->assertSessionHasNoErrors()->assertRedirect();
        $created = Ipcr::sole();
        $this->assertSame('Submit 2 articles for publication.', $created->success_indicators);
        $this->assertSame('SPOTLIGHT communications', app(ReportTargetContext::class)->display($created)['strategic_program']);
    }
}
