<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommitmentPlan extends Model
{
    public const DOCUMENT_ASSIGNMENTS = ['planning_officer_assignment', 'campus_director_assignment', 'office_head_assignment'];

    protected $guarded = [];

    public function isPlannerAssigned(): bool
    {
        return in_array($this->approval_method, self::DOCUMENT_ASSIGNMENTS, true);
    }

    public function responsibleUserId(): ?int
    {
        return $this->employee_id ?? $this->office->head_id;
    }

    public function belongsToActiveRecipient(User $actor): bool
    {
        return $this->responsibleUserId() === $actor->id && $actor->office_id === $this->office_id;
    }

    public function canDelegate(User $actor, PerformanceTarget $target): bool
    {
        return !$this->employee_id && $this->level !== 'ipcr' && $this->isPlannerAssigned()
            && $this->belongsToActiveRecipient($actor) && $actor->organizationalReportType()
            && $this->state === 'approved' && $this->approved_revision === $this->revision && $this->agreed_at
            && $this->cycle->planning_enabled && $this->cycle->isOpen()
            && (!$this->cycle->pcr_creation_closes_at || now()->lte($this->cycle->pcr_creation_closes_at))
            && $this->report->status === 'draft'
            && $target->commitment_plan_id === $this->id && $target->plan_revision === $this->revision
            && !$target->needs_reconciliation && !$target->contributes_only && !$target->evaluations_exists
            && in_array($target->measurement, ['count', 'rate'], true);
    }

    /** An office can be attached directly to campus at the division tier of the cascade. */
    public function generationTypeFor(User $actor): ?string
    {
        if ($actor->hasRole('Administrator')) return $this->level;
        if ($this->office_id !== $actor->office_id) return null;
        if ($this->level === 'ipcr') return $this->employee_id === $actor->id ? 'ipcr' : null;
        if ($this->level === 'dpcr' && $actor->canUseOfficePlanForUpcr() && $this->belongsToActiveRecipient($actor)) {
            return $this->cycle->isOpen() && $this->cycle->planning_enabled && $this->report->employee_id === $actor->id
                && $this->report->office_id === $this->office_id ? 'upcr' : null;
        }

        return $actor->canGeneratePcr($this->level) ? $this->level : null;
    }

    public function isAssignedReviewer(User $actor): bool
    {
        return $this->isPlannerAssigned() && $this->reviewer_id === $actor->id
            && $this->responsibleUserId() !== $actor->id
            && $actor->hasAnyRole(['Planning Officer', 'Administrator', 'Campus Director', 'HR Head', 'HR', 'Division Head', 'Unit Head', 'Supervisor'])
            && (!$actor->secondaryOfficeAppointment || in_array($actor->office_id, [$this->office_id, $this->office->parent_office_id], true));
    }

    protected function casts(): array
    {
        return ['agreed_at' => 'datetime', 'approved_at' => 'datetime'];
    }

    public function getLevelLabelAttribute(): string
    {
        if ($this->level === 'opcr' && $this->cycle->multi_campus_enabled) {
            return $this->office->organization_scope === 'campus' ? 'Campus OPCR' : 'University OPCR';
        }

        return strtoupper($this->level);
    }

    public function report()
    {
        return $this->morphTo();
    }

    public function cycle()
    {
        return $this->belongsTo(EvaluationCycle::class, 'evaluation_cycle_id');
    }

    public function office()
    {
        return $this->belongsTo(Office::class);
    }

    public function employee()
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function targets()
    {
        $targets = $this->hasMany(PerformanceTarget::class);
        // Eager loading builds this relation on a blank plan. Match each parent's
        // own revision instead of querying for targets with a null revision.
        return $this->exists
            ? $targets->where('plan_revision', $this->revision)
            : $targets->currentPlanningRevision();
    }

    public function lastAmendment()
    {
        return $this->hasOne(PlanningEvent::class)->ofMany(['id' => 'max'],
            fn ($query) => $query->whereIn('action', \App\Services\PlanAmendment::ACTIONS));
    }

    public function openAmendment(): ?PlanningEvent
    {
        return in_array($this->lastAmendment?->action, [\App\Services\PlanAmendment::REQUESTED, \App\Services\PlanAmendment::RETURNED], true)
            ? $this->lastAmendment : null;
    }

    public function canAcceptAssignment(User $user): bool
    {
        return $this->belongsToActiveRecipient($user) && ($this->state === 'approved'
            || ($this->level === 'ipcr' && $this->approved_revision && $this->revision > $this->approved_revision
                && in_array($this->state, ['draft', 'submitted'], true)));
    }

    public function events()
    {
        return $this->hasMany(PlanningEvent::class)->latest('id');
    }

    public function currentTargets()
    {
        return $this->targets()->where('needs_reconciliation', false);
    }
}
