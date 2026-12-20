<?php
namespace Tests\Feature;

use App\Models\{User, Office};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeReportAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_has_only_ipcr_report_access(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $employee = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $employee->assignRole('Employee');
        $this->actingAs($employee)->get(route('dashboard'))->assertOk()
            ->assertSee('My Reports')
            ->assertDontSee('href="'.route('ipcrs.index').'"', false)
            ->assertDontSee('href="'.route('upcrs.index').'"', false);
        foreach (['opcrs', 'dpcrs', 'upcrs'] as $resource) {
            $this->get(route($resource.'.index'))->assertForbidden();
            $this->get(route($resource.'.create'))->assertForbidden();
            $this->post(route($resource.'.store'), [])->assertForbidden();
        }
        $this->get(route('ipcrs.create'))->assertOk();
        $this->get(route('reports.index'))->assertOk()
            ->assertSee('Prepare IPCR')->assertDontSee('Prepare OPCR')
            ->assertSee('Generate IPCR')->assertDontSee('Generate OPCR')
            ->assertDontSee('Generate DPCR')->assertDontSee('Generate UPCR');
        foreach (['reports.show', 'reports.pdf', 'reports.excel'] as $route) {
            $this->get(route($route, 'upcr'))->assertForbidden();
        }
        $upcr = \App\Models\Upcr::factoryLike()->create();
        \App\Models\Ipcr::factoryLike()->create(['upcr' => $upcr, 'employee' => $employee, 'title' => 'My personal commitment']);
        \App\Models\Ipcr::factoryLike()->create(['upcr' => $upcr, 'title' => 'Another employee private commitment']);
        $this->get(route('reports.index'))->assertOk()
            ->assertSee('My personal commitment')
            ->assertDontSee('Another employee private commitment');
        $this->get(route('reports.show', 'ipcr'))->assertOk()
            ->assertSee('My personal commitment')->assertDontSee('Another employee private commitment');
    }

    public function test_admin_can_open_all_four_report_choices_from_the_current_reports_tab(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('Administrator');
        $response = $this->actingAs($admin)->get(route('reports.index'))->assertOk()
            ->assertSee('id="current-report-forms"', false)
            ->assertSee('id="generate-heading"', false);
        foreach (['opcr', 'dpcr', 'upcr', 'ipcr'] as $type) {
            $response->assertSee('Generate '.strtoupper($type))
                ->assertSee('href="'.route('reports.show', $type).'"', false);
        }
    }

    public function test_my_reports_shows_the_forms_users_prepare_for_their_roles(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $office = Office::factory()->create(['planning_level' => 'division']);

        foreach ([
            'Employee' => ['IPCR'],
            'Unit Head' => ['UPCR', 'IPCR'],
            'Division Head' => ['DPCR', 'IPCR'],
            'HR' => ['UPCR', 'IPCR'],
            'Campus Director' => ['OPCR', 'IPCR'],
            'HR Head' => ['UPCR', 'IPCR'],
            'Supervisor' => ['UPCR', 'IPCR'],
            'Planning Officer' => ['UPCR', 'IPCR'],
        ] as $role => $types) {
            $user = User::factory()->create(['office_id' => $office->id]);
            $user->assignRole($role);
            $response = $this->actingAs($user)->get(route('reports.index'))->assertOk()
                ->assertSee('My report forms');

            foreach (['OPCR', 'DPCR', 'UPCR', 'IPCR'] as $type) {
                if (in_array($type, $types, true)) {
                    $response->assertSee('Prepare '.$type)->assertSee('Generate '.$type)
                        ->assertSee('Draft '.$type)->assertSee('Final '.$type);
                    foreach (['draft', 'final'] as $mode) {
                        $this->get(route('reports.show', ['type' => strtolower($type), 'mode' => $mode]))
                            ->assertOk()->assertViewHas('mode', $mode);
                    }
                } else {
                    $response->assertDontSee('Prepare '.$type)->assertDontSee('Generate '.$type)
                        ->assertDontSee('Draft '.$type)->assertDontSee('Final '.$type);
                    $this->get(route('reports.show', strtolower($type)))->assertForbidden();
                    foreach (['draft', 'final'] as $mode) {
                        $this->get(route('reports.show', ['type' => strtolower($type), 'mode' => $mode]))
                            ->assertForbidden();
                    }
                }
            }

            $navigation = $this->get(route('dashboard'))->assertOk();
            foreach (['opcrs', 'dpcrs', 'upcrs', 'ipcrs'] as $resource) {
                $navigation->assertDontSee('href="'.route($resource.'.index').'"', false);
            }
        }
    }

    public function test_forbidden_generation_stops_before_export_or_audit_even_with_a_plan_or_api_url(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $user = User::factory()->create(['office_id' => Office::factory()->create(['planning_level' => 'division'])->id])
            ->assignRole('HR Head');
        $this->actingAs($user);
        foreach (['opcr', 'dpcr'] as $type) {
            foreach (['show', 'word', 'pdf', 'excel'] as $action) {
                $this->get(route('reports.'.$action, $type))->assertForbidden();
                foreach (['draft', 'final'] as $mode) {
                    $params = compact('type', 'mode') + ['plan' => 123];
                    $this->get(route('reports.'.$action, $params))->assertForbidden();
                    $this->getJson(route('api.reports.'.$action, $params))->assertForbidden();
                }
            }
        }
        $this->assertDatabaseCount('report_generations', 0);
    }

    public function test_generation_follows_the_selected_appointment_without_combining_roles(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $primary = Office::factory()->activeForCampus()->create(['planning_level' => 'division']);
        $unit = Office::factory()->activeForCampus()->create(['planning_level' => 'unit']);
        $user = User::factory()->create(['office_id' => $primary->id])->assignRole('Division Head');
        $role = \Spatie\Permission\Models\Role::findByName('Unit Head');
        $user->secondaryOfficeAppointment()->create(['office_id' => $unit->id, 'role_id' => $role->id]);
        $this->actingAs($user)->get('/reports')->assertSee('Draft DPCR')->assertDontSee('Final UPCR');
        $this->post(route('office-appointment.update'), ['secondary' => '1'])->assertRedirect();
        $this->get('/reports')->assertSee('Draft UPCR')->assertSee('Final IPCR')->assertDontSee('Draft DPCR');
        $this->get('/reports/dpcr?mode=final')->assertForbidden();
        $this->getJson('/api/reports/upcr?mode=draft')->assertOk();
        $this->post(route('office-appointment.update'), ['secondary' => '0'])->assertRedirect();
        $this->get('/reports/upcr?mode=draft')->assertForbidden();
        $this->get('/reports/dpcr?mode=final')->assertOk();
    }

    public function test_hr_office_at_the_division_tier_uses_its_existing_commitment_for_upcr_only(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $cycle = \App\Models\EvaluationCycle::create(['year' => 2027,
            'semester' => \App\Models\EvaluationCycle::FIRST_SEMESTER, 'status' => 'open', 'planning_enabled' => true]);
        $office = Office::factory()->activeForCampus()->create(['planning_level' => 'division', 'name' => 'Personnel Office']);
        $hr = User::factory()->create(['office_id' => $office->id])->assignRole('HR Head');
        $office->update(['head_id' => $hr->id]);
        $planner = User::factory()->create()->assignRole('Planning Officer');
        $director = User::factory()->create()->assignRole('Campus Director');
        $opcr = \App\Models\Opcr::factoryLike()->create(['evaluation_cycle' => $cycle]);
        $source = \App\Models\Dpcr::factoryLike()->create(['opcr' => $opcr, 'employee' => $hr,
            'prepared_by_user' => $planner, 'title' => 'Original division commitment']);
        $source->update(['office_id' => $office->id]);
        $plan = $source->commitmentPlan()->create(['office_id' => $office->id, 'level' => 'dpcr',
            'prepared_by' => $planner->id, 'reviewer_id' => $director->id, 'state' => 'approved',
            'evaluation_cycle_id' => $cycle->id, 'revision' => 1]);
        $line = \App\Models\PerformanceTarget::factoryLike()->create(['targetable' => $source,
            'target' => 'Conduct orientations', 'success_indicator' => 'Conduct 3 orientations.', 'weight' => 100]);
        $line->update(['root_target_id' => $line->id, 'plan_revision' => 1, 'commitment_plan_id' => $plan->id,
            'measurement' => 'count', 'quantity' => 3, 'unit' => 'orientations']);

        $this->actingAs($hr)->get('/reports')->assertOk()->assertSee('Draft UPCR')->assertSee('Open office plan')
            ->assertDontSee('Generate DPCR')->assertDontSee('No UPCR forms yet.');
        $this->get(route('planning.show', $plan))->assertOk()->assertSee('Generate UPCR draft')->assertDontSee('Generate DPCR draft');
        $params = ['type' => 'upcr', 'plan' => $plan->id];
        $draft = $this->get(route('reports.show', $params + ['mode' => 'draft']))->assertOk()
            ->assertSee('Personnel Office')->assertDontSee('Original division commitment');
        $this->assertCount(10, $draft->viewData('forms')[0]['rows'][0]);
        $this->assertSame(['dpcr:'.$source->id], \App\Models\ReportGeneration::latest('id')->first()->record_ids);
        $this->get(route('reports.show', $params + ['mode' => 'final']))->assertOk()->assertViewHas('forms', []);
        $this->get(route('reports.pdf', $params + ['mode' => 'draft']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/reports/dpcr?mode=draft')->assertForbidden();
        $this->assertFalse(app(\App\Services\PcrCompliance::class)->missing('upcr', $hr, $cycle));
        $source->update(['status' => 'approved']);
        \App\Models\Evaluation::create(['employee_id' => $hr->id, 'performance_target_id' => $line->id,
            'quality_rating' => 4, 'efficiency_rating' => 4, 'timeliness_rating' => 4,
            'rating' => 4, 'computed_rating' => 4, 'adjectival_rating' => 'Very Satisfactory', 'rated_by' => $director->id]);
        $final = $this->get('/reports/upcr?mode=final')->assertOk()->viewData('forms');
        $this->assertCount(1, $final);
        $this->assertCount(10, $final[0]['rows'][0]);
        $this->get(route('reports.word', $params + ['mode' => 'final']))->assertOk();
        $this->get(route('reports.excel', $params + ['mode' => 'final']))->assertOk();
        $this->actingAs($planner)->get(route('reports.show', $params + ['mode' => 'draft']))->assertNotFound();
        $this->assertSame('dpcr', $plan->fresh()->level);
        $this->assertSame('Original division commitment', $source->fresh()->title);
        $this->assertDatabaseCount('upcrs', 0);
    }
}
