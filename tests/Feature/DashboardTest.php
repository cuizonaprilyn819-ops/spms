<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\Accomplishment;
use App\Models\Ipcr;
use App\Models\PerformanceTarget;
use App\Models\PlanningOutput;
use App\Models\Upcr;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_summary_uses_few_queries_and_keeps_totals_current(): void
    {
        Role::create(['name' => 'Administrator']);
        $administrator = User::factory()->create();
        $administrator->assignRole('Administrator');
        Office::factory()->create(['is_active' => true]);
        Office::factory()->create(['is_active' => false]);
        $this->actingAs($administrator);
        request()->setUserResolver(fn () => $administrator);
        $administrator->load('roles');
        \Illuminate\Support\Facades\DB::enableQueryLog();
        \Illuminate\Support\Facades\DB::flushQueryLog();
        $data = app(\App\Http\Controllers\DashboardController::class)()->getData();
        $queries = count(\Illuminate\Support\Facades\DB::getQueryLog());
        \Illuminate\Support\Facades\DB::disableQueryLog();

        $this->assertLessThanOrEqual(12, $queries);
        $this->assertSame(1, $data['counts']['Employees']);
        $this->assertSame(2, $data['counts']['Offices']);
        $this->assertSame(['Active' => 1, 'Inactive' => 1], $data['charts'][3]['values']);
        User::factory()->create();
        $this->assertSame(2, app(\App\Http\Controllers\DashboardController::class)()->getData()['counts']['Employees']);
    }

    public function test_employee_progress_query_count_does_not_grow_per_employee(): void
    {
        Role::create(['name' => 'Supervisor']);
        Role::create(['name' => 'Employee']);
        $office = Office::factory()->create();
        $supervisor = User::factory()->create(['office_id' => $office->id]);
        $supervisor->assignRole('Supervisor');
        $employee = User::factory()->create(['office_id' => $office->id]);
        $employee->assignRole('Employee');
        $this->actingAs($supervisor);
        request()->setUserResolver(fn () => $supervisor);
        $supervisor->load(['office', 'roles']);
        $measure = function () {
            // Each dashboard visit starts with fresh request-local planning caches.
            $this->app->instance('request', request()->duplicate(attributes: []));
            \Illuminate\Support\Facades\DB::enableQueryLog();
            \Illuminate\Support\Facades\DB::flushQueryLog();
            $data = app(\App\Http\Controllers\DashboardController::class)()->getData();
            $count = count(\Illuminate\Support\Facades\DB::getQueryLog());
            \Illuminate\Support\Facades\DB::disableQueryLog();
            return [$count, $data['personalDashboard']['employeeProgress']];
        };
        [$before] = $measure();
        $upcr = \App\Models\Upcr::factoryLike()->create();
        foreach (range(1, 5) as $index) {
            $employee = User::factory()->create(['office_id' => $office->id]);
            $employee->assignRole('Employee');
            $ipcr = Ipcr::factoryLike()->create(['employee' => $employee, 'upcr' => $upcr]);
            $target = PerformanceTarget::factoryLike()->create(['targetable' => $ipcr]);
            Accomplishment::factoryLike()->create([
                'performance_target' => $target, 'submitted_by_user' => $employee, 'completion_percentage' => 100,
            ]);
        }
        [$after, $progress] = $measure();
        // Warmed request/permission caches may save a query; personnel must not add queries.
        $this->assertLessThanOrEqual($before, $after);
        $this->assertCount(6, $progress);
        $this->assertSame(5, $progress->sum('completed'));
        $this->assertSame(5, $progress->sum('reportTargets'));
    }

    public function test_navigation_counts_unread_notifications_once_and_refreshes_next_request(): void
    {
        $user = User::factory()->create();
        $notification = $user->notifications()->create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => 'test', 'data' => ['title' => 'Test notice'],
        ]);
        $this->actingAs($user);
        \Illuminate\Support\Facades\DB::enableQueryLog();
        \Illuminate\Support\Facades\DB::flushQueryLog();
        $this->get(route('dashboard'))->assertOk()->assertSee('1 unread');
        $queries = collect(\Illuminate\Support\Facades\DB::getQueryLog());
        \Illuminate\Support\Facades\DB::disableQueryLog();
        $this->assertCount(1, $queries->filter(fn ($query) => str_contains($query['query'], 'notifications') && str_contains($query['query'], 'count(*)')));
        $notification->markAsRead();
        $this->get(route('dashboard'))->assertOk()->assertSee('no unread notifications');
    }

    public function test_cross_campus_progress_only_includes_the_directors_own_assignments(): void
    {
        Role::create(['name' => 'Campus Director']);
        Role::create(['name' => 'Employee']);
        $director = User::factory()->create(['office_id' => Office::factory()->create(['campus' => 1])->id]);
        $director->assignRole('Campus Director');
        $employee = User::factory()->create(['office_id' => Office::factory()->create(['campus' => 2])->id]);
        $employee->assignRole('Employee');
        $otherDirector = User::factory()->create();
        foreach ([$director, $otherDirector] as $owner) {
            $target = \App\Models\OfficeTarget::create([
                'title' => 'Assigned work', 'success_indicator' => 'One output', 'target_value' => 1,
                'unit_of_measure' => 'report', 'weight' => 20, 'deadline' => '2026-12-31',
                'priority' => 'medium', 'created_by' => $owner->id,
            ]);
            $target->offices()->attach($employee->office_id, ['allocated_target_value' => 1]);
            $target->assignedEmployees()->attach($employee->id, ['assigned_by' => $owner->id, 'allocated_target_value' => 1, 'completed_at' => now()]);
            foreach (range(1, 2) as $index) {
                \App\Models\TargetMov::create([
                    'office_target_id' => $target->id, 'user_id' => $employee->id,
                    'office_id' => $employee->office_id, 'accomplishment' => 'Done',
                    'path' => 'test.pdf', 'original_name' => 'test.pdf',
                ]);
            }
        }
        $ipcr = Ipcr::factoryLike()->create(['employee' => $employee]);
        PerformanceTarget::factoryLike()->create(['targetable' => $ipcr]);
        $this->actingAs($director)->get(route('dashboard'))->assertOk()
            ->assertViewHas('personalDashboard', function ($data) use ($employee) {
                $row = $data['employeeProgress']->sole();
                return $row['name'] === $employee->name && $row['officeTargets'] === 1
                    && $row['reportTargets'] === 0 && $row['submitted'] === 1 && $row['completed'] === 1
                    && $data['submittedAccomplishments'] === 1 && $data['accomplishedTargets'] === 1;
            });
    }

    public function test_administrator_dashboard_displays_system_totals_and_charts(): void
    {
        Role::create(['name' => 'Administrator']);
        $administrator = User::factory()->create();
        $administrator->assignRole('Administrator');
        Office::factory()->create();

        $this->actingAs($administrator)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('All SPMS records at a glance')
            ->assertDontSee('My Assigned Targets')
            ->assertDontSee(route('my-targets.index'))
            ->assertDontSee('My Reports')
            ->assertDontSee('My reports')
            ->assertDontSee('href="'.route('reports.index').'"', false)
            ->assertSee('Monitor targets across offices')
            ->assertSee('Office Targets')
            ->assertSee('System totals')
            ->assertSee('System distributions')
            ->assertSee('Performance records')
            ->assertSee('No records yet')
            ->assertSee('class="ao-ring"', false)
            ->assertSee('Employees by role');
    }

    public function test_admin_charts_count_all_report_levels_and_each_planning_file(): void
    {
        Role::create(['name' => 'Administrator']);
        Role::create(['name' => 'Employee']);
        $admin = User::factory()->create();
        $admin->assignRole('Administrator', 'Employee');
        $unit = Upcr::factoryLike()->create(['status' => 'approved']);
        $target = PerformanceTarget::factoryLike()->create(['targetable' => $unit]);
        Accomplishment::factoryLike()->create([
            'performance_target' => $target, 'submitted_by_user' => $admin, 'completion_percentage' => 0.5,
        ]);
        PlanningOutput::create([
            'performance_target_id' => $target->id, 'root_target_id' => $target->id,
            'submitted_by' => $admin->id, 'reference' => 'TEST', 'details' => 'Training', 'quantity' => 1,
            'evidence' => ['path' => 'training.png', 'attachments' => [['path' => 'attendance.png']]],
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertDontSee('My Assigned Targets')->assertDontSee('My Reports');
        $charts = collect($response->viewData('charts'))->pluck('values', 'title');
        $this->assertSame(1, $charts['Performance records']['UPCR']);
        $this->assertSame(array_sum($charts['Performance records']), array_sum($charts['Report status']));
        $this->assertSame(1, $charts['Accomplishment progress']['In progress']);
        $this->assertSame(2, $charts['MOV files by source']['Planning outputs']);
        $this->assertSame(2, $response->viewData('counts')['MOV Files']);
        $this->assertSame(User::count(), $response->viewData('counts')['Employees']);
        $this->assertSame(1, $charts['Employees by role']['Administrator']);
        $this->assertSame(1, $charts['Employees by role']['Employee']);
    }

    public function test_switching_between_same_role_offices_changes_the_welcome_and_personal_totals(): void
    {
        $role = Role::firstOrCreate(['name' => 'Unit Head']);
        $primary = Office::factory()->activeForCampus()->create(['name' => 'CISA']);
        $other = Office::factory()->activeForCampus()->create(['name' => "Registrar's Office (Hinunangan)"]);
        $user = User::factory()->create(['office_id' => $primary->id, 'name' => 'CISA Head'])->assignRole($role);
        $user->secondaryOfficeAppointment()->create(['office_id' => $other->id, 'role_id' => $role->id]);
        $legacy = Ipcr::factoryLike()->create(['employee' => $user]);
        $line = PerformanceTarget::factoryLike()->create(['targetable' => $legacy, 'target' => 'Primary help desk tasks']);
        Accomplishment::factoryLike()->create([
            'performance_target' => $line, 'submitted_by_user' => $user, 'completion_percentage' => 100,
        ]);
        $secondary = Ipcr::create(['office_id' => $other->id, 'employee_id' => $user->id,
            'prepared_by' => $user->id, 'title' => 'Registrar commitments', 'status' => 'draft']);
        foreach (range(1, 2) as $index) {
            PerformanceTarget::factoryLike()->create(['targetable' => $secondary, 'target' => 'Secondary registrar task '.$index]);
        }

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertSee('Primary office · Unit Head workspace')->assertSee('Welcome to CISA')
            ->assertSee('Switch to secondary office')->assertSee('My Assigned Targets')
            ->assertViewHas('personalDashboard', fn ($data) => $data['assignedTargets'] === 1
                && $data['submittedAccomplishments'] === 1 && $data['accomplishedTargets'] === 1);
        $this->post(route('office-appointment.update'), ['secondary' => 1])->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('Switched to your secondary office.')->assertSee("Welcome to {$other->name}")
            ->assertSee('Secondary office · Unit Head workspace')->assertDontSee('Welcome to CISA')
            ->assertSee('Switch to primary office')->assertSee('My Assigned Targets')
            ->assertViewHas('personalDashboard', fn ($data) => $data['assignedTargets'] === 2
                && $data['submittedAccomplishments'] === 0 && $data['accomplishedTargets'] === 0);
        $this->get(route('my-targets.index', ['period' => 'all']))->assertOk()->assertSee('Secondary office · Active')
            ->assertSee('Switch to primary office')->assertSee($user->email)
            ->assertSee('Secondary registrar task 1')->assertDontSee('Primary help desk tasks');
        $this->post(route('office-appointment.update'), ['secondary' => 0])->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk()->assertSee('Switched to your primary office.')
            ->assertSee('Welcome to CISA')->assertSee('Switch to secondary office');
        $this->assertSame($primary->id, $user->fresh()->office_id);
        $this->assertSame('CISA Head', $user->fresh()->name);
    }

    public function test_admin_shortcuts_follow_the_active_role_and_a_revoked_appointment_cannot_be_used(): void
    {
        Role::create(['name' => 'Administrator']);
        $employee = Role::create(['name' => 'Employee']);
        $primary = Office::factory()->activeForCampus()->create();
        $other = Office::factory()->activeForCampus()->create();
        $user = User::factory()->create(['office_id' => $primary->id])->assignRole('Administrator');
        $user->secondaryOfficeAppointment()->create(['office_id' => $other->id, 'role_id' => $employee->id]);
        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertDontSee('My Assigned Targets')->assertDontSee('My Reports')
            ->assertSee('Manage personnel')->assertSee('Switch to secondary office');
        $this->post(route('office-appointment.update'), ['secondary' => 1])->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk()->assertSee('Secondary office · Employee workspace')
            ->assertSee('My Assigned Targets')->assertSee('My Reports')
            ->assertDontSee('Manage personnel')->assertDontSee('System totals');
        $other->update(['is_active' => false]);
        $this->get(route('dashboard'))->assertOk()->assertSessionMissing('use_secondary_office')
            ->assertDontSee('Switch to secondary office')->assertDontSee('My Assigned Targets')
            ->assertDontSee('My Reports')->assertSee('Manage personnel');
        $this->post(route('office-appointment.update'), ['secondary' => 1])->assertForbidden();
    }

    public function test_non_administrator_keeps_the_standard_dashboard(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee("Welcome, {$user->name}.")
            ->assertDontSee('class="admin-overview"', false)
            ->assertDontSee('System distributions');
    }

    public function test_each_personnel_role_can_open_its_dashboard(): void
    {
        foreach (['Campus Director', 'Planning Officer', 'Division Head', 'Unit Head', 'Supervisor', 'HR Head', 'HR', 'HRM Office II', 'Employee'] as $roleName) {
            Role::firstOrCreate(['name' => $roleName]);
            $user = User::factory()->create();
            $user->assignRole($roleName);

            $page = $this->actingAs($user)->get(route('dashboard'))
                ->assertOk()
                ->assertSee($roleName.' workspace')
                ->assertSee('My Reports')
                ->assertSee('Target Accomplishment Status');
            if ($roleName !== 'HRM Office II') {
                $page->assertSee('My Assigned Targets');
            }
        }
    }

    public function test_user_dashboard_shows_personal_target_and_accomplishment_totals(): void
    {
        $user = User::factory()->create();
        $ipcr = Ipcr::factoryLike()->create(['employee' => $user]);
        $target = PerformanceTarget::factoryLike()->create(['targetable' => $ipcr]);
        Accomplishment::factoryLike()->create([
            'performance_target' => $target,
            'submitted_by_user' => $user,
            'completion_percentage' => 100,
        ]);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Total Assigned Targets')
            ->assertSee('Total Accomplishments')
            ->assertSee('Accomplished Targets')
            ->assertSee('Target Accomplishment Status')
            ->assertSee('class="ao-ring"', false)
            ->assertSee('100.0%')
            ->assertSee('Completed');
    }

    public function test_campus_director_dashboard_shows_employee_progress_for_their_campus(): void
    {
        Role::create(['name' => 'Campus Director']);
        Role::create(['name' => 'Employee']);
        $directorOffice = Office::factory()->create(['campus' => 1]);
        $employeeOffice = Office::factory()->create(['campus' => 1, 'name' => 'Campus One Office']);
        $otherOffice = Office::factory()->create(['campus' => 2]);
        $director = User::factory()->create(['office_id' => $directorOffice->id]);
        $director->assignRole('Campus Director');
        $employee = User::factory()->create(['office_id' => $employeeOffice->id, 'name' => 'Visible Campus Employee']);
        $employee->assignRole('Employee');
        $otherEmployee = User::factory()->create(['office_id' => $otherOffice->id, 'name' => 'Other Campus Employee']);
        $otherEmployee->assignRole('Employee');
        $ipcr = Ipcr::factoryLike()->create(['employee' => $employee]);
        $target = PerformanceTarget::factoryLike()->create(['targetable' => $ipcr]);
        Accomplishment::factoryLike()->create([
            'performance_target' => $target,
            'submitted_by_user' => $employee,
            'completion_percentage' => 50,
        ]);

        $this->actingAs($director)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Employee Progress')
            ->assertSee('Visible Campus Employee')
            ->assertSee('50.0%')
            ->assertDontSee('Other Campus Employee');
    }
}
