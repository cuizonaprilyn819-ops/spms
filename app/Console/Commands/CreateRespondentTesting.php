<?php

namespace App\Console\Commands;

use App\Models\Campus;
use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\PlanningGrant;
use App\Models\User;
use App\Services\CommitmentPlanning;
use App\Services\GuidedTargetPlanning;
use App\Services\PlanningOrganization;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CreateRespondentTesting extends Command
{
    protected $signature = 'spms:create-respondent-testing {--year=2027 : Unused first-semester testing year} {--handout=respondent-testing-accounts.json : Private JSON filename inside tmp} {--survey : Use the isolated Railway survey SQLite installation} {--reuse-empty-period : Activate an existing closed period only when it has no records}';

    protected $description = 'Create synthetic respondent accounts, verified sample offices and an unapproved OPCR draft.';

    public function handle(CommitmentPlanning $planning, GuidedTargetPlanning $guided, PlanningOrganization $organization): int
    {
        $survey = $this->option('survey') && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === '/data/survey.sqlite';
        if (! app()->environment(['local', 'testing']) && ! $survey) {
            $this->error('Use a local/test installation or explicitly select the isolated Railway survey database.');

            return self::FAILURE;
        }
        $year = filter_var($this->option('year'), FILTER_VALIDATE_INT);
        if (! $year || $year < 2000 || $year > 2100) {
            $this->error('Choose a testing year between 2000 and 2100.');

            return self::FAILURE;
        }
        if (! Schema::hasColumn('evaluation_cycles', 'planning_root_level')) {
            $this->error('Apply the existing campus planning root migration before creating the testing scenario.');

            return self::FAILURE;
        }
        $filename = (string) $this->option('handout');
        if (! preg_match('/\A[a-zA-Z0-9_-]+\.json\z/', $filename)) {
            $this->error('Choose a simple JSON filename for the private handout inside tmp.');

            return self::FAILURE;
        }
        $path = base_path('tmp/'.$filename);
        if (is_file($path)) {
            $this->error('The private account handout already exists. Keep it for the existing test run.');

            return self::FAILURE;
        }
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        // Reserve the private handout before creating any accounts.
        $handout = fopen($path, 'x');
        if (! $handout) {
            $this->error('Cannot reserve the private account handout.');

            return self::FAILURE;
        }
        try {
            $result = DB::transaction(function () use ($year, $planning, $guided, $organization, $handout) {
                $existingCycle = EvaluationCycle::where('year', $year)->where('semester', EvaluationCycle::FIRST_SEMESTER)->lockForUpdate()->first();
                if ($existingCycle) {
                    if (! $this->option('reuse-empty-period') || $existingCycle->isOpen() || $existingCycle->planning_enabled) {
                        throw new \RuntimeException('The requested period already exists. Use an unused period or explicitly select an empty closed period.');
                    }
                    foreach (['opcrs', 'office_targets', 'target_documents', 'commitment_plans', 'target_proposals', 'historical_pcrs'] as $table) {
                        if (DB::table($table)->where('evaluation_cycle_id', $existingCycle->id)->exists()) {
                            throw new \RuntimeException('The requested period contains records and cannot be reused for sample setup.');
                        }
                    }
                }
                if (Campus::where('code', 'RESP-TEST')->exists()
                    || Office::where('code', 'like', 'RESP-%')->exists()
                    || User::where('email', 'like', '%@respondents.spms.test')->exists()) {
                    throw new \RuntimeException('Sample identifiers or the requested period already exist. Existing records were preserved.');
                }
                (new RoleSeeder)->run();
                $campus = Campus::create(['name' => 'SAMPLE Respondent Testing Campus', 'code' => 'RESP-TEST', 'is_active' => true]);
                $offices = [];
                foreach ([['campus', 'office', null], ['division', 'division', 'campus'], ['unit', 'unit', 'division'],
                    ['hr', 'unit', 'division'], ['planning', 'unit', 'division']] as [$key, $level, $parent]) {
                    $offices[$key] = Office::create(['name' => 'SAMPLE '.ucfirst($key).' Office', 'code' => 'RESP-'.strtoupper($key),
                        'campus' => config('hinunangan.campus_id'), 'campus_id' => $campus->id, 'organization_scope' => 'campus',
                        'planning_level' => $level, 'parent_office_id' => $parent ? $offices[$parent]->id : null,
                        'mandate' => 'Synthetic testing only. Prepare training sessions, service requests and monitoring reports.', 'is_active' => true]);
                }
                $people = [];
                $credentials = [];
                foreach ([['admin', 'Administrator', 'campus'], ['planner', 'Planning Officer', 'planning'],
                    ['hr', 'HR', 'hr'], ['director', 'Campus Director', 'campus'], ['division-head', 'Division Head', 'division'],
                    ['unit-head', 'Unit Head', 'unit'], ['employee', 'Employee', 'unit']] as [$key, $role, $office]) {
                    $password = Str::lower(Str::random(12));
                    $person = new User;
                    $person->forceFill(['name' => 'SAMPLE '.$role, 'email' => $key.'@respondents.spms.test',
                        'office_id' => $offices[$office]->id, 'planning_duties' => 'Synthetic testing duties. Prepare training sessions, process service requests and write monitoring reports.',
                        'password' => $password, 'email_verified_at' => now(), 'is_demo' => true])->save();
                    $person->assignRole($role);
                    $people[$key] = $person;
                    $credentials[] = ['role' => $role, 'email' => $person->email, 'password' => $password, 'office' => $offices[$office]->name];
                }
                foreach (['campus' => ['director', 'planner'], 'division' => ['division-head', 'director'],
                    'unit' => ['unit-head', 'division-head'], 'hr' => ['hr', 'division-head'],
                    'planning' => ['planner', 'division-head']] as $key => [$head, $reviewer]) {
                    $offices[$key]->update(['head_id' => $people[$head]->id, 'planning_reviewer_id' => $people[$reviewer]->id, 'hierarchy_verified_at' => now()]);
                    $organization->verify($offices[$key]->fresh());
                }
                PlanningGrant::create(['user_id' => $people['planner']->id, 'scope' => 'campus', 'campus_id' => $campus->id,
                    'reason' => 'Synthetic respondent testing campus planning access.', 'granted_by' => $people['admin']->id]);
                $cycle = $existingCycle ?? new EvaluationCycle;
                $cycle->fill(['year' => $year, 'semester' => EvaluationCycle::FIRST_SEMESTER,
                    'status' => 'open', 'opened_at' => now(), 'planning_enabled' => true, 'multi_campus_enabled' => true,
                    'planning_root_level' => 'campus', 'planning_readiness' => 'SYNTHETIC respondent testing only. All five sample office hierarchies, mandates, heads, separate reviewers and sample duties verified by the setup command.'])->save();
                $plan = $planning->createPlan($people['director'], $cycle, $offices['campus']->fresh(), 'opcr', null);
                foreach ([['Deliver sample training sessions', 4, 'sessions', 40], ['Process sample service requests', 12, 'requests', 30],
                    ['Prepare sample monitoring reports', 2, 'reports', 30]] as [$title, $quantity, $unit, $weight]) {
                    $planning->addTarget($plan, $people['director'], $guided->normalize($plan, [
                        'target' => 'SAMPLE '.$title, 'success_indicator' => "Complete {$quantity} {$unit} with dated supporting records by June 30, {$year}.",
                        'measurement' => 'count', 'quantity' => $quantity, 'unit' => $unit, 'whole_numbers' => true,
                        'weight' => $weight, 'deadline' => $year.'-06-30', 'standards' => 'Dated sample evidence with a unique reference for each completed output.',
                        'source_evidence' => 'Synthetic respondent testing scenario. No institutional approval or accomplishment is asserted.',
                        'coverage' => 'campus', 'campus_ids' => [$campus->id], 'recipient_ids' => [$offices['division']->id],
                        'quantity_basis' => 'total', 'matching_reason' => 'Sample division mandate includes these three testing activities.',
                    ]));
                }

                $result = ['period' => $cycle->label, 'plan_id' => $plan->id, 'plan_url' => route('planning.show', $plan), 'accounts' => $credentials];
                $json = json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                if (fwrite($handout, $json) !== strlen($json) || ! fflush($handout)) {
                    throw new \RuntimeException('Cannot save the private login handout. Sample database changes were rolled back.');
                }

                return $result;
            });
            fclose($handout);
        } catch (\Throwable $exception) {
            fclose($handout);
            unlink($path);
            throw $exception;
        }
        $this->info('Created 7 testing accounts, 5 sample offices and 3 draft OPCR targets.');
        $this->line('Private login handout: '.$path);
        $this->line('Period: '.$result['period']);
        $this->line('Start with the Campus Director, then the Planning Officer for commitment review.');

        return self::SUCCESS;
    }
}
