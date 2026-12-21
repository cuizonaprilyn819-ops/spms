<?php

namespace Tests\Feature;

use App\Models\Evaluation;
use App\Models\Ipcr;
use App\Models\PerformanceTarget;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationSystemTest extends TestCase
{
    use RefreshDatabase;

    public function test_old_notification_links_use_the_current_app_address(): void
    {
        $user = User::factory()->create();
        $notice = $user->notifications()->create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => \App\Notifications\TargetAssignedNotification::class,
            'data' => ['title' => 'Assigned target', 'url' => 'http://localhost/office-targets/3'],
        ]);

        $this->actingAs($user)->withServerVariables(['HTTP_HOST' => '127.0.0.1:8000', 'SERVER_PORT' => 8000])
            ->patch('http://127.0.0.1:8000/notifications/'.$notice->id.'/read')
            ->assertRedirect('http://127.0.0.1:8000/office-targets/3');
        $this->assertNotNull($notice->fresh()->read_at);
        $this->get('http://127.0.0.1:8000/notifications')
            ->assertOk()->assertSee('href="/office-targets/3"', false)
            ->assertDontSee('href="http://localhost/office-targets/3"', false);
    }

    public function test_deadline_reminder_notifications_are_sent_for_targets_due_soon(): void
    {
        $this->seed(RoleSeeder::class);

        $creator = User::factory()->create();
        $target = PerformanceTarget::factoryLike()->create([
            'created_by_user' => $creator,
            'deadline' => now()->addDays(3)->toDateString(),
        ]);

        $this->artisan('spms:send-deadline-reminders')
            ->expectsOutput('1 deadline reminder notification(s) sent.')
            ->assertSuccessful();

        $notification = $creator->notifications()->firstOrFail();

        $this->assertSame('deadline_reminder', $notification->data['kind']);
        $this->assertSame($target->id, $notification->data['target_id']);
        $this->assertStringContainsString($target->target, $notification->data['message']);
    }

    public function test_deadline_reminders_are_not_duplicated(): void
    {
        $this->seed(RoleSeeder::class);

        $creator = User::factory()->create();
        PerformanceTarget::factoryLike()->create([
            'created_by_user' => $creator,
            'deadline' => now()->addDays(2)->toDateString(),
        ]);

        $this->artisan('spms:send-deadline-reminders')->assertSuccessful();
        $this->artisan('spms:send-deadline-reminders')
            ->expectsOutput('0 deadline reminder notification(s) sent.')
            ->assertSuccessful();

        $this->assertSame(1, $creator->notifications()->count());
    }

    public function test_approval_notifications_are_sent_to_form_preparers(): void
    {
        $this->seed(RoleSeeder::class);

        $approver = User::factory()->create();
        $approver->assignRole('Supervisor');
        $preparedBy = User::factory()->create();
        $employee = User::factory()->create(['office_id' => \App\Models\Office::factory()->create()->id]);
        $approver->update(['office_id' => $employee->office_id]);
        $ipcr = Ipcr::factoryLike()->create([
            'prepared_by_user' => $preparedBy,
            'employee' => $employee,
            'status' => Ipcr::STATUS_SUBMITTED,
        ]);

        $this
            ->actingAs($approver)
            ->from(route('ipcrs.show', $ipcr))
            ->patch(route('report-workflow.approve', ['type' => 'ipcr', 'report' => $ipcr->id]))
            ->assertRedirect(route('ipcrs.show', $ipcr));

        $notification = $preparedBy->notifications()->firstOrFail();

        $this->assertSame(\App\Notifications\ReportWorkflowNotification::class, $notification->type);
        $this->assertSame('IPCR report approved', $notification->data['title']);
        $this->assertStringContainsString('approved', $notification->data['message']);
    }

    public function test_evaluation_notifications_are_sent_to_employees(): void
    {
        $this->seed(RoleSeeder::class);

        $supervisor = User::factory()->create();
        $supervisor->assignRole('Supervisor');
        $employee = User::factory()->create();
        $employee->assignRole('Employee');
        $target = PerformanceTarget::factoryLike()->create();

        $this
            ->actingAs($supervisor)
            ->post(route('evaluations.store'), [
                'employee_id' => $employee->id,
                'performance_target_id' => $target->id,
                'quality_rating' => 4,
                'efficiency_rating' => 4.25,
                'timeliness_rating' => 4.5,
                'remarks' => 'Good performance.',
            ])
            ->assertRedirect();

        $evaluation = Evaluation::firstOrFail();
        $notification = $employee->notifications()->firstOrFail();

        $this->assertSame('evaluation_notification', $notification->data['kind']);
        $this->assertSame($evaluation->id, $notification->data['evaluation_id']);
        $this->assertStringContainsString('4.25', $notification->data['message']);
        $this->assertStringContainsString('Very Satisfactory', $notification->data['message']);
    }

    public function test_notification_preview_shows_only_the_viewers_six_most_recent_items(): void
    {
        $viewer = User::factory()->create();
        $other = User::factory()->create();

        foreach (range(1, 8) as $number) {
            $viewer->notifications()->create([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'type' => 'preview-test',
                'data' => ['title' => "Preview item $number"],
                'created_at' => now()->subMinutes(9 - $number),
            ]);
        }
        $other->notifications()->create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => 'preview-test',
            'data' => ['title' => 'Another user notification'],
        ]);

        $this->get(route('notifications.recent'))->assertRedirect(route('login'));
        $this->actingAs($viewer)->get(route('notifications.recent'))->assertRedirect(route('notifications.index'));
        $response = $this->get(route('notifications.recent'), ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $response->assertHeader('X-SPMS-Unread', '8')->assertHeader('X-SPMS-Workspace', $viewer->workspaceKey());
        $response->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertSeeInOrder(['Preview item 8', 'Preview item 7', 'Preview item 6', 'Preview item 5', 'Preview item 4', 'Preview item 3'])
            ->assertDontSee('Preview item 2')
            ->assertDontSee('Preview item 1')
            ->assertDontSee('Another user notification');

        $headers = ['X-Requested-With' => 'XMLHttpRequest', 'X-SPMS-Count-Only' => '1'];
        $this->get(route('notifications.recent'), $headers)->assertNoContent()->assertHeader('X-SPMS-Unread', '8');
        $viewer->unreadNotifications()->first()->markAsRead();
        $this->get(route('notifications.recent'), $headers)->assertNoContent()->assertHeader('X-SPMS-Unread', '7');
        $this->actingAs($other)->get(route('notifications.recent'), $headers)
            ->assertNoContent()->assertHeader('X-SPMS-Unread', '1')->assertHeader('X-SPMS-Workspace', $other->workspaceKey());
    }

    public function test_users_can_view_and_mark_notifications_read(): void
    {
        $this->seed(RoleSeeder::class);

        $creator = User::factory()->create();
        PerformanceTarget::factoryLike()->create([
            'created_by_user' => $creator,
            'deadline' => now()->addDay()->toDateString(),
        ]);

        $this->artisan('spms:send-deadline-reminders')->assertSuccessful();

        $notification = $creator->notifications()->firstOrFail();

        $this
            ->actingAs($creator)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Deadline Reminder');

        $this
            ->actingAs($creator)
            ->patch(route('notifications.read', $notification))
            ->assertRedirect();

        $this->assertNotNull($notification->fresh()->read_at);
    }
}
