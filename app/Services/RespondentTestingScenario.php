<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\Office;
use App\Models\PerformanceTarget;
use App\Models\PlanningEvent;
use App\Models\TargetDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class RespondentTestingScenario
{
    public function __construct(private CommitmentPlanning $planning) {}

    public function prepare(string $sourcePdf, string $approvalPdf): CommitmentPlan
    {
        $people = [];
        foreach (['admin' => 'Administrator', 'planner' => 'Planning Officer', 'hr' => 'HR', 'director' => 'Campus Director',
            'division-head' => 'Division Head', 'unit-head' => 'Unit Head', 'employee' => 'Employee'] as $key => $role) {
            $person = User::where('email', $key.'@respondents.spms.test')->sole();
            if (! $person->is_demo || ! $person->hasRole($role)) {
                throw new \RuntimeException('Use the seven verified synthetic respondent accounts.');
            }
            $people[$key] = $person;
        }
        $campus = Office::where('code', 'RESP-CAMPUS')->sole();
        $root = CommitmentPlan::where('office_id', $campus->id)->where('level', 'opcr')->sole();
        if (PlanningEvent::where('commitment_plan_id', $root->id)->where('action', 'Sample respondent scenario prepared')->exists()) {
            return $root;
        }
        if ($root->state !== 'draft' || $root->revision !== 1 || $root->approved_revision !== null
            || $root->targets()->count() !== 3 || CommitmentPlan::where('parent_id', $root->id)->exists()) {
            throw new \RuntimeException('The initial sample OPCR has already changed. Existing respondent work was preserved.');
        }
        $paths = [];
        $assistanceEnabled = config('spms.target_assistance.enabled');
        config(['spms.target_assistance.enabled' => false]);
        try {
            return DB::transaction(function () use ($people, $root, $sourcePdf, $approvalPdf, &$paths) {
                $this->planning->lockRoot($root);
                $root->refresh();
                if (PlanningEvent::where('commitment_plan_id', $root->id)->where('action', 'Sample respondent scenario prepared')->exists()) {
                    return $root;
                }
                if ($root->state !== 'draft' || $root->revision !== 1 || $root->approved_revision !== null
                    || CommitmentPlan::where('parent_id', $root->id)->exists()) {
                    throw new \RuntimeException('The sample scenario changed while setup was waiting. Existing work was preserved.');
                }
                $folder = 'respondent-testing/'.$root->id;
                foreach (['planning-source.pdf' => $sourcePdf, 'simulated-approval.pdf' => $approvalPdf] as $name => $bytes) {
                    $path = $folder.'/'.$name;
                    if (Storage::disk('local')->exists($path)) {
                        throw new \RuntimeException('A sample document path already exists. Existing files were preserved.');
                    }
                    $paths[] = $path;
                    if (! Storage::disk('local')->put($path, $bytes)) {
                        throw new \RuntimeException('Could not store the sample PDF.');
                    }
                }
                $source = TargetDocument::create(['created_by' => $people['planner']->id, 'evaluation_cycle_id' => $root->evaluation_cycle_id,
                    'original_name' => 'SAMPLE Respondent Planning Targets.pdf', 'path' => $folder.'/planning-source.pdf',
                    'mime_type' => 'application/pdf', 'content_hash' => hash('sha256', $sourcePdf), 'status' => 'review',
                    'summary' => 'Preloaded synthetic planning document. Three source targets were entered and linked by the test setup, without claiming AI extraction.']);
                $roots = [];
                foreach ($root->targets()->get() as $target) {
                    $roots[$target->unit] = $target;
                    $draft = $source->drafts()->create(['proposal' => ['title' => $target->target, 'success_indicator' => $target->success_indicator,
                        'target_value' => (float) $target->quantity, 'unit_of_measure' => $target->unit, 'weight' => (float) $target->weight,
                        'deadline' => $target->deadline, 'source_excerpt' => 'Synthetic planning target: '.$target->target,
                        'classification_reason' => 'Reviewed synthetic testing fixture', 'suggested_offices' => [], 'cd_only' => false]]);
                    $draft->forceFill(['performance_target_id' => $target->id])->save();
                }
                foreach (['sessions', 'requests', 'reports'] as $unit) {
                    if (! isset($roots[$unit])) {
                        throw new \RuntimeException('The original three sample target measures are required.');
                    }
                }
                $external = ['pmt_reviewer' => 'SIMULATED PMT - system testing only',
                    'university_approver' => 'SIMULATED approver - system testing only', 'approved_on' => today()->toDateString(),
                    'evidence' => $folder.'/simulated-approval.pdf', 'synthetic_testing_fixture' => true];
                $this->approve($root, $people['director'], $external);
                $division = $this->officePlan($people['division-head'], 'dpcr', $root, [
                    [$roots['sessions'], 4, 40], [$roots['requests'], 10, 30], [$roots['reports'], 2, 30],
                ], $external);
                $divisionTargets = $division->targets()->get()->keyBy('unit');
                $unit = $this->officePlan($people['unit-head'], 'upcr', $division, [
                    [$divisionTargets['sessions'], 3, 70], [$divisionTargets['reports'], 1, 30],
                ], $external);
                $hr = $this->officePlan($people['hr'], 'upcr', $division, [
                    [$divisionTargets['sessions'], 1, 20], [$divisionTargets['requests'], 8, 80],
                ], $external);
                $planner = $this->officePlan($people['planner'], 'upcr', $division, [[$divisionTargets['reports'], 1, 100]], $external);
                $unitTargets = $unit->targets()->get()->keyBy('unit');
                $hrTargets = $hr->targets()->get()->keyBy('unit');
                $this->individual($people['employee'], $unit, [[$unitTargets['sessions'], 2, 100, 'Conduct 2 sample training sessions and prepare attendance records']]);
                $this->individual($people['unit-head'], $unit, [
                    [$unitTargets['sessions'], 1, 70, 'Coordinate 1 separate sample training session'],
                    [$unitTargets['reports'], 1, 30, 'Prepare 1 sample unit monitoring report'],
                ]);
                $this->individual($people['hr'], $hr, [
                    [$hrTargets['sessions'], 1, 20, 'Facilitate 1 sample employee orientation session'],
                    [$hrTargets['requests'], 8, 80, 'Process 8 sample personnel service requests'],
                ]);
                $this->individual($people['planner'], $planner, [[$planner->targets()->sole(), 1, 100, 'Consolidate 1 sample campus monitoring report']]);
                $this->individual($people['division-head'], $division, [[$divisionTargets['requests'], 2, 100, 'Resolve 2 separate sample division service requests']]);
                $this->individual($people['director'], $root, [[$roots['requests'], 2, 100, 'Resolve 2 separate sample campus service requests']], $people['admin']);
                $this->planning->event($root, $people['admin'], 'Sample respondent scenario prepared', [
                    'synthetic_testing_fixture' => true, 'document_id' => $source->id,
                    'note' => 'Organizational commitments use simulated test approval evidence without running AI target-assistance scans. Six personnel IPCRs remain drafts for respondent agreement and review. No accomplishments, AI findings or ratings were seeded.',
                ]);

                return $root;
            });
        } catch (\Throwable $exception) {
            foreach ($paths as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        } finally {
            config(['spms.target_assistance.enabled' => $assistanceEnabled]);
        }
    }

    private function eligibility(PerformanceTarget $source, Office $office, ?User $person = null): void
    {
        DB::table('target_eligibilities')->updateOrInsert([
            'performance_target_id' => $source->id, 'office_id' => $office->id, 'employee_id' => $person?->id,
        ], ['reason' => 'Synthetic respondent scenario allocation from the sample planning document.',
            'confirmed_by' => $source->plan->office->head_id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function officePlan(User $head, string $level, CommitmentPlan $parent, array $lines, array $external): CommitmentPlan
    {
        $plan = $this->planning->createPlan($head, $parent->cycle, $head->office, $level, $parent);
        foreach ($lines as [$source, $quantity, $weight]) {
            $this->eligibility($source, $head->office);
            $this->planning->addTarget($plan, $head, ['target' => $source->target, 'quantity' => $quantity,
                'weight' => $weight, 'override_reason' => 'Synthetic scenario uses documented manual sample shares.'], $source);
        }
        $this->approve($plan, $head, $external);

        return $plan->fresh();
    }

    private function individual(User $person, CommitmentPlan $parent, array $lines, ?User $reviewer = null): void
    {
        $plan = $this->planning->createPlan($person, $parent->cycle, $person->office, 'ipcr', $parent, $person,
            'Synthetic testing: the office head records personal deliverables beneath the commitment at their actual office level.');
        if ($reviewer) {
            $plan->update(['reviewer_id' => $reviewer->id]);
            $this->planning->event($plan, $reviewer, 'Sample personal reviewer assigned', [
                'synthetic_testing_fixture' => true, 'note' => 'Administrator reviews the sample director IPCR so commitment review, output validation and final performance review have an independent authorized reviewer.',
            ]);
        }
        foreach ($lines as [$source, $quantity, $weight, $wording]) {
            $this->eligibility($source, $person->office, $person);
            $this->planning->addTarget($plan, $person, ['target' => 'SAMPLE '.$wording, 'quantity' => $quantity,
                'weight' => $weight, 'override_reason' => 'Distinct personal sample outputs. Do not count another person\'s output again.'], $source);
        }
    }

    private function approve(CommitmentPlan $plan, User $preparer, array $external): void
    {
        $this->planning->submit($plan, $preparer);
        $this->planning->approve($plan->fresh(), $plan->reviewer, $external);
        $plan->refresh();
    }
}
