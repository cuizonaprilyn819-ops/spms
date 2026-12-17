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
