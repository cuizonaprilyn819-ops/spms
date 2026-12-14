<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommitmentPlan extends Model
{
    protected $guarded = [];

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

    // Eager loads construct a blank parent, so each child must match its own plan's revision.
    private function matchingRevision(string $table)
    {
        return $this->exists ? $this->revision : self::query()->select('revision')
            ->whereColumn('commitment_plans.id', $table.'.commitment_plan_id');
    }

    public function scorecard()
    {
        return $this->hasOne(PcrScorecard::class)->where('revision', $this->matchingRevision('pcr_scorecards'));
    }

    public function agreementToken(): string
    {
        $snapshot = [
            $this->id, $this->revision, $this->employee_id, $this->reviewer_id,
            $this->targets->sortBy('id')->map->getAttributes()->values()->all(),
            $this->scorecard?->only(['layout', 'commitment_approver_id', 'assessor_id', 'reviewer_id', 'approver_id']),
            $this->events()->where('action', 'Returned for correction')->value('id'),
        ];

        return hash_hmac('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function latestCorrection(): ?PlanningEvent
    {
        if ($this->state !== 'draft') {
            return null;
        }
        $decision = $this->events()->whereIn('action', ['Returned for correction', 'Commitments submitted'])->first();

        return $decision?->action === 'Returned for correction' ? $decision : null;
    }

    public function commitmentSigner(): int
    {
        return $this->scorecard?->reviewed_at ? $this->scorecard->commitment_approver_id : $this->reviewer_id;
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
        return $this->hasMany(PerformanceTarget::class)->where('plan_revision', $this->matchingRevision('performance_targets'));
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
