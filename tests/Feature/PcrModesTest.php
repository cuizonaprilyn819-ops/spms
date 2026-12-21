<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\PerformanceTarget;
use App\Models\PlanningGrant;
use App\Models\PlanningOutput;
use App\Models\PositionTitle;
use App\Models\TargetDocument;
use App\Models\User;
use App\Services\CommitmentPlanning;
use App\Services\PcrSuggestions;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PcrModesTest extends TestCase
{
    use RefreshDatabase;

    public function test_ai_cannot_change_quantities_dates_or_score_a_shortfall_as_complete(): void
    {
        $ai = new PcrSuggestions;
        $input = ['indicator' => 'Conduct [M0] by [M1].'];
        $this->assertSame(['wording' => 'coordinate [M0] by [M1]'], $ai::validate($input, [
            'wording' => 'The division will coordinate [M0] by [M1]',
        ], false));
        foreach (['conduct 12 by [M1]', 'run [M1] by [M0]', 'conduct [M0] by [M1] in 2029', 'approved [M0] by [M1]'] as $unsafe) {
            $this->assertSame([], $ai::validate($input, ['wording' => $unsafe], false));
        }
        $review = ['validated' => 4, 'allocation' => 5];
        $score = ['q' => 4, 'e' => 5, 't' => null, 'reason' => 'All work was delivered.'];
        $this->assertSame([], $ai::validate($review, [...$score, 'q' => 6], true));
        $hint = $ai::validate($review, $score, true);
        $this->assertNull($hint['e']);
        $this->assertNotSame($score['reason'], $hint['reason']);
        $this->assertNull($ai::validate(['validated' => 5, 'allocation' => 5], [...$score, 't' => 5], true)['t']);
    }

    public function test_background_ai_reuses_approved_numbers_and_does_not_write_scores(): void
    {
        $this->withoutVite();
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'mock', 'spms.ai.model' => 'test',
            'queue.connections.target-assistance' => ['driver' => 'sync']]);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => Http::response(['status' => 'completed', 'output' => [[
            'type' => 'message', 'content' => [['type' => 'output_text',
                'text' => '{"rows":[{"key":"t0","wording":"deliver [M0] by [M1]"}]}']],
        ]]])]);
        $target = new PerformanceTarget(['quantity' => 2, 'measurement' => 'count', 'unit' => 'sessions',
            'success_indicator' => 'Conduct 2 training sessions by June 30, 2027.', 'deadline' => '2027-06-30']);
        $target->id = 10;
        $plan = new CommitmentPlan(['level' => 'ipcr']);
        $ai = app(PcrSuggestions::class);
        $this->assertSame('I will conduct 2 training sessions by June 30, 2027.', $ai->indicators($plan, collect([$target]))[10]);
        $this->assertSame('I will deliver 2 training sessions by June 30, 2027.', $ai->indicators($plan, collect([$target]))[10]);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('evaluations', 0);
        $this->assertSame('Conduct 2 training sessions by June 30, 2027.', $target->success_indicator);
    }

    private function office(string $name, string $level, ?Office $parent): Office
    {
        $office = Office::factory()->create(['name' => $name, 'campus' => null, 'campus_id' => $this->site->id, 'organization_scope' => 'campus',
            'planning_level' => $level, 'parent_office_id' => $parent?->id, 'mandate' => 'Coordinate training and documentation',
            'hierarchy_verified_at' => now(), 'planning_reviewer_id' => $this->admin->id]);
        $head = User::factory()->create(['name' => $name.' Head', 'office_id' => $office->id, 'planning_duties' => 'Manage training and documentation']);
        $head->assignRole(['office' => 'Campus Director', 'division' => 'Division Head', 'unit' => 'Unit Head'][$level]);
        $office->update(['head_id' => $head->id]);

        return $office->fresh();
    }

    private Campus $site;

    private User $admin;

    public function test_split_assignments_generate_clean_drafts_partial_finals_and_approved_reports(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->withoutVite();
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->admin = User::factory()->create(['name' => 'Test administrator'])->assignRole('Administrator');
        $this->site = Campus::create(['name' => 'Test campus', 'code' => 'LAB']);
        $campus = $this->office('Sample Campus', 'office', null);
        $div1 = $this->office('North Division', 'division', $campus);
        $div2 = $this->office('South Division', 'division', $campus);
        $a = $this->office('Training Unit', 'unit', $div1);
        $b = $this->office('Support Unit', 'unit', $div1);
        $c = $this->office('Outreach Unit', 'unit', $div2);
        $cycle = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::FIRST_SEMESTER, 'status' => 'open',
            'planning_enabled' => true, 'multi_campus_enabled' => true, 'planning_root_level' => 'campus']);
        $planner = User::factory()->create(['name' => 'Sample Planner', 'office_id' => $campus->id])->assignRole('Planning Officer');
        PlanningGrant::create(['user_id' => $planner->id, 'scope' => 'campus', 'campus_id' => $this->site->id,
            'granted_by' => $this->admin->id, 'reason' => 'Test split']);
        $campus->update(['planning_reviewer_id' => $planner->id]);
        $root = app(CommitmentPlanning::class)->createPlan($campus->head, $cycle, $campus->fresh(), 'opcr', null);
        $doc = TargetDocument::create(['created_by' => $planner->id, 'evaluation_cycle_id' => $cycle->id, 'original_name' => 'synthetic.pdf',
            'path' => 'synthetic.pdf', 'mime_type' => 'application/pdf', 'status' => 'review']);
        $people = [];
        foreach ([[$a, 'Training Coordinator'], [$a, 'Training Assistant'], [$b, 'Support Officer'], [$c, 'Outreach Officer']] as $i => [$office,$position]) {
            $title = PositionTitle::create(['title' => $position, 'is_active' => true]);
            $people[] = User::factory()->create(['name' => 'Sample Employee '.chr(65 + $i), 'office_id' => $office->id, 'position_title_id' => $title->id,
                'planning_duties' => 'Conduct training and prepare monitoring reports'])->assignRole('Employee');
        }

        foreach ([['Conduct staff training', 'Conduct 12 training sessions by June 30, 2027.', [2, 3, 4, 3], 'sessions', 60],
            ['Prepare training reports', 'Prepare 4 training reports by June 30, 2027.', [1, 1, 1, 1], 'reports', 40]] as $i => [$title,$indicator,$amounts,$unit,$weight]) {
            $draft = $doc->drafts()->create(['proposal' => ['title' => $title, 'source_excerpt' => $indicator]]);
            $payload = ['target' => $title, 'success_indicator' => $indicator, 'measurement' => 'count', 'quantity' => array_sum($amounts),
                'unit' => $unit, 'whole_numbers' => true, 'weight' => $weight, 'deadline' => '2027-06-30', 'standards' => 'Dated records',
                'source_evidence' => $indicator, 'review_hierarchy' => ['category' => 'Professional growth', 'category_weight' => 100,
                    'goal_title' => 'Skills development', 'goal_weight' => 100, 'objective' => 'Improve staff capability'],
                'review_program' => 'Staff training', 'review_program_outcome' => 'Stronger skills',
                'recipient_type' => 'individual', 'person_shares' => array_combine(array_column($people, 'id'), $amounts), 'confirmed' => 1];
            $this->actingAs($planner)->post(route('target-drafts.assign-inline', $draft), $payload)->assertRedirect()->assertSessionHasNoErrors();
        }
        $plans = CommitmentPlan::orderBy('id')->get();
        $this->assertCount(10, $plans);

        $expected = [
            'Training Unit' => [5, 4], 'North Division' => [9, 8],
            'Sample Campus' => [12, 11], 'Sample Employee A' => [2, 2],
        ];
        foreach ($plans as $plan) {
            $owner = $plan->employee ?? $plan->office->head;
            $name = $plan->employee?->name ?? $plan->office->name;
            $params = ['type' => $plan->level, 'plan' => $plan->id];
            $this->actingAs($owner);
            if (isset($expected[$name])) {
                $this->get(route('planning.show', $plan))->assertOk()->assertSee('Generate '.strtoupper($plan->level).' draft');
                $preview = $this->get(route('reports.show', $params + ['mode' => 'draft']))->assertOk();
                $form = $preview->viewData('forms')[0];
                $this->assertCount(2, $form['rows']);
                $this->assertStringContainsString($expected[$name][0].' training sessions', implode(' ', $form['rows'][0]));
                $this->assertStringContainsString('Improve staff capability', implode(' ', $form['rows'][0]));
                if ($plan->level === 'opcr') {
                    $preview->assertSee('Program Outcomes')->assertDontSee('Approved By');
                    $this->assertSame('Stronger skills', $form['rows'][0][1]);
                    $this->assertStringContainsString('Staff training', $form['rows'][0][0]);
                }
                if ($plan->level === 'upcr') {
                    $this->assertStringContainsString('Training Coordinator', $form['rows'][0][3]);
                    $this->assertStringContainsString('Training Assistant', $form['rows'][0][3]);
                }
            }
            $this->post(route('planning.transition', [$plan, 'agree']), ['confirmed' => 1])->assertSessionHasNoErrors()->assertRedirect();
        }

        $scores = ['quality_rating' => 4, 'efficiency_rating' => 5, 'timeliness_rating' => 3, 'remarks' => 'Reviewer confirmed'];
        foreach ($people as $index => $person) {
            $plan = $plans->firstWhere('employee_id', $person->id);
            foreach ($plan->targets as $line) {
                $count = $line->unit === 'sessions' ? [2, 2, 4, 3][$index] : 1;
                $out = PlanningOutput::create(['performance_target_id' => $line->id, 'root_target_id' => $line->root_target_id,
                    'reference' => 'synthetic-'.$line->id, 'details' => 'Sample completed work', 'submission_mode' => 'cumulative',
                    'quantity' => $count, 'submitted_by' => $person->id,
                    'evidence' => ['name' => $line->unit.'-'.$line->id.'.png', 'path' => 'planning-outputs/'.$line->id.'.png']]);
                Storage::disk('local')->put($out->evidence['path'], file_get_contents(public_path('images/logoslsu.png')));
                $out->analysis()->create(['status' => 'completed', 'statement' => "I delivered $count ".$line->unit.'.',
                    'findings' => ['supported' => true, 'satisfies_target' => true, 'reported_quantity_supported' => true,
                        'verified_completed_value' => $count]]);
                $this->actingAs($plan->reviewer)->post(route('planning.output-validate', $out))->assertSessionHasNoErrors()->assertRedirect();
            }
        }

        foreach ($plans->reverse() as $plan) {
            $plan = $plan->fresh();
            $owner = $plan->employee ?? $plan->office->head;
            $name = $plan->employee?->name ?? $plan->office->name;
            $params = ['type' => $plan->level, 'plan' => $plan->id];
            $first = $plan->targets->firstWhere('unit', 'sessions');
            $second = $plan->targets->firstWhere('unit', 'reports');
            $final = route('reports.show', $params + ['mode' => 'final']);
            $rate = route('planning.rate', $first);
            $this->actingAs($owner)->post($rate, $scores + ['approve_target' => 1])->assertForbidden();
            $this->actingAs($plan->reviewer)->post($rate, $scores)->assertSessionHasNoErrors()->assertRedirect();
            if ($plan->level === 'opcr') {
                $this->assertTrue($plan->reviewer->is($planner));
                $this->post($rate, $scores + ['approve_target' => 1])->assertForbidden();
                $this->assertFalse($plan->report->fresh()->isFinished());
            } else {
                $this->actingAs($owner)->get($final)->assertOk()->assertViewHas('forms', []);
                $this->actingAs($plan->reviewer)->post($rate, $scores + ['approve_target' => 1])->assertSessionHasNoErrors()->assertRedirect();
            }
            $this->actingAs($owner);
            if (isset($expected[$name])) {
                $result = $this->get($final)->assertOk()->assertSee('Reviewer confirmed')->assertDontSee('Prepare training reports');
                $partial = $result->viewData('forms')[0];
                $this->assertCount(1, $partial['rows']);
                $this->assertTrue($partial['partial']);
                $this->assertNull($partial['overall']);
                $this->assertStringContainsString('completed '.$expected[$name][1].' sessions', implode(' ', $partial['rows'][0]));
                $this->assertNotEmpty($partial['mov_appendix']);
                $this->assertStringNotContainsString('reports-', json_encode($partial['mov_appendix']));
                $draft = $this->get(route('reports.show', $params + ['mode' => 'draft']))->assertOk()
                    ->assertDontSee('Reviewer confirmed')->assertDontSee('Sample completed work')->viewData('forms')[0];
                $this->assertSame([], $draft['mov_appendix']);
                $this->assertCount(2, $draft['rows']);
                foreach ($draft['rows'] as $row) {
                    $this->assertSame(array_fill(0, 6, ''), array_slice($row, -6));
                }
            }

            $report = [$plan->level, $plan->report_id];
            $this->patch(route('report-workflow.submit', $report))->assertSessionHasNoErrors()->assertRedirect();
            $this->actingAs($plan->reviewer);
            if ($name === 'Sample Employee A') {
                $submitted = $plan->report->fresh()->submitted_at;
                $files = $first->outputs()->sole()->evidence;
                $this->patch(route('report-workflow.return', $report), [
                    'correction_type' => 'wording', 'remarks' => 'Specify the type of training.',
                ])->assertSessionHasNoErrors();
                $this->actingAs($owner)->get(route('planning.show', $plan))->assertOk()->assertSee('Specify the type of training.');
                $this->put(route('report-workflow.wording', $report), [
                    'version' => \App\Services\ReportCorrection::current($plan->report->fresh())['version'],
                    'lines' => ['performance-'.$first->id => ['statement' => 'I conducted two staff training sessions.']],
                    'matches_evidence' => 1,
                ])->assertSessionHasNoErrors();
                $this->patch(route('report-workflow.submit', $report))->assertSessionHasNoErrors();
                $this->assertEquals($submitted, $plan->report->fresh()->submitted_at);
                $this->assertSame($files, $first->outputs()->sole()->evidence);
                $this->actingAs($plan->reviewer)->get(route('planning.show', $plan))->assertOk()->assertSee('I conducted two staff training sessions.');
                $this->post($rate, $scores + ['approve_target' => 1])->assertSessionHasNoErrors();
            }
            if ($plan->level === 'opcr') {
                $this->get(route('planning.show', $plan))->assertOk()->assertSee('Save review and ratings')
                    ->assertDontSee('Approve and rate this target')->assertDontSee(route('report-workflow.approve', $report));
                $this->patch(route('report-workflow.approve', $report))->assertForbidden();
            }
            $this->post(route('planning.rate', $second), $scores)->assertSessionHasNoErrors()->assertRedirect();
            if ($plan->level === 'opcr') {
                $done = $plan->report->fresh();
                $this->assertSame('finalized', $done->status);
                $this->assertNull($done->approved_by);
                $this->assertNull($done->approved_at);
                $this->assertSame(1, $done->statusHistories()->where('to_status', 'finalized')->count());
                $this->post($rate, $scores)->assertStatus(422);
                $this->get(route('reports.finished', $report))->assertOk()->assertSee('Reviewer confirmed')->assertDontSee('Approved By');
            } else {
                $this->patch(route('report-workflow.approve', $report))->assertSessionHasNoErrors()->assertRedirect();
                $this->assertTrue($plan->report->fresh()->isApproved());
            }
            if (! isset($expected[$name])) {
                continue;
            }
            $ready = $this->actingAs($owner)->get($final)->assertOk()->viewData('forms')[0];
            if ($name === 'Sample Employee A') $this->assertStringContainsString('I conducted two staff training sessions.', json_encode($ready['rows']));
            $this->assertCount(2, $ready['rows']);
            $this->assertFalse($ready['partial']);
            $this->assertStringStartsWith('4.00', $ready['overall']);
            foreach (['draft', 'final'] as $mode) {
                foreach (['pdf', 'word', 'excel'] as $format) {
                    $file = $this->get(route('reports.'.$format, $params + ['mode' => $mode]))->assertOk();
                    $bytes = $format === 'excel' ? $file->streamedContent() : $file->getContent();
                    $this->assertNotEmpty($bytes);
                    if ($plan->level === 'opcr' && $format !== 'pdf') {
                        $this->assertStringContainsString('Program Outcomes', $bytes);
                        $this->assertStringContainsString('BREAKTHROUGH GOAL', $bytes);
                        $this->assertStringNotContainsStringIgnoringCase('approved by', $bytes);
                        if ($format === 'word') {
                            $this->assertStringContainsString('Planning Officer', $bytes);
                            $this->assertStringNotContainsString('>PMT', $bytes);
                        }
                    }
                    if ($format === 'excel') {
                        $this->assertSame($mode === 'final', str_contains($bytes, 'Reviewer confirmed'));
                    }
                    if ($format === 'word' && function_exists('imagepng')) {
                        $this->assertSame($mode === 'final', str_contains($bytes, 'word/media/mov-output-'));
                    }
                }
            }
        }

        $this->actingAs($this->admin);
        app(\App\Services\PeriodClose::class)->close($cycle);
        $archived = \App\Models\PeriodPcrArchive::where('type', 'opcr')->where('report_id', $root->report_id)->sole();
        $this->assertNull($archived->approved_by);
        $this->assertSame($planner->id, $archived->reviewer_id);
    }
}
