<?php

namespace App\Services;

use App\Models\Evaluation;
use App\Models\EvaluationCycle;
use App\Models\Ipcr;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class HrIpcrRating
{
    public const PERSONNEL = ['Employee', 'Supervisor', 'Division Head', 'Unit Head'];

    public function overview(?string $role = null, bool $withProgress = false): array
    {
        abort_unless(auth()->user()?->hasAnyRole(['HR', 'HR Head']), 403);
        $periods = EvaluationCycle::orderByDesc('year')->orderByDesc('semester')->get();
        $current = $periods->where('status', EvaluationCycle::STATUS_OPEN)
            ->sortBy([['opened_at', 'desc'], ['id', 'desc']])->first();
        $period = $periods->find(request()->integer('rating_period')) ?? $current ?? $periods->first();
        $people = User::select('users.id', 'users.name', 'users.office_id')
            ->selectSub(\App\Models\Office::select('name')->whereColumn('offices.id', 'users.office_id'), 'office_name')
            ->whereHas('roles', fn ($q) => $q->whereIn('name', $role ? [$role] : self::PERSONNEL))
            ->orderBy('name')->orderBy('id')->paginate(10, ['*'], 'ratings_page')
            ->withQueryString()->fragment('employee-ratings');
        $scores = [];
        if ($period && $people->isNotEmpty()) {
            // HR receives university-wide final scores only. Report and MOV routes retain their own access checks.
            $reports = Ipcr::withoutGlobalScope('campusPlanningAccess')
                ->where('status', Ipcr::STATUS_APPROVED)->whereIn('employee_id', $people->pluck('id'))
                ->where(fn ($q) => $q->whereHas('commitmentPlan', fn ($p) => $p->where('evaluation_cycle_id', $period->id))
                    ->orWhere(fn ($legacy) => $legacy->whereDoesntHave('commitmentPlan')
                        ->where(fn ($sources) => $sources->whereHas('officeTarget', fn ($t) => $t->withoutGlobalScope('campusPlanningAccess')->where('evaluation_cycle_id', $period->id))
                            ->orWhere(fn ($unit) => $unit->whereNull('office_target_id')->whereHas('upcr', fn ($u) => $u->underOpcr(fn ($o) => $o->where('evaluation_cycle_id', $period->id)))))))
                ->with(['commitmentPlan:id,report_type,report_id,revision', 'performanceTargets.evaluations', 'ratingEvaluation',
                    'officeTarget' => fn ($q) => $q->withoutGlobalScope('campusPlanningAccess')->select('id', 'weight')])
                ->latest('approved_at')->latest('id')->get(['id','employee_id','office_target_id','average_rating']);
            foreach ($reports->groupBy('employee_id') as $id => $group) {
                $parts = $group->whereNotNull('office_target_id')->filter(fn ($r) => $r->average_rating !== null || $this->linkedEvaluation($r)?->rating !== null);
                foreach ($group as $report) {
                    if ($report->office_target_id && ! $parts->contains('id', $report->id)) {
                        continue;
                    }
                    $facts = $this->rating($report, $parts);
                    if ($facts && $facts['kind'] !== 'target') {
                        $scores[$id] = $facts['score'];
                        break;
                    }
                }
            }
        }

        $progress = $withProgress && $period && $people->isNotEmpty()
            ? $this->submissionProgress($period, $people->pluck('id')) : collect();

        return compact('periods', 'period', 'people', 'scores', 'progress');
    }

    /** HR can monitor submission and completion without opening employees' evidence. */
    private function submissionProgress(EvaluationCycle $period, Collection $personnel): Collection
    {
        // Keep normal campus restrictions for ongoing work, including on the university ratings page.
        $reports = Ipcr::query()->legacyVisibleTo(auth()->user())->whereIn('employee_id', $personnel)
            ->whereHas('commitmentPlan', fn ($q) => $q->where('evaluation_cycle_id', $period->id)->where('state', 'approved'))
            ->with(['commitmentPlan:id,report_type,report_id,state,revision', 'commitmentPlan.targets' => fn ($q) =>
                $q->select(['id', 'commitment_plan_id', 'parent_target_id', 'root_target_id', 'supersedes_id',
                    'measurement', 'quantity', 'needs_reconciliation', 'contributes_only'])])
            ->get(['id', 'employee_id', 'status']);
        $lines = $reports->toBase()->flatMap(fn ($report) => $report->commitmentPlan->targets
            ->each(fn ($line) => $line->setRelation('plan', $report->commitmentPlan)));
        $summaries = app(CommitmentPlanning::class)->summaries($lines, totalsOnly: true);

        return $reports->toBase()->groupBy('employee_id')->map(function ($group) use ($summaries) {
            $rows = $group->flatMap(fn ($report) => $report->commitmentPlan->targets)
                ->map(fn ($target) => PerformanceMonitor::progress(['target' => $target, 'progress' => $summaries[$target->id]]));

            return PerformanceMonitor::totals($rows) + ['statuses' => $group->countBy('status')];
        });
    }

    public const RELATIONS = [
        'officeTarget.evaluationCycle', 'upcr.opcr.evaluationCycle', 'upcr.dpcr.opcr.evaluationCycle',
        'commitmentPlan.cycle', 'performanceTargets.evaluations', 'ratingEvaluation.ratedBy',
    ];

    public function recorded(Builder $query): Builder
    {
        return $query->where(fn (Builder $reports) => $reports->whereNotNull('average_rating')
            ->orWhereHas('ratingEvaluation', fn (Builder $evaluation) => $evaluation
                ->whereColumn('evaluations.employee_id', 'ipcrs.employee_id')));
    }

    public function ratings(Collection $reports): Collection
    {
        $assigned = $reports->whereNotNull('office_target_id');
        $employeeIds = $assigned->pluck('employee_id')->unique();
        $periodIds = $assigned->map(fn (Ipcr $report) => $report->officeTarget?->evaluation_cycle_id)->filter()->unique();
        $components = $periodIds->isEmpty() ? collect() : $this->recorded(Ipcr::query())
            ->whereIn('employee_id', $employeeIds)->where('status', Ipcr::STATUS_APPROVED)
            ->whereHas('officeTarget', fn (Builder $target) => $target->whereIn('evaluation_cycle_id', $periodIds))
            ->with(['officeTarget', 'ratingEvaluation'])->get()
            ->groupBy(fn (Ipcr $report) => $report->employee_id.':'.$report->officeTarget->evaluation_cycle_id);

        return $reports->mapWithKeys(function (Ipcr $report) use ($components) {
            $cycle = app(PcrCompliance::class)->cycle($report);
            $parts = $cycle ? $components->get($report->employee_id.':'.$cycle->id, collect()) : collect();
            $rating = $this->rating($report, $parts);
            $context = $this->context($report);
            $stored = $context['hr_rating_explanation'] ?? [];
            $evaluation = $this->linkedEvaluation($report);

            return [$report->id => [
                'period' => $cycle?->label,
                'facts' => $rating,
                'dimensions' => [
                    $report->quality_rating ?? $evaluation?->quality_rating,
                    $report->efficiency_rating ?? $evaluation?->efficiency_rating,
                    $report->timeliness_rating ?? $evaluation?->timeliness_rating,
                ],
                'remarks' => $report->rating_remarks ?: $evaluation?->remarks,
                'reviewer' => $evaluation?->ratedBy?->name ?? $report->approvedBy?->name,
                'explanation' => $rating && ($stored['fingerprint'] ?? null) === $this->fingerprint($rating) ? $stored['text'] : null,
            ]];
        });
    }

    public function context(Ipcr $report): array
    {
        return json_decode($report->getRawOriginal('target_context') ?? 'null', true) ?? [];
    }

    public function fingerprint(array $rating): string
    {
        return hash('sha256', json_encode($rating, JSON_THROW_ON_ERROR));
    }

    private function rating(Ipcr $report, Collection $components): ?array
    {
        if ($report->commitmentPlan) {
            $targets = $report->performanceTargets->where('plan_revision', $report->commitmentPlan->revision)
                ->where('needs_reconciliation', false)->sortBy('id');
            $lines = $targets->map(function ($target) use ($report) {
                $scores = $target->evaluations->where('employee_id', $report->employee_id);
                $evaluation = $scores->count() === 1 ? $scores->first() : null;

                return $evaluation ? [
                    'rating' => (float) $evaluation->rating,
                    'weight' => (float) $target->weight,
                    'weighted' => (float) $evaluation->computed_rating,
                ] : null;
            });

            return $lines->contains(null) ? null : $this->weighted($lines);
        }

        $evaluation = $this->linkedEvaluation($report);
        $score = $report->average_rating ?? $evaluation?->rating;
        if ($score === null) {
            return null;
        }
        if ($report->office_target_id && $components->pluck('office_target_id')->unique()->count() === $components->count()) {
            $lines = $components->sortBy('office_target_id')->map(function (Ipcr $part) {
                $score = (float) ($part->average_rating ?? $this->linkedEvaluation($part)?->rating);
                $weight = (float) $part->officeTarget->weight;

                return ['rating' => $score, 'weight' => $weight, 'weighted' => Evaluation::computeRating($score, $weight)];
            });
            if ($overall = $this->weighted($lines)) {
                return $overall;
            }
        }

        return [
            'kind' => $report->office_target_id ? 'target' : 'recorded',
            'score' => (float) $score,
            'quality' => $this->dimension($report->quality_rating ?? $evaluation?->quality_rating),
            'efficiency' => $this->dimension($report->efficiency_rating ?? $evaluation?->efficiency_rating),
            'timeliness' => $this->dimension($report->timeliness_rating ?? $evaluation?->timeliness_rating),
        ];
    }

    public function weighted(Collection $lines): ?array
    {
        $total = $lines->sum('weight');
        if ($total < 100 - 0.001) {
            return null;
        }

        // Keep historical 100% calculations intact. For excess weight, normalize
        // before rounding so the overall rating stays on the original scale.
        if ($total > 100 + 0.001) {
            $lines = $lines->map(fn ($line) => [
                ...$line, 'weighted' => $line['rating'] * $line['weight'] / $total,
            ]);
        }

        return ['kind' => 'weighted', 'score' => round($lines->sum('weighted'), 2),
            'targets' => $lines->values()->all()];
    }

    private function linkedEvaluation(Ipcr $report): ?Evaluation
    {
        $evaluation = $report->ratingEvaluation;

        return (int) $evaluation?->employee_id === (int) $report->employee_id ? $evaluation : null;
    }

    private function dimension(float|string|null $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
