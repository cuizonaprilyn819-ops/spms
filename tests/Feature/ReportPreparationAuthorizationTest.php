<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportPreparationAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_preparation_respects_current_roles_and_office_assignment(): void
    {
        $this->seed(RoleSeeder::class);
        $office = Office::factory()->activeForCampus()->create();
        $allowed = [
            'Campus Director' => ['opcrs.create', 'ipcrs.create'],
            'HR Head' => ['dpcrs.create', 'upcrs.create', 'ipcrs.create'],
            'Supervisor' => ['dpcrs.create', 'upcrs.create', 'ipcrs.create'],
            'Employee' => ['ipcrs.create'],
            'Administrator' => ['ipcrs.create'],
            'Division Head' => ['dpcrs.create', 'ipcrs.create'],
            'Unit Head' => ['upcrs.create', 'ipcrs.create'],
            'HR' => ['dpcrs.create', 'upcrs.create', 'ipcrs.create'],
            'HRM Office II' => ['ipcrs.create'],
            'Planning Officer' => ['dpcrs.create', 'upcrs.create', 'ipcrs.create'],
        ];

        $forms = ['opcrs.create', 'dpcrs.create', 'upcrs.create', 'ipcrs.create'];
        foreach ($allowed as $role => $routes) {
            $user = User::factory()->create(['office_id' => $office->id])->assignRole($role);
            foreach ($forms as $route) {
                $this->actingAs($user)->get(route($route))
                    ->assertStatus(in_array($route, $routes, true) ? 200 : 403);
            }
        }

        $unassigned = User::factory()->create(['office_id' => null])->assignRole('Administrator');
        foreach ($forms as $route) {
            $this->actingAs($unassigned)->get(route($route))->assertForbidden();
        }
    }
}
