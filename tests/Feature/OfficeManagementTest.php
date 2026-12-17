<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfficeManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_users_can_create_offices(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('Administrator');

        $response = $this
            ->actingAs($user)
            ->post(route('offices.store'), [
                'name' => 'Planning and Development Office',
                'code' => 'PDO',
                'description' => 'Handles strategic planning.',
            ]);

        $response->assertRedirect(route('offices.index'));

        $this->assertDatabaseHas('offices', [
            'name' => 'Planning and Development Office',
            'code' => 'PDO',
        ]);
    }

    public function test_authenticated_users_can_update_offices(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('Administrator');
        $office = Office::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('offices.update', $office), [
                'name' => 'Updated Office',
                'code' => 'UO',
                'description' => 'Updated description.',
            ]);

        $response->assertRedirect(route('offices.index'));

        $this->assertDatabaseHas('offices', [
            'id' => $office->id,
            'name' => 'Updated Office',
            'code' => 'UO',
        ]);
    }

    public function test_office_heads_and_commitment_reviewers_follow_the_reporting_structure(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create()->assignRole('Administrator');
        $parent = Office::factory()->activeForCampus()->create();
        $unit = Office::factory()->activeForCampus()->create(['parent_office_id' => $parent->id]);
        $director = User::factory()->create(['office_id' => $parent->id])->assignRole('Campus Director');
        $head = User::factory()->create(['office_id' => $unit->id])->assignRole('Unit Head');

        $this->actingAs($admin)->patch(route('offices.update', $parent), [
            'name' => $parent->name, 'head_id' => $director->id,
        ])->assertRedirect(route('offices.index'));
        $this->patch(route('offices.update', $unit), [
            'name' => $unit->name, 'head_id' => $head->id,
        ])->assertRedirect(route('offices.index'));

        $this->assertDatabaseHas('offices', [
            'id' => $unit->id, 'head_id' => $head->id, 'planning_reviewer_id' => $director->id,
        ]);
        $this->get(route('offices.edit', $unit))->assertOk()
            ->assertSee('Commitment reviewer')->assertSee($director->name);
        $this->patch(route('offices.update', $parent), [
            'name' => $parent->name, 'head_id' => $head->id,
        ])->assertSessionHasErrors('head_id');
    }

    public function test_admin_can_manage_personnel_duties_from_their_office(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create()->assignRole('Administrator');
        $office = Office::factory()->activeForCampus()->create();
        $staff = User::factory()->create(['office_id' => $office->id, 'planning_duties' => 'Existing duty']);
        $other = User::factory()->create(['planning_duties' => 'Different office duty']);
        $page = route('offices.edit', $office);

        $this->actingAs($admin)->get($page)->assertOk()
            ->assertSee('Personnel duties')->assertSee('Existing duty')->assertDontSee($other->planning_duties);
        $this->from($page)->post(route('planning.duties', $staff), ['planning_duties' => 'Updated verified duty'])
            ->assertRedirect($page);
        $this->assertSame('Updated verified duty', $staff->fresh()->planning_duties);
        $this->get(route('planning.index'))->assertOk()->assertDontSee('Save verified duties');
    }

    public function test_authenticated_users_can_delete_offices(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('Administrator');
        $office = Office::factory()->create();

        $response = $this
            ->actingAs($user)
            ->delete(route('offices.destroy', $office));

        $response->assertRedirect(route('offices.index'));

        $this->assertDatabaseMissing('offices', [
            'id' => $office->id,
        ]);
    }

    public function test_office_management_lists_only_offices_in_the_configured_campus(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create()->assignRole('Administrator');
        $otherOffice = Office::factory()->create(['campus' => config('hinunangan.campus_id') + 1, 'name' => 'Other Campus Office', 'code' => 'REF-100']);
        Office::factory()->activeForCampus()->create(['name' => 'Hinunangan Office', 'code' => 'REF-101']);
        Office::factory()->create(['name' => 'Unassigned Campus Office']);

        $this->actingAs($admin)->get(route('offices.index'))->assertOk()
            ->assertSee('Hinunangan Office')->assertDontSee('Other Campus Office')->assertDontSee('Unassigned Campus Office');
        $this->assertModelExists($otherOffice);

        Office::factory()->activeForCampus()->count(10)->create();
        $this->get(route('offices.index'))->assertOk()->assertDontSee('Hinunangan Office');
        $this->get(route('offices.index', ['search' => 'ref-10']))->assertOk()
            ->assertSee('Hinunangan Office')->assertDontSee('Other Campus Office');
    }

    public function test_non_admin_and_non_hr_users_cannot_manage_offices(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('Employee');

        $response = $this
            ->actingAs($user)
            ->get(route('offices.index'));

        $response->assertForbidden();
    }
}
