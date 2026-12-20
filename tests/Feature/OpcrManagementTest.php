<?php

namespace Tests\Feature;

use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\Opcr;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OpcrManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_campus_director_prepares_opcr_and_ipcr_and_cannot_prepare_dpcr_or_upcr(): void
    {
        $this->seed(RoleSeeder::class);
        $office = Office::factory()->create(['campus' => 6, 'is_active' => true]);
        $user = User::factory()->create(['office_id' => $office->id])->assignRole('Campus Director');
        $cycle = EvaluationCycle::create(['year' => 2026, 'semester' => EvaluationCycle::SECOND_SEMESTER, 'status' => 'open']);
        $this->actingAs($user)->get(route('opcrs.create'))->assertOk();
        $this->get(route('reports.index'))->assertOk()->assertSee('Prepare OPCR')->assertSee('Prepare IPCR')->assertDontSee('Prepare DPCR')->assertDontSee('Prepare UPCR');
        $this->assertSame(['ipcr', 'opcr'], app(\App\Services\PcrCompliance::class)->requiredReports($user));
        foreach (['dpcrs','upcrs'] as $resource) {
            $this->get(route($resource.'.create'))->assertForbidden();
            $this->post(route($resource.'.store'), [])->assertForbidden();
        }
        $this->post(route('opcrs.store'), ['office_id' => $office->id, 'evaluation_cycle_id' => $cycle->id, 'title' => 'Campus OPCR'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($user->id, Opcr::sole()->prepared_by);
        $other = Office::factory()->create(['campus' => 6, 'is_active' => true]);
        $this->post(route('opcrs.store'), ['office_id' => $other->id, 'evaluation_cycle_id' => $cycle->id, 'title' => 'Another office'])->assertForbidden();
    }

    public function test_director_report_without_a_plan_finishes_on_internal_review_with_verified_mov(): void
    {
        $this->seed(RoleSeeder::class);
        \Illuminate\Support\Facades\Storage::fake('public');
        $office = Office::factory()->activeForCampus()->create();
        $director = User::factory()->create(['office_id' => $office->id])->assignRole('Campus Director');
        $planner = User::factory()->create()->assignRole('Planning Officer');
        $office->update(['head_id' => $director->id, 'planning_reviewer_id' => $planner->id]);
        $opcr = Opcr::factoryLike()->create(['office' => $office, 'prepared_by_user' => $director]);
        $target = \App\Models\PerformanceTarget::factoryLike()->create(['targetable' => $opcr, 'weight' => 100]);
        $submit = route('report-workflow.submit', ['opcr', $opcr]);
        $this->actingAs($director)->patch($submit)->assertSessionHasErrors('mov');
        \Illuminate\Support\Facades\Storage::disk('public')->put('proof.pdf', '%PDF fixture');
        $mov = $target->movs()->create(['uploaded_by' => $director->id, 'title' => 'MOV', 'file_path' => 'proof.pdf',
            'original_name' => 'proof.pdf', 'mime_type' => 'application/pdf', 'extension' => 'pdf', 'file_size' => 12]);
        $mov->analysis()->create(['status' => 'completed', 'findings' => ['supported' => true, 'satisfies_target' => true]]);
        $this->patch($submit)->assertSessionHasNoErrors()->assertRedirect();
        $scores = ['target_ratings' => [$target->id => ['q' => 5, 'e' => 4, 't' => 3]]];
        $rate = route('opcrs.review', $opcr);
        $this->actingAs(User::factory()->create()->assignRole('Planning Officer'))->patch($rate, $scores)->assertForbidden();
        $this->actingAs($planner)->get(route('opcrs.show', $opcr))->assertOk()->assertSee('Save review and ratings')->assertDontSee('Approved By');
        $this->patch(route('report-workflow.approve', ['opcr', $opcr]))->assertForbidden();
        $this->patch($rate, [])->assertSessionHasErrors('target_ratings');
        $this->patch($rate, $scores)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('finalized', $opcr->fresh()->status);
        $this->assertNull($opcr->fresh()->approved_by);
        $this->actingAs($director)->post(route('opcrs.campus-wording', $opcr))->assertForbidden();
        $this->assertSame($planner->id, $target->evaluations()->sole()->rated_by);
        $this->actingAs($director)->get(route('reports.finished', ['opcr', $opcr]))->assertOk()->assertSee('4.00')->assertDontSee('Approved By');
    }

    public function test_users_can_view_opcrs(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('HR');
        $opcr = Opcr::factoryLike()->create();

        $response = $this
            ->actingAs($user)
            ->get(route('opcrs.show', $opcr));

        $response->assertOk();
        $response->assertSee($opcr->title);
    }

    public function test_campus_directors_can_approve_opcrs_only_for_direct_child_offices(): void
    {
        $this->seed(RoleSeeder::class);

        $parent = Office::factory()->activeForCampus()->create();
        $child = Office::factory()->activeForCampus()->create();
        $approver = User::factory()->create(['office_id' => $parent->id]);
        $approver->assignRole('Campus Director');
        $parent->update(['head_id' => $approver->id]);
        $opcr = Opcr::factoryLike()->create(['office' => $child, 'status' => Opcr::STATUS_SUBMITTED]);
        $approve = route('report-workflow.approve', ['type' => 'opcr', 'report' => $opcr->id]);

        $this->actingAs($approver)->patch($approve)->assertForbidden();
        $this->assertSame(Opcr::STATUS_SUBMITTED, $opcr->fresh()->status);

        $child->update(['parent_office_id' => $parent->id]);
        $response = $this
            ->from(route('opcrs.show', $opcr))
            ->patch($approve);

        $response->assertRedirect(route('opcrs.show', $opcr));

        $opcr->refresh();

        $this->assertSame(Opcr::STATUS_APPROVED, $opcr->status);
        $this->assertSame($approver->id, $opcr->approved_by);
        $this->assertNotNull($opcr->approved_at);
    }

    public function test_employees_cannot_approve_opcrs(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('Employee');
        $opcr = Opcr::factoryLike()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('report-workflow.approve', ['type' => 'opcr', 'report' => $opcr->id]));

        $response->assertForbidden();
        $this->assertSame(Opcr::STATUS_DRAFT, $opcr->fresh()->status);
    }

    public function test_opcr_is_unique_per_office_and_period(): void
    {
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('Campus Director');
        $office = Office::factory()->create(['campus' => 6, 'is_active' => true]);
        $user->update(['office_id' => $office->id]);
        $cycle = EvaluationCycle::create([
            'year' => 2025,
            'semester' => EvaluationCycle::FIRST_SEMESTER,
            'status' => EvaluationCycle::STATUS_OPEN,
        ]);

        Opcr::create([
            'evaluation_cycle_id' => $cycle->id,
            'office_id' => $office->id,
            'title' => 'Existing OPCR',
            'status' => Opcr::STATUS_DRAFT,
            'prepared_by' => $user->id,
        ]);

        $response = $this
            ->actingAs($user)
            ->post(route('opcrs.store'), [
                'evaluation_cycle_id' => $cycle->id,
                'office_id' => $office->id,
                'title' => 'Duplicate OPCR',
            ]);

        $response->assertSessionHasErrors('office_id');
        $this->assertDatabaseCount('opcrs', 1);
    }

    public function test_supervisors_only_see_opcrs_for_their_office(): void
    {
        $this->seed(RoleSeeder::class);

        $office = Office::factory()->create();
        $otherOffice = Office::factory()->create();
        $head = User::factory()->create(['office_id' => $office->id]);
        $head->assignRole('Supervisor');
        $assigned = Opcr::factoryLike()->create(['office' => $office, 'title' => 'Assigned Office OPCR']);
        $notAssigned = Opcr::factoryLike()->create([
            'office' => $otherOffice,
            'evaluation_cycle' => $assigned->evaluationCycle,
            'title' => 'Hidden Office OPCR',
        ]);

        $this->actingAs($head)->get(route('opcrs.index'))
            ->assertOk()
            ->assertSee($assigned->title)
            ->assertDontSee($notAssigned->title);

        $this->actingAs($head)->get(route('opcrs.show', $notAssigned))->assertForbidden();
    }
}
