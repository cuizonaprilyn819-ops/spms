<?php

namespace Tests\Feature;

use App\Models\{Dpcr, EvaluationCycle, Ipcr, Office, OfficeTarget, Opcr, TargetMov, Upcr, User};
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http, Storage};
use Tests\TestCase;

class OrganizationalPcrReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_approved_child_reports_supply_rated_organizational_rows_and_selected_mov_can_be_returned(): void
    {
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        $cycle = EvaluationCycle::create(['year' => 2026, 'semester' => EvaluationCycle::SECOND_SEMESTER, 'status' => 'open']);
        $campus = Office::factory()->create(['campus' => 6]);
        $division = Office::factory()->create(['campus' => 6, 'parent_office_id' => $campus->id]);
        $unit = Office::factory()->create(['campus' => 6, 'parent_office_id' => $division->id]);
        $director = User::factory()->create(['office_id' => $campus->id])->assignRole('Campus Director');
        $divisionHead = User::factory()->create(['office_id' => $division->id])->assignRole('Division Head');
        $unitHead = User::factory()->create(['office_id' => $unit->id])->assignRole('Unit Head');
        $employee = User::factory()->create(['office_id' => $unit->id])->assignRole('Employee');
        $campus->update(['head_id' => $director->id]);
        $division->update(['head_id' => $divisionHead->id]);
        $unit->update(['head_id' => $unitHead->id]);
        $opcr = Opcr::factoryLike()->create(['office' => $campus, 'evaluation_cycle' => $cycle, 'status' => Opcr::STATUS_APPROVED]);
        $dpcr = Dpcr::factoryLike()->create(['opcr' => $opcr, 'employee' => $divisionHead, 'prepared_by_user' => $divisionHead]);
        $dpcr->update(['office_id' => $division->id]);
        $upcr = Upcr::factoryLike()->create(['dpcr' => $dpcr, 'employee' => $unitHead, 'prepared_by_user' => $unitHead]);
        $upcr->update(['office_id' => $unit->id]);
        $target = OfficeTarget::create(['created_by' => $director->id, 'evaluation_cycle_id' => $cycle->id, 'title' => 'Campus updates',
            'success_indicator' => 'Two updates published', 'target_value' => 2, 'unit_of_measure' => 'updates', 'weight' => 100, 'deadline' => '2026-12-30', 'priority' => 'medium']);
        $target->offices()->attach($unit->id, ['allocated_target_value' => 2]);
        $target->assignedEmployees()->attach($employee, ['assigned_by' => $unitHead->id, 'accepted_at' => now(), 'allocated_target_value' => 2, 'completed_value' => 2, 'completed_at' => now()]);
        Storage::disk('local')->put('movs/updates.png', file_get_contents(public_path('images/logoslsu.png')));
        $mov = TargetMov::create(['office_target_id' => $target->id, 'office_id' => $unit->id, 'user_id' => $employee->id, 'path' => 'movs/updates.png', 'original_name' => 'updates.png', 'accomplishment' => 'Published two verified campus updates.']);
        $ipcr = Ipcr::create(['office_target_id' => $target->id, 'employee_id' => $employee->id, 'office_id' => $unit->id, 'upcr_id' => $upcr->id,
            'prepared_by' => $employee->id, 'title' => 'Updates IPCR', 'status' => Ipcr::STATUS_APPROVED, 'average_rating' => 4]);
        $ipcr->forceFill(['target_context' => json_encode(['submitted_mov_id' => $mov->id, 'submitted_accomplishment' => $mov->accomplishment])])->save();
        Ipcr::create(['employee_id' => $employee->id, 'prepared_by' => $employee->id, 'office_id' => $unit->id,
            'title' => 'Unrated draft', 'success_indicators' => 'Unrated commitment', 'status' => Ipcr::STATUS_DRAFT]);
        $this->actingAs($employee)->get(route('reports.show', ['type' => 'ipcr', 'mode' => 'final']))->assertOk()
            ->assertSee($mov->accomplishment)->assertDontSee('Unrated commitment');

        $action = fn (string $name, string $type, $report) => route('report-workflow.'.$name, [$type, $report]);
        $ratings = ['target_ratings' => [$target->id => ['q' => 4, 'e' => 5, 't' => 3]]];
        $this->actingAs($unitHead)->get(route('upcrs.show', $upcr))->assertOk()->assertSee('Two updates published')->assertDontSee($mov->accomplishment);
        $this->patch($action('submit', 'upcr', $upcr))->assertSessionHasNoErrors();
        $this->actingAs($divisionHead)->get(route('upcrs.show', $upcr))->assertOk()->assertSee($mov->accomplishment)->assertSee('Save ratings and approve');
        $this->withoutExceptionHandling();
        $this->patch($action('approve', 'upcr', $upcr), $ratings)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($upcr->fresh()->isApproved());
        $this->patch($action('submit', 'dpcr', $dpcr))->assertSessionHasNoErrors();
        $this->actingAs($director)->get(route('dpcrs.show', $dpcr))->assertOk()->assertSee($mov->accomplishment)->assertSee('updates.png');
        $this->assertStringContainsString('/Subtype /Image', $this->actingAs($divisionHead)->get(route('reports.pdf', 'dpcr'))->assertOk()->getContent());
        $this->assertStringContainsString('word/media/mov-'.$mov->id.'.', $this->get(route('reports.word', 'dpcr'))->assertOk()->getContent());
        $this->actingAs($director)->patch($action('return', 'dpcr', $dpcr), ['correction_type' => 'mov', 'remarks' => 'Attach the signed publication log.', 'revision_ipcr_id' => $ipcr->id])->assertSessionHasNoErrors();
        $this->assertSame(Dpcr::STATUS_RETURNED, $dpcr->fresh()->status);
        $this->assertSame(Upcr::STATUS_RETURNED, $upcr->fresh()->status);
        $this->assertSame(Ipcr::STATUS_RETURNED, $ipcr->fresh()->status);
        $this->assertNull($target->assignedEmployees()->first()->pivot->completed_at);
    }

    public function test_campus_opcr_uses_only_approved_direct_reports_and_keeps_campus_progress_visible(): void
    {
        $this->seed(RoleSeeder::class);
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test']);
        $cycle = EvaluationCycle::create(['year' => 2026, 'semester' => EvaluationCycle::SECOND_SEMESTER, 'status' => 'open']);
        $campus = Office::factory()->create(['campus' => 6]);
        $division = Office::factory()->create(['campus' => 6, 'parent_office_id' => $campus->id]);
        $unit = Office::factory()->create(['campus' => 6, 'parent_office_id' => $campus->id]);
        $nested = Office::factory()->create(['campus' => 6, 'parent_office_id' => $division->id]);
        $director = User::factory()->create(['office_id' => $campus->id])->assignRole('Campus Director');
        $otherDirector = User::factory()->create()->assignRole('Campus Director');
        $staff = User::factory()->create(['office_id' => $nested->id]);
        $opcr = Opcr::factoryLike()->create(['office' => $campus, 'evaluation_cycle' => $cycle, 'status' => Opcr::STATUS_APPROVED, 'prepared_by_user' => $director]);
        $dpcr = Dpcr::factoryLike()->create(['opcr' => $opcr, 'status' => Dpcr::STATUS_APPROVED, 'success_indicators' => 'Publish 2 bulletins']);
        $dpcr->update(['office_id' => $division->id]);
        $upcr = Upcr::create(['opcr_id' => $opcr->id, 'office_id' => $unit->id, 'employee_id' => $staff->id, 'prepared_by' => $staff->id,
            'title' => 'Direct UPCR', 'status' => Upcr::STATUS_APPROVED, 'success_indicators' => 'Hold 3 workshops']);
        $nestedUpcr = Upcr::factoryLike()->create(['dpcr' => $dpcr, 'status' => Upcr::STATUS_APPROVED, 'success_indicators' => 'Nested-only source']);
        $nestedUpcr->update(['office_id' => $nested->id]);
        Ipcr::create(['upcr_id' => $nestedUpcr->id, 'office_id' => $nested->id, 'employee_id' => $staff->id, 'prepared_by' => $staff->id,
            'title' => 'Staff commitments', 'status' => Ipcr::STATUS_RETURNED]);
        $wording = ['strategic_program' => null, 'program_outcome' => null, 'success_indicators' => 'The campus coordinates public information and training.',
            'target_wording' => ['dpcr-'.$dpcr->id => 'The campus will publish 2 bulletins.', 'upcr-'.$upcr->id => 'The campus will hold 3 workshops.']];
        Http::fake(['api.openai.com/*' => Http::response(['status' => 'completed', 'output' => [
            ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($wording)]]],
        ]])]);

        $action = route('opcrs.campus-wording', $opcr);
        $this->actingAs($otherDirector)->post($action)->assertForbidden();
        $this->actingAs($director)->from(route('opcrs.show', $opcr))->post($action)->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => str_contains($request->body(), 'Publish 2 bulletins')
            && str_contains($request->body(), 'Hold 3 workshops') && ! str_contains($request->body(), 'Nested-only source'));
        $this->get(route('opcrs.show', $opcr))->assertOk()->assertSee('Campus PCR progress')
            ->assertSee('The campus will publish 2 bulletins.')->assertSee('The campus will hold 3 workshops.');
        $this->get(route('reports.show', 'opcr'))->assertOk()->assertSee('The campus will hold 3 workshops.');
        $progress = app(\App\Services\CampusPcrOverview::class)->progress($opcr);
        $this->assertSame(1, $progress['DPCR']['approved']);
        $this->assertSame(2, $progress['UPCR']['approved']);
        $this->assertSame(1, $progress['IPCR']['returned']);
        $this->assertTrue($opcr->fresh()->isApproved());
    }
}
