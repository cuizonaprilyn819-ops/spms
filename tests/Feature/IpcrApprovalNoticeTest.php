<?php
namespace Tests\Feature;

use App\Models\{Office, User, Ipcr};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IpcrApprovalNoticeTest extends TestCase
{
    use RefreshDatabase;

    public static function independentReviewers(): array
    {
        return [['Supervisor'], ['Planning Officer']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('independentReviewers')]
    public function test_employee_receives_notice_when_supervisor_prepared_the_report(string $role): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $office = Office::factory()->create();
        $employee = User::factory()->create(['office_id' => $office->id]);
        $employee->assignRole('Employee');
        $supervisor = User::factory()->create(['office_id' => $office->id]);
        $supervisor->assignRole('Supervisor');
        $ipcr = Ipcr::factoryLike()->create(['employee' => $employee, 'prepared_by_user' => $supervisor]);
        $ipcr->update(['status' => Ipcr::STATUS_SUBMITTED]);
        $url = route('report-workflow.approve', ['ipcr', $ipcr]);
        $this->actingAs($supervisor)->patch($url)->assertForbidden();
        $this->assertSame(Ipcr::STATUS_SUBMITTED, $ipcr->fresh()->status);
        $this->assertNull($ipcr->fresh()->approved_by);
        $this->assertSame(0, $employee->notifications()->count());

        $reviewer = User::factory()->create(['office_id' => $office->id]);
        $reviewer->assignRole($role);
        $this->actingAs($reviewer)->patch($url)->assertRedirect();
        $this->assertSame($reviewer->id, $ipcr->fresh()->approved_by);
        $notice = $employee->notifications()->sole();
        $this->assertStringContainsString('PDF, Excel or Word', $notice->data['message']);
        $this->assertSame(route('reports.index', [], false), $notice->data['url']);
        $this->patch($url)->assertStatus(422);
        $this->assertSame(1, $employee->notifications()->count());
    }
}
