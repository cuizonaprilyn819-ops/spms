<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssignmentApproval
{
    public function __construct(private CommitmentPlanning $planning) {}

    public function plansForDocument(\App\Models\TargetDocument $document): \Illuminate\Database\Eloquent\Builder
    {
        return CommitmentPlan::whereIn('id', \App\Models\PerformanceTarget::select('commitment_plan_id')
            ->whereIn('root_target_id', $document->drafts()->whereNotNull('performance_target_id')->select('performance_target_id'))
            ->whereColumn('performance_targets.plan_revision', 'commitment_plans.revision'));
    }

    public function publishDocument(\App\Models\TargetDocument $document, User $actor): void
    {
        DB::transaction(function () use ($document, $actor) {
            $plans = $this->plansForDocument($document)->get()
                ->sortBy(fn ($plan) => ['opcr' => 0, 'dpcr' => 1, 'upcr' => 2, 'ipcr' => 3][$plan->level]);
            abort_if($plans->isEmpty(), 422, 'This document has no assigned commitments.');
            foreach ($plans as $plan) {
                $this->planning->lockRoot($plan);
                abort_unless($actor->hasAnyRole(['Administrator', 'Planning Officer']) && $this->planning->organization->canPrepare($actor, $plan), 403);
                abort_unless($plan->cycle->isOpen(), 422, 'This evaluation period is closed.');
                abort_unless($plan->report->status === 'draft', 422, 'A performance report is already under review or archived.');
                if ($plan->isPlannerAssigned() && $plan->state === 'approved') {
                    abort_if($plan->targets()->where('needs_reconciliation', true)->exists(), 422, 'Reconcile the changed source before publishing.');
                    continue;
                }
                $this->openForAssignment($plan, $actor);
                $this->publish($plan, $actor);
            }
        });
    }

    // Only an authorized assignment transaction may append to this approval mode.
    public function openForAssignment(CommitmentPlan $plan, User $actor, ?DocumentCascade $cascade = null): void
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        $this->authorizeAssignment($plan, $actor, $cascade);
        $plan->refresh();
        $report = $plan->report->newQuery()->whereKey($plan->report_id)->lockForUpdate()->firstOrFail();
        $plan->setRelation('report', $report);
        abort_unless($report->status === 'draft', 422, 'This performance report is already under review or archived.');
        abort_if($plan->openAmendment(), 422, 'Resolve the pending amendment before adding targets to this plan.');
        abort_if($plan->approved_revision !== null && $plan->revision !== $plan->approved_revision, 422, 'Complete the pending amendment before assigning additional targets.');
        if (! $plan->isPlannerAssigned() && $plan->targets()->exists()) {
            $roots = $plan->targets()->pluck('root_target_id')->unique();
            abort_unless(\App\Models\TargetDocumentDraft::whereIn('performance_target_id', $roots)->distinct()->count('performance_target_id') === $roots->count(),
                422, 'Existing manually prepared commitments need their original review before using document assignment approval.');
        }
        if ($plan->state === 'approved' && $plan->isPlannerAssigned()) {
            $plan->update(['state' => 'draft']);
        }
        $this->planning->writable($plan);
    }

    private function authorizeAssignment(CommitmentPlan $plan, User $actor, ?DocumentCascade $cascade): void
    {
        if ($cascade?->delegatingPlanId) {
            abort_unless($plan->level === 'ipcr' && $plan->parent_id === $cascade->delegatingPlanId
                && $plan->employee_id !== $actor->id, 403);
        }
        abort_unless($cascade ? $cascade->allows($actor, $plan->cycle, $plan->office)
            : ($actor->hasAnyRole(['Administrator', 'Planning Officer']) && $this->planning->organization->canPrepare($actor, $plan)), 403);
    }

    public function publish(CommitmentPlan $plan, User $actor, ?DocumentCascade $cascade = null): void
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        $this->authorizeAssignment($plan, $actor, $cascade);
        $this->planning->writable($plan);
        $lines = $plan->targets()->get();
        if ($lines->isEmpty() || $lines->sum('weight') > 100.001 || $lines->contains('needs_reconciliation', true)) {
            throw ValidationException::withMessages(['assignment' => 'Review target weights and reconcile changed commitments before assignment approval.']);
        }
        foreach ($lines as $line) {
            if (! $line->parent_target_id) {
                continue;
            }
            $parent = $line->parentTarget;
            abort_unless($parent && $parent->plan->state === 'approved'
                && $parent->plan_revision === $parent->plan->revision
                && $line->source_revision === $parent->plan_revision
                && $this->planning->eligible($parent, $plan), 422, 'The parent target or eligibility needs reconciliation.');
            if ($line->measurement === 'count') {
                app(GuidedTargetPlanning::class)->assertDepartmentShare($parent, $plan, (float) $line->quantity);
                $this->planning->allocation->assertAvailable((float) $parent->quantity,
                    $this->planning->used($parent, $plan->id), (float) $line->quantity);
                $driver = DB::table('planning_drivers')->where('performance_target_id', $parent->id)
                    ->where('office_id', $plan->office_id)->where('employee_id', $plan->employee_id)->whereDate('valid_until', '>=', today())->first();
                abort_if($driver?->capacity !== null && $line->quantity > $driver->capacity, 422, 'The allocation exceeds the recorded capacity.');
            }
        }
        [$method, $event] = match (true) {
            (bool) $cascade?->delegatingPlanId => ['office_head_assignment', 'Assignment approved by Office Head'],
            $cascade && $actor->hasRole('Campus Director') => ['campus_director_assignment', 'Assignment approved by Campus Director'],
            default => ['planning_officer_assignment', 'Assignment approved by Planning Officer'],
        };
        $plan->update(['state' => 'approved', 'approved_at' => now(), 'approved_revision' => $plan->revision,
            'approval_method' => $method, 'assignment_approved_by' => $actor->id]);
        if ($plan->employee_id) {
            // The employee owns preparation of the performance report; the audit identifies the assigning officer.
            $plan->report->update(['prepared_by' => $plan->employee_id]);
        }
        $plan->unsetRelation('targets');
        $this->planning->project($plan);
        $this->planning->event($plan, $actor, $event, [
            'target_ids' => $lines->modelKeys(), 'employee_acceptance_required' => (bool) $plan->employee_id,
            'approval_scope' => 'Commitments only; no external signatures, MOV validation, ratings or final performance approval recorded.',
        ]);
    }
}
