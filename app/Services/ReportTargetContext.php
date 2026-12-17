<?php

namespace App\Services;

use App\Models\{Ipcr, TargetDocumentDraft, Upcr};
use Illuminate\Database\Eloquent\Model;

class ReportTargetContext
{
    public function individualAssignment(int $targetId, int $employeeId, ?int $officeId): ?array
    {
        if (! $officeId) {
            return null;
        }
        $target = \App\Models\OfficeTarget::whereKey($targetId)
            ->whereHas('offices', fn ($office) => $office->whereKey($officeId))->first();
        $person = $target?->assignedEmployees()->whereKey($employeeId)->wherePivotNotNull('accepted_at')->first();
        if (! $person) {
            return null;
        }

        return [
            'quantity' => $person->pivot->allocated_target_value,
            'unit_of_measure' => $target->unit_of_measure,
            'deadline' => $target->deadline?->toDateString(),
        ];
    }

    public function source(Model $report): array
    {
        $saved = json_decode($report->getRawOriginal('target_context') ?? 'null', true) ?? [];
        $target = $report instanceof Ipcr ? $report->officeTarget : null;
        if (isset($saved['source'])) {
            return $saved['source'] + ['goal_hierarchy' => $target ? $this->planningSource($target)['goal_hierarchy'] : []];
        }
        $proposal = $target ? $this->planningSource($target) : [];
        $allocation = $target?->assignedEmployees()->whereKey($report->employee_id)->first()?->pivot->allocated_target_value;
        return [
            'goal_hierarchy' => $proposal['goal_hierarchy'] ?? [],
            'strategic_program' => $proposal['program'] ?? null,
            'program_outcome' => $proposal['program_outcome'] ?? null,
            'success_indicators' => $target?->success_indicator ?? $report->success_indicators,
            'source_excerpt' => $proposal['source_excerpt'] ?? $target?->description,
            'quantity' => $allocation,
            'unit_of_measure' => $target?->unit_of_measure,
            'weight' => $target?->weight,
            'deadline' => $target?->deadline?->toDateString(),
            'office' => $report instanceof Ipcr ? $report->responsibleOffice()?->name : $report->employee?->office?->name,
        ];
    }

    public function planningSource(\App\Models\OfficeTarget $target): array
    {
        $proposal = TargetDocumentDraft::where('office_target_id', $target->id)->latest('id')->first()?->proposal
            ?? \App\Models\TargetProposal::where('proposal->approved_office_target_id', $target->id)->where('state', 'accepted')->first()?->proposal
            ?? [];
        $hierarchy = $proposal['goal_hierarchy'] ?? [];
        $hierarchy['category'] ??= $target->strategic_goal ?? $target->strategicObjective?->strategicGoal?->title;
        $hierarchy['objective'] ??= $target->strategic_objective ?? $target->strategicObjective?->title;

        return [...$proposal, 'goal_hierarchy' => $hierarchy];
    }

    public function display(Model $report): array
    {
        $saved = json_decode($report->getRawOriginal('target_context') ?? 'null', true) ?? [];
        return [...$this->source($report), ...$saved, 'success_indicators' => $report->success_indicators];
    }

    public function linkedPcrs(?Upcr $upcr): array
    {
        return array_filter([
            'OPCR' => $upcr?->campusOpcr()?->title,
            'DPCR' => $upcr?->dpcr?->title,
            'UPCR' => $upcr?->title,
        ]);
    }
}
