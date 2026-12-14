<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\Office;
use App\Models\PerformanceTarget;
use App\Models\User;
use App\Notifications\PlanningNotification;
use Illuminate\Support\Facades\DB;

class CommitmentCascade
{
    public function __construct(private CommitmentPlanning $planning) {}

    // Call inside the transaction holding the root plan lock. Ignore superseded revisions.
    public function sourceEdited(PerformanceTarget $source, User $actor, array $before): void
    {
        $fields = ['target', 'success_indicator', 'measurement', 'unit', 'whole_numbers',
            'standards', 'deadline', 'source_evidence', 'contributes_only', 'parent_target_id', 'source_revision'];
        $changed = array_values(array_filter($fields, fn ($field) => $source->wasChanged($field)));
        if ((float) $before['quantity'] !== (float) $source->quantity) {
            $changed[] = 'quantity';
        }
        $scope = fn ($metadata) => collect($metadata)->only(['coverage', 'campus_ids', 'recipient_ids', 'quantity_basis'])->all();
        if ($scope($before['scope_metadata'] ?? []) != $scope($source->scope_metadata)) {
            $changed[] = 'coverage';
        }
        // Organizational weights are local. A generated IPCR explicitly inherits its unit weight.
        if ($source->wasChanged('weight') && $source->plan->level === 'upcr') {
            $changed[] = 'weight';
        }
        if (! $changed) {
            return;
        }

        $reason = 'Source target #'.$source->id.' changed ('.str_replace('_', ' ', implode(', ', $changed)).'). Review the linked commitments.';
        $pending = [$source->id];
        while ($pending) {
            $children = PerformanceTarget::currentPlanningRevision()
                ->whereIn('parent_target_id', $pending)->with('plan')->orderBy('id')->get();
            foreach ($children as $line) {
                $this->invalidate($line, $actor, $reason);
            }
            $pending = $children->modelKeys();
        }
    }

    public function invalidate(PerformanceTarget $line, User $actor, string $reason): void
    {
        $plan = $line->plan;
        if ($line->needs_reconciliation || $plan->report->status === 'approved') {
            return;
        }
        $line->update(['needs_reconciliation' => true]);
        if ($plan->state !== 'approved') {
            $plan->update(['state' => 'draft', 'agreed_at' => null]);
            if ($card = $plan->scorecard) {
                $card->reviewed_at = null;
                $card->record($actor, 'Source change requires fresh review', $reason);
            }
        }
        $this->planning->event($plan, $actor, 'Parent revision needs reconciliation', [
            'target_id' => $line->id, 'reason' => $reason,
        ]);
        $this->notifyAuthors($plan, $reason);
    }

    public function notifyAuthors(CommitmentPlan $plan, string $message): void
    {
        User::whereIn('id', array_filter([$plan->prepared_by, $plan->employee_id]))
            ->each(fn (User $person) => $person->notify(new PlanningNotification($plan, $message)));
    }

    // Both explicit confirmation and submission can hand off the same target.
    // The existing audit trail keeps delivery idempotent even after notices are read.
    public function handoff(PerformanceTarget $line, User $actor): void
    {
        $plan = $line->plan;
        $sent = $plan->events()->where('action', 'Target recipient notified')
            ->where('data->target_id', $line->id)->get()->pluck('data.recipient_id');
        foreach (DB::table('target_eligibilities')->where('performance_target_id', $line->id)->get() as $row) {
            $office = Office::find($row->office_id);
            $recipient = $row->employee_id ? User::find($row->employee_id) : $office?->head;
            if (! $office?->is_active || ! $recipient || $recipient->office_id !== $office->id
                || $sent->contains($recipient->id) || ! $this->planning->withinScope($line, $office)) {
                continue;
            }
            $level = $row->employee_id ? 'ipcr' : match ($office->planning_level) {
                'office' => 'opcr', 'division' => 'dpcr', default => 'upcr',
            };
            $child = CommitmentPlan::where('parent_id', $plan->id)->where('office_id', $office->id)
                ->where('level', $level)->where('employee_id', $row->employee_id)->first();
            $destination = $child && $this->planning->organization->canView($recipient, $child)
                ? route('planning.show', $child)
                : route('planning.index').($row->employee_id ? '#generate-ipcr' : '#new-plan');
            $recipient->notify(new PlanningNotification($plan,
                $plan->level_label.' target #'.$line->id.' is ready for your '.strtoupper($level).' · '.$plan->cycle->label.'.', $destination));
            $this->planning->event($plan, $actor, 'Target recipient notified', [
                'target_id' => $line->id, 'recipient_id' => $recipient->id, 'revision' => $plan->revision,
            ]);
            $sent->push($recipient->id);
        }
    }
}
