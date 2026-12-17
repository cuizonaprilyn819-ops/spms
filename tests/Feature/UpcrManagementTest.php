<?php

namespace Tests\Feature;

use App\Models\Dpcr;
use App\Models\Office;
use App\Models\Opcr;
use App\Models\Upcr;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpcrManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_unit_heads_can_create_upcrs_linked_to_dpcrs(): void
    {
        $this->seed(RoleSeeder::class);

        $office = Office::factory()->create();
        $user = User::factory()->create(['office_id' => $office->id]);
        $user->assignRole('Supervisor');
        $office->update(['head_id' => $user->id]);
        $staff = User::factory()->create(['office_id' => $office->id, 'name' => 'Staff contributor'])->assignRole('Employee');
        $opcr = Opcr::factoryLike()->create(['office' => $office, 'status' => Opcr::STATUS_APPROVED]);
        $dpcr = Dpcr::factoryLike()->create(['opcr' => $opcr, 'employee' => $user]);

        $this->actingAs($user)->get(route('upcrs.create'))->assertOk()
            ->assertSee('Responsible Office Head')->assertSee($user->name)
            ->assertSee('Linked DPCR')->assertDontSee('Linked OPCR')
            ->assertSee(Upcr::FORM_TITLE)->assertDontSee($staff->name)
            ->assertDontSee('name="employee_id"', false)->assertDontSee('name="title"', false);

        $response = $this
            ->actingAs($user)
            ->post(route('upcrs.store'), [
                'dpcr_id' => $dpcr->id,
                'employee_id' => $staff->id,
                'title' => '2025 UPCR',
                'success_indicators' => 'Unit outputs completed.',
                'targets' => 'Complete assigned unit targets.',
            ]);

        $upcr = Upcr::firstOrFail();

        $response->assertRedirect(route('upcrs.show', $upcr));

        $this->assertDatabaseHas('upcrs', [
            'dpcr_id' => $dpcr->id,
            'employee_id' => $user->id,
            'prepared_by' => $user->id,
            'title' => Upcr::FORM_TITLE,
        ]);

        $this->get(route('report-workflow.edit', ['upcr', $upcr]))->assertOk()->assertDontSee('name="title"', false);
        $this->put(route('report-workflow.update', ['upcr', $upcr]), ['title' => 'Renamed UPCR', 'success_indicators' => 'Updated unit indicator'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(Upcr::FORM_TITLE, $upcr->fresh()->title);
        $this->assertSame('Updated unit indicator', $upcr->fresh()->success_indicators);
    }

    public function test_users_can_view_upcrs(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $user->assignRole('Supervisor');
        $upcr = Upcr::factoryLike()->create(['employee' => $user]);

        $response = $this
            ->actingAs($user)
            ->get(route('upcrs.show', $upcr));

        $response->assertOk();
        $response->assertSee($upcr->title);
    }

    public function test_direct_child_unit_can_link_upcr_to_its_campus_opcr_and_prepare_ipcr(): void
    {
        $this->seed(RoleSeeder::class);
        $campus = Office::factory()->activeForCampus()->create(['planning_level' => 'office']);
        $unit = Office::factory()->activeForCampus()->create(['parent_office_id' => $campus->id, 'planning_level' => 'unit']);
        $director = User::factory()->create(['office_id' => $campus->id])->assignRole('Campus Director');
        $head = User::factory()->create(['office_id' => $unit->id])->assignRole('Unit Head');
        $staff = User::factory()->create(['office_id' => $unit->id])->assignRole('Employee');
        $unit->update(['head_id' => $head->id]);
        $opcr = Opcr::factoryLike()->create(['office' => $campus, 'status' => Opcr::STATUS_APPROVED, 'title' => 'Campus OPCR for CISA']);
        $outsider = Opcr::factoryLike()->create(['evaluation_cycle' => $opcr->evaluationCycle, 'status' => Opcr::STATUS_APPROVED, 'title' => 'Unrelated OPCR']);
        $this->actingAs($head)->get(route('upcrs.create'))->assertOk()->assertSee('Linked OPCR')
            ->assertSee($opcr->title)->assertDontSee($outsider->title)->assertDontSee('Linked DPCR');
        $this->post(route('upcrs.store'), ['opcr_id' => $outsider->id])->assertForbidden();
        $this->post(route('upcrs.store'), ['opcr_id' => $opcr->id])->assertSessionHasNoErrors()->assertRedirect();
        $upcr = Upcr::sole();
        $this->assertSame($opcr->id, $upcr->opcr_id);
        $this->assertNull($upcr->dpcr_id);
        $this->assertSame($opcr->evaluation_cycle_id, app(\App\Services\PcrCompliance::class)->cycle($upcr)->id);
        $this->get(route('upcrs.show', $upcr))->assertOk()->assertSee('Linked OPCR')->assertSee($opcr->title);

        $upcr->update(['status' => 'submitted']);
        $this->actingAs($director)->patch(route('report-workflow.approve', ['upcr', $upcr]))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($upcr->fresh()->isApproved());
        $this->actingAs($staff)->get(route('ipcrs.create'))->assertOk()->assertSee(Upcr::FORM_TITLE);
        $this->post(route('ipcrs.store'), ['upcr_id' => $upcr->id, 'title' => 'Staff IPCR'])->assertSessionHasNoErrors()->assertRedirect();
        $ipcr = \App\Models\Ipcr::sole();
        $this->assertSame($opcr->evaluation_cycle_id, app(\App\Services\PcrCompliance::class)->cycle($ipcr)->id);
        $this->get(route('reports.pdf', 'ipcr'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($head)->get(route('reports.finished.word', ['upcr', $upcr]))->assertOk();
    }

    public function test_secondary_unit_appointment_saves_and_routes_report_by_its_own_office(): void
    {
        $this->seed(RoleSeeder::class);
        $campus = Office::factory()->activeForCampus()->create(['planning_level' => 'office']);
        $division = Office::factory()->activeForCampus()->create(['parent_office_id' => $campus->id, 'planning_level' => 'division']);
        $unit = Office::factory()->activeForCampus()->create(['parent_office_id' => $campus->id, 'planning_level' => 'unit']);
        $director = User::factory()->create(['office_id' => $campus->id])->assignRole('Campus Director');
        $person = User::factory()->create(['office_id' => $division->id])->assignRole('Division Head');
        $admin = User::factory()->create()->assignRole('Administrator');
        $this->actingAs($admin)->patch(route('employees.update', $person), [
            'name' => $person->name, 'email' => $person->email, 'office_id' => $division->id,
            'role' => 'Division Head', 'secondary_office_id' => $unit->id, 'secondary_role' => 'Unit Head',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $unit->update(['head_id' => $person->id]);
        $opcr = Opcr::factoryLike()->create(['office' => $campus, 'status' => Opcr::STATUS_APPROVED]);

        $this->actingAs($person->fresh())->get(route('upcrs.create'))->assertForbidden();
        $this->post(route('office-appointment.update'), ['secondary' => '1'])->assertRedirect();
        $this->get(route('upcrs.create'))->assertOk()->assertSee($unit->name);
        $this->post(route('upcrs.store'), ['opcr_id' => $opcr->id])->assertSessionHasNoErrors()->assertRedirect();
        $report = Upcr::sole();
        $this->assertSame($unit->id, $report->office_id);
        $this->assertSame($division->id, $person->fresh()->office_id);
        $this->post(route('office-appointment.update'), ['secondary' => '0'])->assertRedirect();
        $this->get(route('upcrs.create'))->assertForbidden();

        $report->update(['status' => 'submitted']);
        $this->actingAs($director)->patch(route('report-workflow.approve', ['upcr', $report]))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($report->fresh()->isApproved());

        $staff = User::factory()->create(['office_id' => $unit->id])->assignRole('Employee');
        $this->actingAs($staff)->post(route('ipcrs.store'), ['upcr_id' => $report->id, 'title' => 'Unit staff IPCR'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $ipcr = \App\Models\Ipcr::sole();
        $this->assertSame($unit->id, $ipcr->office_id);
        $ipcr->update(['status' => 'submitted']);

        $this->actingAs($person->fresh())->patch(route('report-workflow.approve', ['ipcr', $ipcr]))->assertForbidden();
        $this->post(route('office-appointment.update'), ['secondary' => '1'])->assertRedirect();
        $this->patch(route('report-workflow.approve', ['ipcr', $ipcr]), [
            'quality_rating' => 4, 'efficiency_rating' => 4, 'timeliness_rating' => 4,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($ipcr->fresh()->isApproved());
    }

    public function test_upcr_automatically_summarizes_only_the_units_assigned_targets(): void
    {
        $this->seed(RoleSeeder::class);
        $office = Office::factory()->activeForCampus()->create(['name' => 'CISA Unit']);
        $other = Office::factory()->activeForCampus()->create();
        $head = User::factory()->create(['office_id' => $office->id])->assignRole('Unit Head');
        $office->update(['head_id' => $head->id]);
        $opcr = Opcr::factoryLike()->create(['office' => $office, 'status' => Opcr::STATUS_APPROVED]);
        $dpcr = Dpcr::factoryLike()->create(['opcr' => $opcr, 'employee' => $head, 'status' => Dpcr::STATUS_APPROVED]);
        $attributes = ['title' => 'Maintain campus systems', 'success_indicator' => 'Complete preventive maintenance',
            'target_value' => 10, 'unit_of_measure' => 'systems', 'weight' => 10, 'deadline' => '2026-06-30',
            'priority' => 'medium', 'created_by' => $head->id, 'evaluation_cycle_id' => $opcr->evaluation_cycle_id];
        $target = \App\Models\OfficeTarget::create($attributes);
        $target->offices()->attach([$office->id => ['allocated_target_value' => 4], $other->id => ['allocated_target_value' => 6]]);
        \App\Models\OfficeTarget::create([...$attributes, 'title' => 'Another office target'])->offices()
            ->attach($other->id, ['allocated_target_value' => 10]);

        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test']);
        \Illuminate\Support\Facades\Http::fake(['api.openai.com/*' => \Illuminate\Support\Facades\Http::response([
            'status' => 'completed', 'output' => [['type' => 'message', 'content' => [[
                'type' => 'output_text', 'text' => json_encode([
                    'strategic_program' => null, 'program_outcome' => null,
                    'success_indicators' => 'The CISA Unit maintains reliable campus systems through preventive maintenance.',
                ]),
            ]]]],
        ])]);

        $this->actingAs($head)->post(route('upcrs.store'), ['dpcr_id' => $dpcr->id])->assertSessionHasNoErrors()->assertRedirect();
        $report = Upcr::sole();
        $this->assertSame(Upcr::FORM_TITLE, $report->title);
        $this->assertStringStartsWith('The CISA Unit maintains reliable campus systems', $report->success_indicators);
        $this->assertMatchesRegularExpression('/Unit allocation 4(?:\.00)? systems/', $report->targets);
        $this->assertStringNotContainsString('Another office target', $report->targets);
        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => str_contains($request['instructions'], 'office-level summary')
            && str_contains(json_encode($request['input']), 'CISA Unit')
            && ! str_contains(json_encode($request['input']), 'Another office target'));
    }

    public function test_upcr_is_unique_per_configured_head_and_dpcr(): void
    {
        $this->seed(RoleSeeder::class);

        $office = Office::factory()->create();
        $user = User::factory()->create(['office_id' => $office->id]);
        $user->assignRole('Supervisor');
        $office->update(['head_id' => $user->id]);
        $employee = $user;
        $opcr = Opcr::factoryLike()->create(['office' => $office, 'status' => Opcr::STATUS_APPROVED]);
        $dpcr = Dpcr::factoryLike()->create(['opcr' => $opcr, 'employee' => $user]);

        Upcr::create([
            'dpcr_id' => $dpcr->id,
            'employee_id' => $employee->id,
            'title' => 'Existing UPCR',
            'prepared_by' => $user->id,
        ]);

        $response = $this
            ->actingAs($user)
            ->post(route('upcrs.store'), [
                'dpcr_id' => $dpcr->id,
                'employee_id' => $employee->id,
                'title' => 'Duplicate UPCR',
            ]);

        $response->assertSessionHasErrors('dpcr_id');
    }

    public function test_upcr_creation_requires_a_configured_office_head(): void
    {
        $this->seed(RoleSeeder::class);
        $office = Office::factory()->create();
        $preparer = User::factory()->create(['office_id' => $office->id])->assignRole('Supervisor');
        $opcr = Opcr::factoryLike()->create(['office' => $office, 'status' => Opcr::STATUS_APPROVED]);
        $dpcr = Dpcr::factoryLike()->create(['opcr' => $opcr, 'employee' => $preparer]);

        $this->actingAs($preparer)->get(route('upcrs.create'))->assertOk()->assertSee('Configure your unit’s office head');
        $this->post(route('upcrs.store'), ['dpcr_id' => $dpcr->id, 'title' => 'UPCR'])->assertSessionHasErrors('office_head');
        $this->assertDatabaseCount('upcrs', 0);
    }

    public function test_guests_cannot_manage_upcrs(): void
    {
        $response = $this->get(route('upcrs.index'));

        $response->assertRedirect(route('login'));
    }
}
