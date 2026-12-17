<?php

namespace App\Services;

use App\Models\Dpcr;
use App\Models\Evaluation;
use App\Models\TargetDocumentDraft;
use App\Models\TargetMov;
use App\Models\Upcr;
use Illuminate\Support\Collection;

class OrganizationalSchoolFormat
{
    public function data(Upcr|Dpcr $report, Collection $targets, array $rows): array
    {
        $employee = $report->employee;
        $division = $report instanceof Dpcr;
        $office = $report->commitmentPlan?->office ?? $report->responsibleOffice();
        $parent = $office?->parentOffice;
        $opcr = $division ? $report->opcr : $report->campusOpcr();
        $cycle = $report->commitmentPlan?->cycle ?? $opcr?->evaluationCycle;
        $parentHead = $report->approvedBy ?? $parent?->head ?? ($division ? $opcr?->office?->head : null);
        $position = $employee?->positionTitle?->title ?? '';
        $parentPosition = $parentHead?->positionTitle?->title ?? '';
        $linked = $division || $report->commitmentPlan ? collect() : $report->officeTargets()
            ->whereNull('performance_target_id')->with('assignedEmployees.positionTitle')->orderBy('office_targets.id')->get();

        $rootIds = $targets->map(fn ($target) => $target->root_target_id ?? $target->id);
        $planningSources = TargetDocumentDraft::whereIn('performance_target_id', $rootIds)->orderBy('id')->get()
            ->groupBy('performance_target_id')->map->first();
        $officeSources = TargetDocumentDraft::whereIn('office_target_id', $linked->pluck('id'))->orderBy('id')->get()
            ->groupBy('office_target_id')->map->first();
        $evidence = collect();
        $evaluations = collect();
        $lines = collect();

        foreach ($targets->values() as $index => $target) {
            $source = $planningSources->get($target->root_target_id ?? $target->id)?->proposal ?? [];
            $hierarchy = $source['goal_hierarchy'] ?? $target->scope_metadata['goal_hierarchy'] ?? [];
            $row = $rows[$index];
            $row[0] = $hierarchy['objective'] ?? ($division ? null : ($source['program'] ?? null)) ?? $target->target ?? '';
            if ($division) {
                $row[1] = $source['program'] ?? $target->scope_metadata['program'] ?? '';
                $row[4] = $position;
            } else {
                $row[3] = $position;
            }
            $lines->push($this->line($hierarchy, $row));
            $evaluations->push($target->evaluations->sortByDesc('created_at')->first());
            $evidence = $evidence->concat($target->movs()->orderBy('id')->get()->pluck('original_name'));
            if ($target->commitment_plan_id) {
                $evidence = $evidence->concat(app(CommitmentPlanning::class)->summary($target)['outputs']->pluck('evidence.name'));
            }
        }

        foreach ($linked as $target) {
            $assignees = $target->assignedEmployees->where('office_id', $target->pivot->office_id);
            $members = $assignees->pluck('positionTitle.title')->filter()->unique()->implode("\n");
            $source = $officeSources->get($target->id)?->proposal ?? [];
            $hierarchy = $source['goal_hierarchy'] ?? ['category' => $target->strategic_goal, 'objective' => $target->strategic_objective];
            $progress = $assignees->pluck('pivot.completed_value')->filter(fn ($value) => $value !== null);
            $actual = $progress->isEmpty() ? '' : $this->number($progress->sum()).' '.$target->unit_of_measure;
            $lines->push($this->line($hierarchy, [
                $hierarchy['objective'] ?? $source['program'] ?? $target->title,
                $target->success_indicator, '', $members, $actual, '', '', '', '', '',
            ]));
            $evidence = $evidence->concat(TargetMov::where('office_target_id', $target->id)
                ->where('office_id', $target->pivot->office_id)->orderBy('id')->pluck('original_name'));
        }

        if ($lines->isEmpty()) {
            $row = array_fill(0, $division ? 11 : 10, '');
            $row[$division ? 2 : 1] = $report->success_indicators ?? '';
            $lines->push($this->line([], $row));
        }

        $rated = $evaluations->isNotEmpty() && ! $evaluations->contains(null) && $linked->isEmpty();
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
            'reviewer' => $cycle?->pmtChairperson?->name ?? '',
            'groups' => $lines->groupBy('category')->map(fn ($category) => [
                'heading' => $category->first()['category'],
                'titles' => $category->groupBy('title')->map(fn ($title) => [
                    'heading' => $title->first()['title'],
                    'rows' => $title->pluck('row')->all(),
                ])->values()->all(),
            ])->values()->all(),
            'overall' => $average === null ? '' : number_format($average, 2),
            'average' => $average === null ? '' : number_format($average, 2),
            'adjectival' => $average === null ? '' : Evaluation::adjectivalRating($average),
            'evidence' => $evidence->filter()->unique()->values()->all(),
        ];
    }

    private function line(array $hierarchy, array $row): array
    {
        return [
            'category' => $this->heading($hierarchy['category'] ?? null, $hierarchy['category_weight'] ?? null),
            'title' => $this->heading($hierarchy['goal_title'] ?? null, $hierarchy['goal_weight'] ?? null),
            'row' => $row,
        ];
    }

    private function heading(?string $name, mixed $weight): string
    {
        $name = trim($name ?? '');

        return $name !== '' && is_numeric($weight) ? $name.' ('.$this->number((float) $weight).'%)' : $name;
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
