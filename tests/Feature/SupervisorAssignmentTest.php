<?php

namespace Tests\Feature;

use App\Models\Dpcr;
use App\Models\Ipcr;
use App\Models\Office;
use App\Models\Opcr;
use App\Models\Upcr;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupervisorAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_supervisor_assigns_and_manages_reports_for_office_employees_only(): void
    {
        $this->seed(RoleSeeder::class);
        $office = Office::factory()->create();
        $supervisor = User::factory()->create(['office_id' => $office->id]);
        $supervisor->assignRole('Supervisor');
        $employee = User::factory()->create(['office_id' => $office->id]);
        $employee->assignRole('Employee');
        $outsider = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $outsider->assignRole('Employee');
        $admin = User::factory()->create(['office_id' => $office->id]);
        $admin->assignRole('Administrator');
        $opcr = Opcr::factoryLike()->create(['office' => $office, 'status' => Opcr::STATUS_APPROVED]);
        $dpcr = Dpcr::factoryLike()->create(['opcr' => $opcr, 'employee' => $supervisor]);
        $upcr = Upcr::factoryLike()->create(['dpcr' => $dpcr, 'employee' => $supervisor]);
        $upcr->update(['status' => Upcr::STATUS_APPROVED]);

        $office->update(['head_id' => $supervisor->id]);
        // Organizational commitments are owned by the office head. Only IPCRs
        // have an individual assignee selector.
        $this->actingAs($supervisor)->get(route('upcrs.create'))->assertOk()
            ->assertSee($supervisor->name)->assertDontSee($outsider->name)->assertDontSee('name="employee_id"', false);
        $this->actingAs($employee)->get(route('upcrs.index'))->assertForbidden();
        $this->get(route('upcrs.show', $upcr))->assertForbidden();
        $this->actingAs($supervisor)->get(route('ipcrs.create'))
            ->assertOk()->assertSee($employee->name)->assertDontSee($outsider->name)->assertDontSee($admin->name);
        $data = ['upcr_id' => $upcr->id, 'employee_id' => $employee->id, 'title' => 'Assigned job report', 'targets' => 'Complete ten reviews'];
        $this->post(route('ipcrs.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $report = Ipcr::where('employee_id', $employee->id)->sole();
        $this->assertEquals($supervisor->id, $report->prepared_by);
        $this->put(route('report-workflow.update', ['ipcr', $report]), ['title' => 'Updated assignment', 'targets' => 'Complete twelve reviews'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Complete twelve reviews', $report->fresh()->targets);
        foreach ([$outsider, $admin] as $invalid) {
            $this->post(route('ipcrs.store'), array_replace($data, ['employee_id' => $invalid->id]))->assertForbidden();
        }
        $this->actingAs($employee)->get(route('ipcrs.index'))->assertOk()->assertSee('Updated assignment');
        $this->get(route('ipcrs.show', $report))->assertOk();
    }
}
