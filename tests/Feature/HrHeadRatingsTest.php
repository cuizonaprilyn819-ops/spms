<?php

namespace Tests\Feature;

use App\Models\Evaluation;
use App\Models\EvaluationCycle;
use App\Models\Ipcr;
use App\Models\Office;
use App\Models\OfficeTarget;
use App\Models\PerformanceTarget;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HrHeadRatingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_overview_shows_only_final_scores_for_the_selected_period_across_campuses(): void
    {
        $this->withoutVite();
        $this->seed(RoleSeeder::class);
        $person = User::factory()->create(['name' => 'Employee with approved plan'])->assignRole('Employee');
        $pending = User::factory()->create(['name' => 'Employee awaiting review'])->assignRole('Employee');
        $hr = User::factory()->create()->assignRole('HR');
        $head = User::factory()->create()->assignRole('HR Head');
        $office = Office::factory()->create();
        $period = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::FIRST_SEMESTER, 'status' => 'open', 'multi_campus_enabled' => true]);
        $past = EvaluationCycle::create(['year' => 2026, 'semester' => EvaluationCycle::SECOND_SEMESTER, 'status' => 'closed']);
        $report = Ipcr::create(['employee_id' => $person->id, 'prepared_by' => $person->id,
            'title' => 'Approved personal plan', 'status' => 'approved', 'approved_at' => now()]);
        $plan = $report->commitmentPlan()->create(['evaluation_cycle_id' => $period->id, 'office_id' => $office->id,
            'employee_id' => $person->id, 'prepared_by' => $person->id, 'reviewer_id' => $head->id,
            'level' => 'ipcr', 'state' => 'approved', 'revision' => 1]);
        $target = PerformanceTarget::factoryLike()->create(['targetable' => $report]);
        $target->update(['commitment_plan_id' => $plan->id, 'plan_revision' => 1, 'weight' => 100]);
        Evaluation::create(['employee_id' => $person->id, 'performance_target_id' => $target->id, 'rated_by' => $head->id,
            'rating' => 4.83, 'computed_rating' => 4.83, 'adjectival_rating' => 'Outstanding']);
        foreach ([$hr, $head] as $viewer) {
            $this->actingAs($viewer)->get(route('dashboard'))->assertOk()->assertSee('Employee overall ratings')
                ->assertSee($person->name)->assertSee('4.83')->assertSee('Outstanding')->assertSee($pending->name)->assertSee('Pending');
            $this->get(route('ratings.index'))->assertOk()->assertSee('4.83');
            $this->get(route('dashboard', ['rating_period' => $past->id]))->assertOk()->assertDontSee('4.83');
        }
        $report->update(['status' => 'returned']);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('4.83');
        $this->actingAs($pending)->get(route('dashboard'))->assertOk()->assertDontSee('Employee overall ratings');
    }

    public function test_hr_head_sees_employee_and_supervisor_ratings_across_offices(): void
    {
        $this->seed(RoleSeeder::class);
        $hrHead = User::factory()->create();
        $hrHead->assignRole('HR Head');
        $employee = User::factory()->create(['name' => 'Rated Employee', 'office_id' => Office::factory()->create()->id]);
        $employee->assignRole('Employee');
        $supervisor = User::factory()->create(['name' => 'Rated Supervisor', 'office_id' => Office::factory()->create()->id]);
        $supervisor->assignRole('Supervisor');

        $target = PerformanceTarget::factoryLike()->create();
        Evaluation::create([
            'employee_id' => $employee->id,
            'performance_target_id' => $target->id,
            'quality_rating' => 5,
            'efficiency_rating' => 4,
            'timeliness_rating' => 3,
            'rating' => 4,
            'computed_rating' => Evaluation::computeRating(4, (float) $target->weight),
            'adjectival_rating' => 'Very Satisfactory',
            'rated_by' => $supervisor->id,
        ]);

        $supervisorIpcr = Ipcr::create([
            'employee_id' => $supervisor->id,
            'prepared_by' => $supervisor->id,
            'approved_by' => $hrHead->id,
            'approved_at' => now(),
            'status' => Ipcr::STATUS_APPROVED,
            'title' => 'Supervisor Rated IPCR',
            'quality_rating' => 5,
            'efficiency_rating' => 5,
            'timeliness_rating' => 4,
            'average_rating' => 4.67,
        ]);
        $unratedIpcr = Ipcr::create([
            'employee_id' => $employee->id,
            'prepared_by' => $employee->id,
            'approved_by' => $hrHead->id,
            'approved_at' => now(),
            'status' => Ipcr::STATUS_APPROVED,
            'title' => 'Approved Without Scores',
        ]);

        $this->actingAs($hrHead)->get(route('ratings.index'))
            ->assertOk()
            ->assertSee('Rated Employee')
            ->assertSee('Rated Supervisor')
            ->assertSee('Supervisor Rated IPCR')
            ->assertSee('Approved Without Scores')
            ->assertSee('Not rated')
            ->assertSee('1 approved without scores')
            ->assertSee('4.67')
            ->assertSee(route('evaluations.show', Evaluation::firstOrFail()))
            ->assertSee(route('ipcrs.show', $supervisorIpcr))
            ->assertSee(route('ipcrs.show', $unratedIpcr));

        $this->get(route('ratings.index', ['role' => 'Supervisor']))
            ->assertOk()
            ->assertDontSee('Rated Employee')
            ->assertDontSee('Approved Without Scores')
            ->assertSee('Rated Supervisor');

        $this->get(route('ratings.index', ['role' => 'Employee']))
            ->assertOk()
            ->assertSee('Rated Employee')
            ->assertSee('Approved Without Scores')
            ->assertDontSee('Supervisor Rated IPCR');

        $this->get(route('ratings.index', ['role' => 'Employee']))
            ->assertSee(route('ratings.pdf', ['role' => 'Employee']));

        $pdf = $this->get(route('ratings.pdf', ['role' => 'Employee']));
        $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_hr_can_export_employee_ratings_as_pdf(): void
    {
        $this->seed(RoleSeeder::class);
        $hr = User::factory()->create();
        $hr->assignRole('HR');
        $employee = User::factory()->create();
        $employee->assignRole('Employee');
        Ipcr::create([
            'employee_id' => $employee->id,
            'prepared_by' => $employee->id,
            'approved_by' => $hr->id,
            'approved_at' => now(),
            'status' => Ipcr::STATUS_APPROVED,
            'title' => 'Employee rated IPCR',
            'quality_rating' => 5,
            'efficiency_rating' => 4,
            'timeliness_rating' => 3,
            'average_rating' => 4,
        ]);

        $this->actingAs($hr)->get(route('ratings.index', ['role' => 'Employee']))
            ->assertOk()->assertSee('Employee rated IPCR')->assertSee(route('ratings.pdf', ['role' => 'Employee']));

        $pdf = $this->get(route('ratings.pdf', ['role' => 'Employee']));
        $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
        $pdf->assertHeader('content-disposition', 'attachment; filename=employee-ratings-'.now()->format('Y-m-d').'.pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_other_roles_cannot_open_hr_head_ratings(): void
    {
        $this->seed(RoleSeeder::class);
        $employee = User::factory()->create();
        $employee->assignRole('Employee');
        $this->actingAs($employee)->get(route('ratings.index'))->assertForbidden();
        $this->get(route('ratings.pdf'))->assertForbidden();
    }

    public function test_excess_weight_uses_the_full_approved_total_without_inflating_the_score(): void
    {
        $this->withoutVite();
        $this->seed(RoleSeeder::class);
        $hr = User::factory()->create()->assignRole('HR');
        $employee = User::factory()->create()->assignRole('Employee');
        $cycle = EvaluationCycle::create(['year' => 2026, 'semester' => EvaluationCycle::SECOND_SEMESTER, 'status' => 'open']);
        foreach ([[100, 4.33], [0.74, 4.67]] as [$weight, $score]) {
            $target = OfficeTarget::create([
                'title' => 'Approved work', 'success_indicator' => 'Recorded output', 'evaluation_cycle_id' => $cycle->id,
                'target_value' => 1, 'unit_of_measure' => 'item', 'weight' => $weight, 'deadline' => '2026-12-30',
                'priority' => 'medium', 'created_by' => $hr->id,
            ]);
            Ipcr::create(['title' => 'Personal work', 'employee_id' => $employee->id, 'prepared_by' => $employee->id,
                'status' => Ipcr::STATUS_APPROVED, 'approved_by' => $hr->id, 'approved_at' => now(),
                'office_target_id' => $target->id, 'average_rating' => $score]);
        }
        $this->actingAs($hr)->get(route('dashboard'))->assertOk()->assertSee('4.33')->assertSee('Very Satisfactory');
        $this->get(route('ratings.index'))->assertOk()->assertSee('Weighted overall')->assertDontSee('Overall pending');
        $target->update(['weight' => 50]);
        $this->get(route('dashboard'))->assertOk()->assertSee('4.44');
        Ipcr::where('employee_id', $employee->id)->update(['average_rating' => 5]);
        $this->get(route('dashboard'))->assertOk()->assertSee('5.00')->assertSee('Outstanding');
    }

    public function test_hr_head_explains_weighted_ipcr_ratings_for_office_heads(): void
    {
        $this->seed(RoleSeeder::class);
        $hrHead = User::factory()->create()->assignRole('HR Head');
        $unit = User::factory()->create(['name' => 'Unit Head Sample'])->assignRole('Unit Head');
        $division = User::factory()->create(['name' => 'Division Head Sample'])->assignRole('Division Head');
        $cycle = EvaluationCycle::create(['year' => 2026, 'semester' => EvaluationCycle::SECOND_SEMESTER, 'status' => 'open']);
        $ipcrs = collect([60 => 4, 40 => 5])->map(function ($score, $weight) use ($hrHead, $unit, $cycle) {
            $target = OfficeTarget::create([
                'title' => 'Sample target', 'success_indicator' => 'Sample indicator', 'evaluation_cycle_id' => $cycle->id,
                'target_value' => 1, 'unit_of_measure' => 'item', 'weight' => $weight, 'deadline' => '2026-12-30',
                'priority' => 'medium', 'created_by' => $hrHead->id,
            ]);

            return Ipcr::create([
                'title' => 'Unit head rated IPCR', 'employee_id' => $unit->id, 'prepared_by' => $unit->id,
                'status' => Ipcr::STATUS_APPROVED, 'approved_by' => $hrHead->id, 'approved_at' => now(),
                'office_target_id' => $target->id, 'average_rating' => $score, 'rating_remarks' => 'Reviewer observation.',
            ]);
        })->values();
        $director = User::factory()->create()->assignRole('Campus Director');
        $ipcrs[1]->update(['average_rating' => null, 'rating_remarks' => null]);
        Evaluation::create([
            'ipcr_id' => $ipcrs[1]->id, 'employee_id' => $unit->id, 'rated_by' => $director->id,
            'quality_rating' => 5, 'efficiency_rating' => 5, 'timeliness_rating' => 5,
            'rating' => 5, 'computed_rating' => 2, 'adjectival_rating' => 'Outstanding',
            'remarks' => 'Campus reviewer observation.',
        ]);
        $divisionIpcr = Ipcr::create([
            'title' => 'Division head rated IPCR', 'employee_id' => $division->id, 'prepared_by' => $division->id,
            'status' => Ipcr::STATUS_APPROVED, 'approved_by' => $hrHead->id, 'approved_at' => now(), 'average_rating' => 4.67,
        ]);
        $text = 'The weighted overall rating is 4.40. The two approved target scores contributed 2.40 and 2.00.';
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test']);
        Http::fake(['api.openai.com/*' => Http::response(['status' => 'completed', 'output' => [
            ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['explanation' => $text])]]],
        ]])]);

        $route = route('ratings.explain', $ipcrs[0]);
        $this->actingAs($unit)->post($route)->assertForbidden();
        $this->actingAs($hrHead)->get(route('ratings.index'))->assertOk()
            ->assertSee('4.40')->assertSee('Weighted overall')->assertSee('Division Head Sample')->assertSee('4.67');
        $this->get(route('dashboard'))->assertOk()->assertSee('4.40')->assertSee('Very Satisfactory');
        $this->from(route('ratings.index'))->post($route)->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => str_contains($request->body(), '4.4')
            && ! str_contains($request->body(), 'Unit Head Sample') && ! str_contains($request->body(), 'Reviewer observation'));
        $this->get(route('ratings.index', ['role' => 'Unit Head']))->assertOk()->assertSee($text)
            ->assertSee('Reviewer observation.')->assertSee('Campus reviewer observation.')->assertDontSee('Division Head Sample');
        $this->assertEquals(4, $ipcrs[0]->fresh()->average_rating);
        $this->assertEquals(4.67, $divisionIpcr->fresh()->average_rating);
        $ipcrs[1]->update(['status' => Ipcr::STATUS_RETURNED]);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('4.40')->assertSee('Pending');
        $this->get(route('ratings.index', ['role' => 'Unit Head']))->assertOk()->assertDontSee($text)
            ->assertSee('Target score');
    }
}
