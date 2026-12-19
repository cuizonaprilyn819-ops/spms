<?php

namespace Tests\Feature;

use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\TargetDocument;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TargetDocumentAllocationReviewTest extends TestCase
{
    use RefreshDatabase;

    public static function officeShares(): array
    {
        return [
            'conflicting quantities and percentages' => [[[50, 3], [50, 1]], true],
            'percentages below 100' => [[[40, 2], [40, 2]], true],
            'quantities below source total' => [[[50, 1], [50, 1]], true],
            'missing quantity for one office' => [[[50, 2], [50, null]], true],
            'consistent advisory shares' => [[[75, 3], [25, 1]], false],
            'no supported distribution' => [[[null, null], [null, null]], false],
        ];
    }

    #[DataProvider('officeShares')]
    public function test_source_targets_remain_reviewable_when_advisory_shares_conflict(array $shares, bool $cleared): void
    {
        $this->seed(RoleSeeder::class);
        $planner = User::factory()->create()->assignRole('Planning Officer');
        $this->actingAs($planner);
        config(['spms.ai.enabled' => true, 'spms.ai.api_key' => 'test', 'spms.ai.model' => 'test']);
        $this->mock(\App\Services\PlanningPdfPages::class)->shouldReceive('content')->andReturn([
            ['type' => 'input_text', 'text' => 'Synthetic source: conduct four sessions by June 30, 2027.'],
        ]);
        $cycle = EvaluationCycle::create(['year' => 2027, 'semester' => EvaluationCycle::FIRST_SEMESTER, 'status' => 'open']);
        $document = TargetDocument::create(['created_by' => $planner->id, 'evaluation_cycle_id' => $cycle->id,
            'original_name' => 'plan.pdf', 'path' => 'plan.pdf', 'mime_type' => 'application/pdf']);
        $offices = Office::factory()->count(2)->create(['campus' => config('hinunangan.campus_id'), 'is_active' => true]);
        $suggestions = $offices->map(fn ($office, $index) => ['office_id' => $office->id, 'reason' => 'Sample staff development duties.',
            'allocation_percentage' => $shares[$index][0], 'allocated_target_value' => $shares[$index][1]])->all();
        foreach ($suggestions as &$suggestion) {
            if ($suggestion['allocated_target_value'] === null) {
                unset($suggestion['allocated_target_value']);
            }
        }
        unset($suggestion);
        $proposal = ['title' => 'Conduct training sessions', 'success_indicator' => '4 sessions conducted by June 30, 2027.',
            'source_excerpt' => 'Conduct four sessions.', 'source_layout' => 'other', 'program' => 'Staff development',
            'program_outcome' => 'Documented learning sessions', 'goal_hierarchy' => ['category' => 'Core Functions', 'category_weight' => 100,
                'goal_title' => 'Staff capability', 'goal_weight' => 40, 'objective' => 'Develop staff skills'],
            'target_value' => 4, 'unit_of_measure' => 'sessions', 'weight' => 40, 'weight_reason' => 'Printed source weight',
            'deadline' => '2027-06-30', 'cd_only' => false, 'classification_reason' => 'Staff development commitment', 'suggested_offices' => $suggestions];
        Http::fake(['api.openai.com/*' => Http::response(['status' => 'completed', 'output' => [
            ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['summary' => 'One source target.', 'warnings' => '', 'targets' => [$proposal]])]]],
        ]])]);
        $this->post(route('target-documents.analyze', $document))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('review', $document->fresh()->status);
        $this->assertNull($document->fresh()->error);
        $saved = $document->drafts()->sole()->proposal;
        foreach (['success_indicator', 'target_value', 'unit_of_measure', 'weight', 'deadline', 'goal_hierarchy', 'source_excerpt'] as $field) {
            $this->assertSame($proposal[$field], $saved[$field]);
        }
        foreach ($saved['suggested_offices'] as $index => $suggestion) {
            $this->assertSame($suggestions[$index]['office_id'], $suggestion['office_id']);
            $this->assertSame($cleared ? null : $shares[$index][0], $suggestion['allocation_percentage']);
            $this->assertSame($cleared ? null : $shares[$index][1], $suggestion['allocated_target_value'] ?? null);
        }
        if ($cleared) {
            $this->assertStringContainsString('enter confirmed allocations manually', $document->fresh()->summary);
        }
        $this->assertDatabaseCount('office_targets', 0);
        Http::assertSentCount(1);
    }
}
