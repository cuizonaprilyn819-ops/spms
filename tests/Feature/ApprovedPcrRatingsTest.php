<?php

namespace Tests\Feature;

use App\Models\{Dpcr, Evaluation, Ipcr, Office, Opcr, PerformanceTarget, Upcr, User};
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApprovedPcrRatingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Administrator');
        $this->employee = User::factory()->create(['office_id' => Office::factory()->create()->id])->assignRole('Employee');
        $this->actingAs($this->admin);
    }

    public function test_only_administrator_sees_the_cross_office_list_and_zero_is_a_score(): void
    {
        $unit = Upcr::factoryLike()->create();
        $report = Ipcr::factoryLike()->create(['upcr' => $unit, 'employee' => $this->employee, 'status' => 'approved']);
        $this->get(route('reports.index'))->assertOk()->assertSee('No approved and rated PCRs yet.')
            ->assertDontSee('No IPCR forms yet.');
        $report->update(['average_rating' => 0]);
        foreach (['draft', 'submitted', 'returned', 'resubmitted'] as $status) {
            $other = Ipcr::factoryLike()->create(['upcr' => $unit, 'status' => $status]);
            $other->update(['average_rating' => 5]);
        }

        $response = $this->get(route('reports.index'))->assertOk()->assertSee('Approved and rated PCRs')
            ->assertSee($this->employee->name)->assertSee($this->employee->office->name)
            ->assertSee('0.00')->assertSee('Poor')->assertSee(route('reports.finished', ['ipcr', $report->id]), false);
        $this->assertSame(1, $response->viewData('ratedReports')->total());
        $this->get(route('reports.finished', ['ipcr', $report->id]))->assertOk()->assertSee('0.00 · Poor');
        $report->update(['status' => 'returned']);
        $this->get(route('reports.index'))->assertSee('No approved and rated PCRs yet.');
        $this->actingAs($this->employee)->get(route('reports.index'))->assertOk()
            ->assertDontSee('Approved and rated PCRs')->assertSee('My report forms');
    }

    public function test_all_levels_use_their_own_ratings_and_incomplete_and_stale_reviews_are_excluded(): void
    {
        $campus = Opcr::factoryLike()->create(['status' => 'approved']);
        $division = Dpcr::factoryLike()->create(['status' => 'approved', 'opcr' => $campus]);
        $unit = Upcr::factoryLike()->create(['status' => 'approved', 'dpcr' => $division]);
        $report = Ipcr::factoryLike()->create(['status' => 'approved', 'employee' => $this->employee, 'upcr' => $unit]);
        $this->rate(PerformanceTarget::factoryLike()->create(['targetable' => $campus, 'weight' => 100]), 4.5);
        $division->forceFill(['target_context' => json_encode(['organizational_review' => [
            'ratings' => [42 => ['average' => 3.25]],
        ]])])->save();
        $unit->forceFill(['target_context' => json_encode(['organizational_review' => ['ratings' => []]])])->save();
        $this->rate(PerformanceTarget::factoryLike()->create(['targetable' => $unit, 'weight' => 60]), 4);
        $unrated = PerformanceTarget::factoryLike()->create(['targetable' => $unit, 'weight' => 60]);

        $plan = $report->commitmentPlan()->create(['evaluation_cycle_id' => $campus->evaluation_cycle_id,
            'office_id' => $this->employee->office_id, 'employee_id' => $this->employee->id,
            'prepared_by' => $this->employee->id, 'reviewer_id' => $this->admin->id,
            'level' => 'ipcr', 'state' => 'approved', 'revision' => 2]);
        foreach ([1, 2] as $revision) {
            $target = PerformanceTarget::factoryLike()->create(['targetable' => $report, 'weight' => 100]);
            $target->update(['commitment_plan_id' => $plan->id, 'plan_revision' => $revision]);
            if ($revision === 1) $this->rate($target, 2);
        }
        $page = $this->get(route('reports.index'))->assertOk()->viewData('ratedReports');
        $this->assertSame(2, $page->total());
        $this->rate($unrated, 5);
        $this->rate($target, 4.75);
        $page = $this->get(route('reports.index'))->assertOk()->viewData('ratedReports');
        $this->assertSame(4, $page->total());
        $scores = $page->getCollection()->pluck('rating.value', 'type');
        $this->assertSame('4.50', $scores['opcr']);
        $this->assertSame('3.25', $scores['dpcr']);
        $this->assertSame('4.50', $scores['upcr']);
        $this->assertSame('4.75', $scores['ipcr']);
    }

    public function test_linked_evaluations_match_the_employee_and_reports_are_paginated(): void
    {
        $unit = Upcr::factoryLike()->create();
        for ($i = 0; $i < 12; $i++) {
            $ipcr = Ipcr::factoryLike()->create(['upcr' => $unit, 'status' => 'approved']);
            Evaluation::create(['employee_id' => $i === 0 ? $this->admin->id : $ipcr->employee_id,
                'ipcr_id' => $ipcr->id, 'rated_by' => $this->admin->id, 'rating' => 4.2,
                'computed_rating' => 4.2, 'adjectival_rating' => 'Very Satisfactory']);
        }
        $page = $this->get(route('reports.index'))->assertOk()->assertSee('4.20')
            ->assertSee('rated_page=2#current-report-forms', false)->viewData('ratedReports');
        $this->assertSame(11, $page->total());
        $this->assertCount(10, $page);
        $next = $this->get(route('reports.index', ['rated_page' => 2]))->assertOk()->viewData('ratedReports');
        $this->assertCount(1, $next);
        $this->assertNotContains($next->first()['id'], $page->pluck('id')->all());
    }

    private function rate(PerformanceTarget $target, float $value): void
    {
        Evaluation::create(['employee_id' => $this->employee->id, 'performance_target_id' => $target->id,
            'rated_by' => $this->admin->id, 'rating' => $value,
            'computed_rating' => Evaluation::computeRating($value, $target->weight),
            'adjectival_rating' => Evaluation::adjectivalRating($value)]);
    }
}
