<?php

namespace App\Services;

use App\Models\{EvaluationCycle, Ipcr, OfficeTarget, Opcr, PerformanceTarget, PeriodTargetBalance, TargetDocument, TargetDocumentDraft, User, WorkflowAudit};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TargetCarryForward
{
    /** Capture only outstanding work. Never move evidence, approved scores or source assignments. */
    public function capture(EvaluationCycle $period, PeriodClose $close): int
    {
        $items = [];
        $lines = PerformanceTarget::whereHas('plan', fn ($q) => $q->where('evaluation_cycle_id', $period->id)
            ->where('state', 'approved'))->currentPlanningRevision()->where('needs_reconciliation', false)
            ->with(['plan.office', 'plan.employee', 'evaluations'])->get();
        $children = $lines->whereNotNull('parent_target_id')->reject(fn ($line) => $line->contributes_only)->groupBy('parent_target_id');
        $totals = app(CommitmentPlanning::class)->summaries($lines, true);

        foreach ($lines as $line) {
            if ($line->contributes_only) {
                continue;
            }
            $summary = $totals[$line->id];
            if ($children->has($line->id)) {
                // A parent owns only the portion that was never delegated. Count each child separately.
                if ($line->measurement === 'count' && $line->quantity > 0) {
                    $delegated = $children[$line->id];
                    $unassigned = round($line->quantity - $delegated->sum('quantity'), 2);
                    $direct = max(0, $summary['reported'] - $delegated->sum(fn ($child) => $totals[$child->id]['reported']));
                    if ($unassigned > $direct) {
                        $this->add($items, "line:$line->id", $line, $line->plan->office_id, null,
                            $unassigned, $direct, 'count', $line->unit, round($line->weight * $unassigned / $line->quantity, 2),
                            $line->plan->office->name);
                    }
                }
                continue;
            }
            $manual = $line->measurement === 'manual';
            if ($manual && ($summary['outputs']->isNotEmpty() || $line->evaluations->isNotEmpty())) {
                continue;
            }
            $this->add($items, "line:$line->id", $line, $line->plan->office_id, $line->plan->employee,
                $manual ? null : $line->quantity, $summary['reported'], $line->measurement, $line->unit,
                $line->weight, $line->plan->office->name);
        }

        // Earlier PCRs can have independent lines with only a completion percentage.
        foreach (PcrCompliance::REPORTS as $type => $model) {
            $reports = $close->reports($period, $type)->whereDoesntHave('commitmentPlan')
                ->whereHas('performanceTargets')->with(['performanceTargets.accomplishments',
                    'performanceTargets.evaluations', ...($type === 'opcr' ? ['office'] : ['employee.office', 'reportOffice'])])->get();
            foreach ($reports as $report) {
                $office = $report instanceof Opcr ? $report->office : $report->responsibleOffice();
                foreach ($report->performanceTargets as $line) {
                    if ($line->commitment_plan_id || ($report instanceof Ipcr && $report->office_target_id)) {
                        continue;
                    }
                    $done = $line->accomplishments->max('completion_percentage');
                    if ($done === null && $report->isFinished() && $line->evaluations->isNotEmpty()) {
                        continue; // A score alone does not establish how much work is outstanding.
                    }
                    $this->add($items, "line:$line->id", $line, $office?->id,
                        $report instanceof Ipcr ? $report->employee : null, 100, $done, 'progress', '%', $line->weight, $office?->name);
                }
            }
        }

        // A planning projection is already accounted for by the source line above.
        $targets = OfficeTarget::withoutGlobalScope('campusPlanningAccess')->whereNull('performance_target_id')
            ->where('evaluation_cycle_id', $period->id)->with(['offices', 'assignedEmployees'])->get();
        foreach ($targets as $target) {
            $rate = in_array(strtolower(trim($target->unit_of_measure)), ['%', 'percent', 'percentage'], true);
            $kind = $rate ? 'rate' : 'count';
            foreach ($target->assignedEmployees as $person) {
                $pivot = $person->pivot;
                $office = $target->offices->firstWhere('id', $person->office_id);
                $required = $pivot->allocated_target_value;
                $actual = $pivot->completed_value;
                if ($pivot->completed_at && ($actual === null || $required === null)) {
                    continue;
                }
                $this->add($items, "assignment:$target->id:$person->id", $target, $office?->id,
                    $person, $required, $actual, $kind, $target->unit_of_measure, $target->weight, $office?->name);
            }
            foreach ($target->offices as $office) {
                $people = $target->assignedEmployees->where('office_id', $office->id);
                $allocated = $office->pivot->allocated_target_value ?? ($target->offices->count() === 1 ? $target->target_value : null);
                if ($people->isNotEmpty()) {
                    if ($rate || $allocated === null || $people->contains(fn ($u) => $u->pivot->allocated_target_value === null)) {
                        continue;
                    }
                    $allocated = round($allocated - $people->sum('pivot.allocated_target_value'), 2);
                    if ($allocated <= 0) {
                        continue;
                    }
                }
                $this->add($items, "office:$target->id:$office->id", $target, $office->id, null,
                    $allocated, null, $kind, $target->unit_of_measure, $target->weight, $office->name);
            }
        }

        $balances = PeriodTargetBalance::where('evaluation_cycle_id', $period->id);
        foreach ((clone $balances)->lockForUpdate()->get() as $existing) {
            if (! $existing->draft_id && ! isset($items[$existing->source_key])) {
                $existing->delete(); // Reopened and completed before any new commitment was prepared.
            }
        }
        foreach ($items as $key => $attributes) {
            $row = PeriodTargetBalance::firstOrNew(['evaluation_cycle_id' => $period->id, 'source_key' => $key]);
            if (! $row->draft_id) {
                $row->fill($attributes)->save();
            }
        }

        return count($items);
    }

    private function add(array &$items, string $key, OfficeTarget|PerformanceTarget $target, ?int $office,
        ?User $person, $required, $actual, ?string $kind, ?string $unit, $weight, ?string $officeName): void
    {
        $required = $required === null ? null : (float) $required;
        $actual = (float) $actual;
        if ($required !== null && $actual >= $required) {
            return;
        }
        $remaining = $required === null ? null : round($required - $actual, 2);
        $covered = $required && in_array($kind, ['count', 'progress'], true)
            ? round($weight * max(0, $actual) / $required, 2) : null;
        // A percentage standard applies to the entire new workload. It is not an output count.
        $quantity = $kind === 'rate' ? $required : $remaining;
        $items[$key] = [
            'user_id' => $person?->id, 'office_id' => $office,
            'details' => [
                'title' => $target->title ?? $target->target, 'indicator' => $target->success_indicator,
                'unit' => $unit, 'kind' => $kind, 'quantity' => $quantity, 'required' => $required,
                'reported' => $actual, 'remaining' => $remaining, 'weight' => (float) $weight,
                'weight_done' => $covered,
                'weight_remaining' => $covered === null ? null : round($weight - $covered, 2),
                'person' => $person?->name, 'office' => $officeName, 'source_id' => $target->id,
                'standards' => $target->standards ?? null, 'whole' => $target->whole_numbers ?? false,
            ],
        ];
    }

    public function open(EvaluationCycle $next, Collection $periods): void
    {
        $previous = $periods->filter(fn ($p) => ! $p->isOpen() && $p->closed_at
            && $p->periodStart()->lt($next->periodStart()))->sortByDesc(fn ($p) => $p->periodStart())->first();
        if (! $previous) {
            return;
        }

        PeriodTargetBalance::where('evaluation_cycle_id', $previous->id)->whereNull('next_cycle_id')
            ->update(['next_cycle_id' => $next->id]);
    }

    public function prepare(User $actor, int $id): TargetDocumentDraft
    {
        return DB::transaction(function () use ($actor, $id) {
            $source = PeriodTargetBalance::forPlanner($actor)->pending()->findOrFail($id);
            $next = EvaluationCycle::lockForUpdate()->findOrFail($source->next_cycle_id);
            $row = PeriodTargetBalance::forPlanner($actor)->pending()->lockForUpdate()->findOrFail($id);
            if ($row->draft_id) {
                abort_unless($actor->hasRole('Administrator') || $row->draft->document->created_by === $actor->id, 403);
                return $row->draft;
            }
            $next->ensurePcrCreationOpen();
            $detail = $row->details;
            // A legacy completion percentage alone does not identify an output count or rate standard.
            $quantity = $detail['kind'] === 'progress' ? null : $detail['quantity'];
            $previous = $row->cycle->label;
            $recipient = $detail['person'] ?? $detail['office'];
            $reason = 'Previous assignment. Check the recipient, workload and new deadline.';
            if ($detail['kind'] === 'progress') {
                $reason .= ' The old form recorded '.$detail['remaining'].'% remaining. Enter the actual quantity and unit.';
            }
            $proposal = [
                'title' => $detail['title'], 'success_indicator' => $detail['indicator'],
                'target_value' => $quantity, 'unit_of_measure' => $detail['kind'] === 'progress' ? '' : ($detail['unit'] ?? ''),
                'source_excerpt' => "Unfinished work from {$previous}. Original target #{$detail['source_id']}. ".$detail['indicator'],
                'source_responsibility' => $recipient, 'classification_reason' => $reason,
                'cd_only' => false, 'suggested_people' => [], 'suggested_offices' => [],
                'deadline' => $next->periodEnd()->toDateString(), 'weight' => $detail['weight_remaining'] ?? $detail['weight'],
                'carry_forward' => $row->id, 'whole_numbers' => $detail['whole'],
                'previous_measurement' => $detail['kind'], 'standards' => $detail['standards'],
            ];
            if ($row->office_id) {
                $proposal['suggested_offices'][] = ['office_id' => $row->office_id,
                    'allocated_target_value' => $quantity, 'reason' => $reason];
            }
            if ($row->user_id) {
                $person = User::with('secondaryOfficeAppointment')->find($row->user_id);
                if ($person && $row->office_id && $person->belongsToOffice($row->office_id)) {
                    $key = $person->office_id === $row->office_id ? $person->id
                        : $person->id.'_office_'.$row->office_id.'_'.$person->secondaryOfficeAppointment->role_id;
                    $proposal['suggested_people'][] = ['user_id' => $key, 'quantity' => $quantity, 'reason' => $reason];
                }
            }

            $document = TargetDocument::create(['created_by' => $actor->id, 'evaluation_cycle_id' => $next->id,
                'original_name' => 'Carry-forward from '.$previous, 'path' => '', 'mime_type' => 'text/plain', 'status' => 'review']);
            $draft = $document->drafts()->create(['proposal' => $proposal]);
            $row->update(['draft_id' => $draft->id]);
            WorkflowAudit::record($row, 'Carry-forward prepared for review', null, ['draft_id' => $draft->id]);

            return $draft;
        });
    }
}
