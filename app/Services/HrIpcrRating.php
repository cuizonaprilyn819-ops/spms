<?php

namespace App\Services;

use App\Models\Evaluation;
use App\Models\Ipcr;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class HrIpcrRating
{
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

    private function weighted(Collection $lines): ?array
    {
        if ($lines->isEmpty() || abs($lines->sum('weight') - 100) > 0.001) {
            return null;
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
