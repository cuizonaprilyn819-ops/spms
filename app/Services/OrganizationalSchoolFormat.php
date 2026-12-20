<?php

namespace App\Services;

use App\Models\Dpcr;
use App\Models\Evaluation;
use App\Models\Opcr;
use App\Models\Upcr;
use Illuminate\Support\Collection;

class OrganizationalSchoolFormat
{
    public function data(Upcr|Dpcr|Opcr $report, Collection $targets, array $matrix, ?string $formType = null): array
    {
        $campus = $report instanceof Opcr;
        $division = $campus || ($report instanceof Dpcr && $formType !== 'upcr');
        $office = $report->commitmentPlan?->office ?? ($campus ? $report->office : $report->responsibleOffice());
        $employee = $campus ? ($office?->head ?? $report->preparedBy) : $report->employee;
        $parent = $office?->parentOffice;
        $opcr = $campus ? $report : ($report instanceof Dpcr ? $report->opcr : $report->campusOpcr());
        $cycle = $report->commitmentPlan?->cycle ?? $opcr?->evaluationCycle;
        $parentHead = $campus ? null : ($report->approvedBy ?? $parent?->head ?? ($division ? $opcr?->office?->head : null));
        $position = $employee?->positionTitle?->title ?? ($campus && $employee?->hasRole('Campus Director') ? 'Campus Director' : '');
        $parentPosition = $parentHead?->positionTitle?->title ?? '';
        $lines = $matrix['lines'];
        $evaluations = $targets->map(fn ($target) => $target->evaluations->sortByDesc('created_at')->first());
        $rated = $evaluations->isNotEmpty() && ! $evaluations->contains(null) && $lines->count() === $targets->count();

        if ($lines->isEmpty()) {
            $row = array_fill(0, $division ? 11 : 10, '');
            $row[$division ? 2 : 1] = $report->success_indicators ?? '';
            $lines = collect([['category' => '', 'goal' => '', 'row' => $row]]);
        }

        $weighted = $rated && abs((float) $targets->sum('weight') - 100) < 0.0001;
        $average = $weighted ? round((float) $evaluations->sum('computed_rating'), 2) : null;

        return [
            'employee' => $employee?->name ?? '',
            'position' => $position,
            'office' => $office?->name ?? '',
            'approver' => $parentHead?->name ?? '',
            'approver_position' => $parentPosition,
            'parent_office' => $parentHead?->office?->name ?? $parent?->name ?? '',
            'approval_date' => $report->approved_at?->format('F j, Y') ?? '',
            'reviewer' => $campus ? ($report->internalReviewer()?->name ?? '') : ($cycle?->pmtChairperson?->name ?? ''),
            'reviewer_role' => $campus && $report->internalReviewer()?->hasRole('Planning Officer') ? 'Planning Officer' : 'Internal reviewer',
            'groups' => $lines->groupBy('category')->map(fn ($category) => [
                'heading' => $category->first()['category'],
                'titles' => $category->groupBy('goal')->map(fn ($title) => [
                    'heading' => $title->first()['goal'],
                    'rows' => $title->pluck('row')->all(),
                ])->values()->all(),
            ])->values()->all(),
            'overall' => $average === null ? '' : number_format($average, 2),
            'average' => $average === null ? '' : number_format($average, 2),
            'adjectival' => $average === null ? '' : Evaluation::finalAdjectivalRating($average),
            'evidence' => $matrix['appendix'],
        ];
    }

}
