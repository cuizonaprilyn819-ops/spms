<?php

namespace App\Services;

use App\Models\{Dpcr, Evaluation, Ipcr, Opcr, Upcr};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ApprovedPcrRatings
{
    /** Apply to the same approved, visibility-scoped queries used by the archive. */
    public function onlyRated(Builder $reports, string $type): Builder
    {
        $hasRating = function (Builder $ratings) use ($type) {
            $ratings->whereNotNull('rating');
            if ($type === 'ipcr') {
                $ratings->whereColumn('evaluations.employee_id', 'ipcrs.employee_id');
            }
        };

        return $reports->where(function (Builder $eligible) use ($type, $hasRating) {
            $eligible->where(function (Builder $rated) use ($hasRating) {
                $rated->whereHas('performanceTargets', fn ($targets) => $targets->currentPlanningRevision())
                    ->whereDoesntHave('performanceTargets', fn ($targets) => $targets->currentPlanningRevision()
                        ->where(fn ($missing) => $missing->where('needs_reconciliation', true)
                            ->orWhereDoesntHave('evaluations', $hasRating)));
            });

            // Pre-planning reports store individual scores or a snapshot of the office review.
            if ($type === 'ipcr') {
                $eligible->orWhere(fn ($legacy) => $legacy->whereDoesntHave('commitmentPlan')
                    ->where(fn ($source) => $source->whereNotNull('average_rating')
                        ->orWhereHas('ratingEvaluation', $hasRating)));
            } elseif (in_array($type, ['upcr', 'dpcr'], true)) {
                $eligible->orWhere(function ($legacy) {
                    $legacy->whereDoesntHave('commitmentPlan');
                    // The keyed ratings object is saved only after all reviewed targets are scored.
                    $legacy->whereNotNull('target_context->organizational_review->ratings')
                        ->whereNotIn('target_context->organizational_review->ratings', ['{}', '[]', 'null']);
                });
            }
        });
    }

    public function relations(string $type): array
    {
        $level = match ($type) {
            'opcr' => ['office', 'evaluationCycle'],
            'dpcr' => ['opcr.office', 'opcr.evaluationCycle'],
            'upcr' => ['opcr.office', 'opcr.evaluationCycle', 'dpcr.opcr.office', 'dpcr.opcr.evaluationCycle'],
            'ipcr' => ['officeTarget.evaluationCycle', 'ratingEvaluation', 'upcr.opcr.office',
                'upcr.opcr.evaluationCycle', 'upcr.dpcr.opcr.office', 'upcr.dpcr.opcr.evaluationCycle'],
        };

        return [
            ...$level, ...($type === 'opcr' ? [] : ['reportOffice', 'employee.office']),
            'commitmentPlan.office', 'commitmentPlan.cycle',
            'performanceTargets' => fn ($targets) => $targets->currentPlanningRevision(),
            'performanceTargets.evaluations',
        ];
    }

    public function summary(Opcr|Dpcr|Upcr|Ipcr $report): ?array
    {
        if (! $report->isApproved()) {
            return null;
        }
        if (! $report->commitmentPlan && $report instanceof Ipcr) {
            $score = $report->average_rating;
            if ($score === null && $report->ratingEvaluation?->employee_id === $report->employee_id) {
                $score = $report->ratingEvaluation?->rating;
            }
            if ($score !== null) {
                return $this->score((float) $score, $report->office_target_id ? 'Target rating' : 'Overall rating');
            }
        }
        if (! $report->commitmentPlan && ($report instanceof Dpcr || $report instanceof Upcr)) {
            $saved = app(OrganizationalPcrReview::class)->context($report)['organizational_review']['ratings'] ?? [];
            if ($saved) {
                $scores = collect($saved)->pluck('average');
                return $scores->every(fn ($score) => is_numeric($score)) ? $this->targetScores($scores) : null;
            }
        }

        $targets = $report->performanceTargets->filter(fn ($target) => $report->commitmentPlan
            ? $target->commitment_plan_id === $report->commitmentPlan->id && $target->plan_revision === $report->commitmentPlan->revision
            : $target->commitment_plan_id === null);
        if ($targets->isEmpty() || $targets->contains('needs_reconciliation', true)) {
            return null;
        }
        $lines = $targets->map(function ($target) use ($report) {
            $ratings = $target->evaluations;
            if ($report instanceof Ipcr) {
                $ratings = $ratings->where('employee_id', $report->employee_id);
            }
            $rating = $ratings->sortByDesc('created_at')->first();

            return $rating?->rating !== null ? ['rating' => (float) $rating->rating, 'weight' => (float) $target->weight,
                'weighted' => (float) $rating->computed_rating] : null;
        });
        if ($lines->contains(null)) {
            return null;
        }

        $overall = app(HrIpcrRating::class)->weighted($lines);
        return $overall ? $this->score($overall['score'], 'Overall rating') : $this->targetScores($lines->pluck('rating'));
    }

    private function score(float $score, string $label): array
    {
        return ['label' => $label, 'value' => number_format($score, 2), 'description' => $label === 'Overall rating' ? Evaluation::finalAdjectivalRating($score) : Evaluation::adjectivalRating($score)];
    }

    private function targetScores(Collection $scores): array
    {
        if ($scores->count() === 1) {
            return $this->score((float) $scores->first(), 'Target rating');
        }

        return ['label' => 'Target ratings', 'value' => $scores->count().' rated',
            'description' => number_format($scores->min(), 2).' – '.number_format($scores->max(), 2)];
    }
}
