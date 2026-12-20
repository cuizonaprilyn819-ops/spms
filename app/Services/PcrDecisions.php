<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\Evaluation;
use App\Models\Ipcr;
use App\Models\Opcr;
use App\Models\PerformanceTarget;
use App\Models\PlanningEvent;
use Illuminate\Support\Collection;

/** A commitment approval is never a final performance decision. */
class PcrDecisions
{
    public const APPROVED = 'Target performance approved and rated';

    public const REVIEWED = 'Campus OPCR target reviewed and rated';

    public const RATED = 'Performance rating recorded';

    public const RETURNED = 'Target approvals reopened for correction';

    public function latest(CommitmentPlan $plan): Collection
    {
        $lastReturn = $plan->events()->where('action', self::RETURNED)->value('id') ?? 0;

        return $plan->events()->where('id', '>', $lastReturn)->whereIn('action', [self::APPROVED, self::REVIEWED, self::RATED])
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

    /** Called inside the root plan and report locks. No external decision is recorded. */
    public function finalizeCampus(Opcr $report): bool
    {
        $plan = $report->commitmentPlan;
        if (!$plan || !$report->internalReviewOnly() || $report->isFinished() || $report->status === 'returned'
            || !$plan->cycle->isOpen() || $plan->state !== 'approved'
            || !$plan->reviewer_id || $plan->reviewer_id === $report->prepared_by
            || $plan->reviewer_id === $plan->responsibleUserId()) {
            return false;
        }

        $targets = $plan->targets()->with('evaluations')->get();
        $events = $this->latest($plan);
        if ($targets->isEmpty() || $targets->count() > $events->count()) return false;

        $summaries = app(CommitmentPlanning::class)->summaries($targets);
        foreach ($targets as $target) {
            $summary = $summaries->get($target->id);
            if (!$this->qualifies($report, $target, $summary, $events->get($target->id))
                || !$this->validatedMov($summary)) return false;
        }
        $lines = $targets->map(fn ($target) => ['target' => $target, 'summary' => $summaries[$target->id]]);
        if (app(ReportEvidence::class)->issues($report, $lines)) return false;

        $this->recordCampusCompletion($report, $plan->reviewer_id);

        return true;
    }

    /** Both review paths hold the report lock and verify evidence and scores first. */
    public function recordCampusCompletion(Opcr $report, int $reviewer): void
    {
        abort_unless($report->internalReviewOnly() && !$report->isFinished()
            && $report->internalReviewer()?->id === $reviewer && $reviewer !== $report->prepared_by, 403);
        $from = $report->status;
        $report->update(['status' => Opcr::STATUS_FINALIZED]);
        $report->statusHistories()->create([
            'from_status' => $from, 'to_status' => Opcr::STATUS_FINALIZED,
            'acted_by' => $reviewer, 'remarks' => 'Automatic after internal review of all targets and validated MOV.',
        ]);
        ($report->office?->head ?? $report->preparedBy)?->notify(new \App\Notifications\ReportWorkflowNotification(
            'OPCR', $report, 'finalized', 'Download the final report in My Reports.'
        ));
    }

    public function validatedMov(array $summary): bool
    {
        return $summary['outputs']->isNotEmpty() && $summary['outputs']->every(fn ($out) =>
            $out->validated_by && $out->validated_at && filled($out->evidence['name'] ?? null) && filled($out->evidence['path'] ?? null));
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
            return $report->isFinished() && ! $target->commitment_plan_id;
        }
        if ($plan->state !== 'approved' || $plan->revision !== $target->plan_revision
            || $summary['outputs']->whereNull('validated_at')->isNotEmpty()) {
            return false;
        }
        if ($report->isFinished()) {
            return true;
        }
        $campus = $report instanceof Opcr && $report->internalReviewOnly();
        if ((! $plan->isPlannerAssigned() && ! $campus) || ($plan->isPlannerAssigned() && ! $plan->agreed_at)
            || $evaluation->employee_id !== $plan->responsibleUserId()) {
            return false;
        }

        return ($decision?->action === self::APPROVED || ($campus && $decision?->action === self::REVIEWED))
            && $report->status !== 'returned'
            && $decision->actor_id === $evaluation->rated_by
            && $decision->actor_id === $plan->reviewer_id
            && hash_equals($decision->data['fingerprint'] ?? '', $this->fingerprint($target, $evaluation, $summary));
    }
}
