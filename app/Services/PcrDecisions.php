<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\Evaluation;
use App\Models\Ipcr;
use App\Models\PerformanceTarget;
use App\Models\PlanningEvent;
use Illuminate\Support\Collection;

/** A commitment approval is never a final performance decision. */
class PcrDecisions
{
    public const APPROVED = 'Target performance approved and rated';

    public const RATED = 'Performance rating recorded';

    public const RETURNED = 'Target approvals reopened for correction';

    public function latest(CommitmentPlan $plan): Collection
    {
        $lastReturn = $plan->events()->where('action', self::RETURNED)->value('id') ?? 0;

        return $plan->events()->where('id', '>', $lastReturn)->whereIn('action', [self::APPROVED, self::RATED])
            ->get(['id', 'action', 'data', 'actor_id'])->unique('data.target_id')->keyBy('data.target_id');
    }

    public function fingerprint(PerformanceTarget $target, Evaluation $score, array $summary): string
    {
        return hash('sha256', json_encode([
            $target->only(['id', 'plan_revision', 'target', 'success_indicator', 'weight', 'quantity', 'unit', 'deadline', 'standards']),
            $score->only(['id', 'employee_id', 'rated_by', 'quality_rating', 'efficiency_rating', 'timeliness_rating', 'remarks', 'rating', 'computed_rating']),
            $summary['outputs']->map(fn ($out) => $out->only(['id', 'validated_by', 'validated_at', 'quantity',
                'numerator', 'denominator', 'submission_mode', 'evidence', 'details']))->values()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    public function qualifies(object $report, PerformanceTarget $target, ?array $summary, ?PlanningEvent $decision): bool
    {
        $evaluation = $target->evaluations->sortByDesc('created_at')->first();
        if ($target->needs_reconciliation || $evaluation?->rating === null) {
            return false;
        }
        if ($report instanceof Ipcr && $evaluation->employee_id !== $report->employee_id) {
            return false;
        }
        $plan = $report->commitmentPlan;
        if (! $plan) {
            return $report->isApproved() && ! $target->commitment_plan_id;
        }
        if ($plan->state !== 'approved' || $plan->revision !== $target->plan_revision
            || $summary['outputs']->whereNull('validated_at')->isNotEmpty()) {
            return false;
        }
        if ($report->isApproved()) {
            return true;
        }
        if (! $plan->isPlannerAssigned() || ! $plan->agreed_at || $evaluation->employee_id !== $plan->responsibleUserId()) {
            return false;
        }

        return $decision?->action === self::APPROVED && $report->status !== 'returned'
            && $decision->actor_id === $evaluation->rated_by
            && $decision->actor_id === $plan->reviewer_id
            && hash_equals($decision->data['fingerprint'] ?? '', $this->fingerprint($target, $evaluation, $summary));
    }
}
