<?php

namespace Tests\Feature;

use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\OfficeTarget;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TargetWithoutStrategyTest extends TestCase
{
    use RefreshDatabase;

    public static function semesterDeadlines(): array
    {
        return [
            [EvaluationCycle::FIRST_SEMESTER, '2026-06-30', '2026-12-31'],
            [EvaluationCycle::SECOND_SEMESTER, '2026-12-31', '2026-06-30'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('semesterDeadlines')]
    public function test_planner_can_create_and_update_a_target_without_strategic_planning(string $semester, string $deadline, string $outside): void
    {
        $this->seed(RoleSeeder::class);
        $planner = User::factory()->create();
        $planner->assignRole('Planning Officer');
        $office = Office::factory()->activeForCampus()->create();
        $cycle = EvaluationCycle::create(['year' => 2026, 'semester' => $semester, 'status' => EvaluationCycle::STATUS_OPEN]);
        $this->actingAs($planner)->get(route('office-targets.create'))->assertRedirect(route('planning.index').'#target-entry');
        $this->get(route('planning.index'))->assertOk()
            ->assertDontSee('Strategic Alignment')->assertDontSee('Create a goal and objective first');
        $data = [
            'evaluation_cycle_id' => $cycle->id, 'title' => 'Quarterly reports',
            'success_indicator' => 'Four submitted reports', 'target_value' => 4,
            'unit_of_measure' => 'reports', 'weight' => 20, 'deadline' => $deadline,
            'priority' => 'medium', 'office_ids' => [$office->id], 'office_allocations' => [$office->id => 4],
        ];
        $this->post(route('office-targets.store'), [...$data, 'deadline' => $outside])->assertSessionHasErrors('deadline');
        $this->assertDatabaseCount('office_targets', 0);
        $this->post(route('office-targets.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $target = OfficeTarget::sole();
        $this->assertNull($target->strategic_objective_id);
        $this->put(route('office-targets.update', $target), [...$data, 'title' => 'Updated reports'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Updated reports', $target->fresh()->title);
        $this->get(route('office-targets.edit', $target))->assertOk()->assertDontSee('Strategic Alignment');
    }
}
