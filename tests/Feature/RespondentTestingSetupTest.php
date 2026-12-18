<?php

namespace Tests\Feature;

use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class RespondentTestingSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_setup_creates_usable_roles_and_draft_targets_and_refuses_to_overwrite_a_run(): void
    {
        $this->seed(RoleSeeder::class);
        User::factory()->create()->assignRole('Administrator');
        $filename = 'respondent-qa-'.Str::uuid().'.json';
        $path = base_path('tmp/'.$filename);
        try {
            $this->artisan('spms:create-respondent-testing', ['--handout' => $filename])->assertSuccessful();
            $handout = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $this->assertCount(6, $handout['accounts']);
            $this->assertEqualsCanonicalizing(['HR', 'Campus Director', 'Employee', 'Planning Officer', 'Unit Head', 'Division Head'], array_column($handout['accounts'], 'role'));
            $this->assertFalse(User::role('HR Head')->exists());
            $this->assertSame(1, User::role('HR')->count());
            $this->assertSame(5, Office::count());
            $hr = User::role('HR')->sole();
            $this->assertTrue($hr->canPrepareOrganizationalReport('upcr'));
            $this->assertTrue($hr->canProposeEmployeeTarget());
            foreach ($handout['accounts'] as $account) {
                $user = User::where('email', $account['email'])->sole();
                $this->assertTrue($user->is_demo);
                $this->assertTrue($user->hasRole($account['role']));
                $this->assertTrue(Hash::check($account['password'], $user->password));
            }
            $plan = CommitmentPlan::sole();
            $this->assertSame('draft', $plan->state);
            $this->assertSame(3, $plan->targets()->count());
            $this->assertEquals(100, $plan->targets()->sum('weight'));
            $this->assertNull($plan->approved_at);
            $this->assertTrue(EvaluationCycle::sole()->planning_enabled);
            $this->artisan('spms:create-respondent-testing', ['--handout' => $filename])->assertFailed();
            $this->assertSame(7, User::count());
            $this->assertSame($handout, json_decode(file_get_contents($path), true));
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
