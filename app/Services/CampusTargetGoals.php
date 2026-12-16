<?php

namespace App\Services;

use App\Models\OfficeTarget;
use App\Models\TargetDocumentDraft;
use App\Models\User;
use App\Support\OfficeTargetProgress;
use Illuminate\Support\Collection;

class CampusTargetGoals
{
    public function forDirector(User $director, OfficeTargetProgress $progress): Collection
    {
        $campus = $director->office?->campus;
        $campusId = $director->office?->campus_id;
        if ($campus === null && $campusId === null) {
            return collect();
        }

        $sameCampus = fn ($offices) => $offices->where(function ($query) use ($campus, $campusId) {
            $query->where(fn ($legacy) => $legacy->where('organization_scope', 'legacy')
                ->whereNotNull('campus')->where('campus', $campus));
            if ($campusId !== null) {
                $query->orWhere('campus_id', $campusId);
            }
        });
        $targets = OfficeTarget::whereHas('offices', $sameCampus)
            ->with(['offices' => $sameCampus, 'evaluationCycle', 'assignedEmployees', 'strategicObjective.strategicGoal', 'performanceTarget'])
            ->latest()->get();
        $sources = TargetDocumentDraft::whereIn('office_target_id', $targets->modelKeys())
            ->latest('id')->get(['id', 'office_target_id', 'proposal'])->groupBy('office_target_id')->map->first();

        return $targets->groupBy('evaluation_cycle_id')->map(function ($periodTargets) use ($progress, $sources) {
            $lines = $periodTargets->map(function ($target) use ($progress, $sources) {
                $hierarchy = $sources->get($target->id)?->proposal['goal_hierarchy']
                    ?? $target->performanceTarget?->scope_metadata['goal_hierarchy'] ?? [];
                $objective = $target->strategicObjective;
                $people = $target->assignedEmployees->whereIn('office_id', $target->offices->modelKeys());
                $required = $target->offices->sum('pivot.allocated_target_value');

                return [
                    'goal' => TargetDocumentDraft::goalHeading(
                        $hierarchy['category'] ?? $target->strategic_goal ?? $objective?->strategicGoal?->title,
                        $hierarchy['category_weight'] ?? null,
                    ),
                    'goal_title' => filled($hierarchy['goal_title'] ?? null) ? TargetDocumentDraft::goalHeading(
                        $hierarchy['goal_title'], $hierarchy['goal_weight'] ?? null,
                    ) : '',
                    'objective' => $hierarchy['objective'] ?? $target->strategic_objective ?? $objective?->title ?? 'Objective not identified',
                    'offices' => $target->offices->pluck('name')->all(),
                    ...$progress->row($target, $people, $required),
                ];
            });

            return [
                'label' => $periodTargets->first()->evaluationCycle?->label ?? 'Evaluation period not recorded',
                'goals' => $lines->groupBy('goal')->map(fn ($goal) => [
                    'percent' => $this->percent($goal),
                    'titles' => $goal->groupBy('goal_title')->map(fn ($title) => $title->groupBy('objective')
                        ->map(fn ($targets) => ['percent' => $this->percent($targets), 'targets' => $targets])),
                ]),
            ];
        })->values();
    }

    private function percent(Collection $targets): ?float
    {
        $measurable = $targets->whereNotNull('percent');

        return $measurable->isEmpty() ? null : round($measurable->avg('percent'), 1);
    }
}
