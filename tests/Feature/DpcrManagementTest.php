<?php

namespace Tests\Feature;

use App\Models\Dpcr;
use App\Models\Opcr;
use App\Models\Office;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DpcrManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_division_heads_can_create_dpcrs_linked_to_opcrs(): void
    {
        $this->seed(RoleSeeder::class);

        $office = Office::factory()->create();
        $user = User::factory()->create(['office_id' => $office->id]);
        $user->assignRole('Division Head');
        $employee = User::factory()->create(['office_id' => $office->id]);
        $opcr = Opcr::factoryLike()->create(['office' => $office, 'status' => Opcr::STATUS_APPROVED]);

        $response = $this
            ->actingAs($user)
            ->post(route('dpcrs.store'), [
                'opcr_id' => $opcr->id,
                'employee_id' => $employee->id,
                'title' => '2025 DPCR',
                'success_indicators' => 'Division outputs completed.',
                'targets' => 'Complete 100% of assigned outputs.',
            ]);

        $dpcr = Dpcr::firstOrFail();

        $response->assertRedirect(route('dpcrs.show', $dpcr));

        $this->assertDatabaseHas('dpcrs', [
            'opcr_id' => $opcr->id,
            'employee_id' => $employee->id,
            'status' => Dpcr::STATUS_DRAFT,
            'prepared_by' => $user->id,
        ]);
    }

    public function test_users_can_view_dpcrs(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create(['office_id' => Office::factory()->create()->id]);
        $user->assignRole('Supervisor');
        $dpcr = Dpcr::factoryLike()->create(['employee' => $user]);

        $response = $this
            ->actingAs($user)
            ->get(route('dpcrs.show', $dpcr));

        $response->assertOk();
        $response->assertSee($dpcr->title);
    }

    public function test_campus_directors_can_approve_dpcrs(): void
    {
        $this->seed(RoleSeeder::class);

        $parent = Office::factory()->activeForCampus()->create();
        $child = Office::factory()->activeForCampus()->create(['parent_office_id' => $parent->id]);
        $approver = User::factory()->create(['office_id' => $parent->id]);
        $approver->assignRole('Campus Director');
        $dpcr = Dpcr::factoryLike()->create(['status' => Dpcr::STATUS_SUBMITTED, 'employee' => User::factory()->create(['office_id' => $child->id])]);
        $planner = User::factory()->create()->assignRole('Planning Officer');
        $upcr = \App\Models\Upcr::factoryLike()->create(['dpcr' => $dpcr, 'employee' => $dpcr->employee, 'status' => 'submitted']);
        \App\Models\Ipcr::create(['employee_id' => $dpcr->employee_id, 'prepared_by' => $dpcr->employee_id,
            'title' => 'Personal IPCR', 'status' => 'approved', 'approved_by' => $approver->id, 'approved_at' => now()]);
        $this->actingAs($planner)->get(route('reports.index'))->assertOk()
            ->assertViewHas('reviewQueue', fn ($reports) => $reports->isEmpty());

        $response = $this
            ->actingAs($approver)
            ->from(route('dpcrs.show', $dpcr))
            ->patch(route('report-workflow.approve', ['type' => 'dpcr', 'report' => $dpcr->id]));

        $response->assertRedirect(route('dpcrs.show', $dpcr));

        $dpcr->refresh();

        $this->assertSame(Dpcr::STATUS_APPROVED, $dpcr->status);
        $this->assertSame($approver->id, $dpcr->approved_by);
        $this->assertNotNull($dpcr->approved_at);
        $this->patch(route('report-workflow.approve', ['upcr', $upcr]))->assertSessionHasNoErrors()->assertRedirect();

        $this->actingAs($planner)->get(route('reports.index'))->assertOk()
            ->assertViewHas('reviewQueue', fn ($reports) => $reports->pluck('type')->sort()->values()->all() === ['dpcr', 'upcr']);
        $this->assertEqualsCanonicalizing(['dpcr', 'upcr'], $planner->notifications()->get()
            ->filter(fn ($notification) => str_contains($notification->data['title'], 'ready for Planning Officer review'))
            ->pluck('data.report_type')->all());
    }

    public function test_supervisors_outside_the_office_cannot_approve_dpcrs(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('Supervisor');
        $dpcr = Dpcr::factoryLike()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('report-workflow.approve', ['type' => 'dpcr', 'report' => $dpcr->id]));

        $response->assertForbidden();
        $this->assertSame(Dpcr::STATUS_DRAFT, $dpcr->fresh()->status);
    }

    public function test_dpcr_is_unique_per_employee_and_opcr(): void
    {
        $this->seed(RoleSeeder::class);

        $office = Office::factory()->create();
        $user = User::factory()->create(['office_id' => $office->id]);
        $user->assignRole('Division Head');
        $employee = User::factory()->create(['office_id' => $office->id]);
        $opcr = Opcr::factoryLike()->create(['office' => $office, 'status' => Opcr::STATUS_APPROVED]);

        Dpcr::create([
            'opcr_id' => $opcr->id,
            'employee_id' => $employee->id,
            'title' => 'Existing DPCR',
            'status' => Dpcr::STATUS_DRAFT,
            'prepared_by' => $user->id,
        ]);

        $response = $this
            ->actingAs($user)
            ->post(route('dpcrs.store'), [
                'opcr_id' => $opcr->id,
                'employee_id' => $employee->id,
                'title' => 'Duplicate DPCR',
            ]);

        $response->assertSessionHasErrors('employee_id');
    }

    public function test_office_heads_only_see_approved_targets_and_employees_from_their_office(): void
    {
        $this->seed(RoleSeeder::class);

        $office = Office::factory()->create();
        $otherOffice = Office::factory()->create();
        $head = User::factory()->create(['office_id' => $office->id]);
        $head->assignRole('Division Head');
        $employee = User::factory()->create(['office_id' => $office->id]);
        $otherEmployee = User::factory()->create(['office_id' => $otherOffice->id]);
        $approvedOpcr = Opcr::factoryLike()->create(['office' => $office, 'status' => Opcr::STATUS_APPROVED, 'title' => 'Assigned Office Target']);
        $otherOpcr = Opcr::factoryLike()->create([
            'office' => $otherOffice,
            'evaluation_cycle' => $approvedOpcr->evaluationCycle,
            'status' => Opcr::STATUS_APPROVED,
            'title' => 'Other Office Target',
        ]);

        $this->actingAs($head)->get(route('dpcrs.create'))
            ->assertOk()
            ->assertSee($approvedOpcr->title)
            ->assertSee($employee->name)
            ->assertDontSee($otherOpcr->title)
            ->assertDontSee($otherEmployee->name);
    }

    public function test_division_heads_cannot_assign_another_offices_target_or_employee(): void
    {
        $this->seed(RoleSeeder::class);

        $office = Office::factory()->create();
        $otherOffice = Office::factory()->create();
        $head = User::factory()->create(['office_id' => $office->id]);
        $head->assignRole('Division Head');
        $otherEmployee = User::factory()->create(['office_id' => $otherOffice->id]);
        $opcr = Opcr::factoryLike()->create(['office' => $office, 'status' => Opcr::STATUS_APPROVED]);

        $this->actingAs($head)->post(route('dpcrs.store'), [
            'opcr_id' => $opcr->id,
            'employee_id' => $otherEmployee->id,
            'title' => 'Invalid cross-office assignment',
        ])->assertForbidden();

        $this->assertDatabaseCount('dpcrs', 0);
    }
}
