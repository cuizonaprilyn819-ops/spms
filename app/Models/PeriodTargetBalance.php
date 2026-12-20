<?php

namespace App\Models;

use App\Services\PlanningOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PeriodTargetBalance extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public function cycle()
    {
        return $this->belongsTo(EvaluationCycle::class, 'evaluation_cycle_id');
    }

    public function nextCycle()
    {
        return $this->belongsTo(EvaluationCycle::class, 'next_cycle_id');
    }

    public function draft()
    {
        return $this->belongsTo(TargetDocumentDraft::class, 'draft_id');
    }

    public function scopeForPlanner(Builder $query, User $user): Builder
    {
        if ($user->hasRole('Administrator')) {
            return $query;
        }

        return $user->hasRole('Planning Officer')
            ? $query->whereIn('office_id', app(PlanningOrganization::class)->ownedOfficeIds($user))
            : $query->whereRaw('1 = 0');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereHas('cycle', fn ($q) => $q->where('status', 'closed'))
            ->whereHas('nextCycle', fn ($q) => $q->where('status', 'open'))
            ->whereDoesntHave('draft', fn ($q) => $q->whereNotNull('performance_target_id')->orWhereNotNull('office_target_id'));
    }

    public static function listing(User $viewer): Builder
    {
        $query = static::pending()->with(['cycle', 'nextCycle', 'draft.document'])->orderBy('id');
        if ($viewer->hasRole('Administrator')) {
            return $query;
        }

        return $query->where(function ($q) use ($viewer) {
            $q->where('user_id', $viewer->id);
            if ($viewer->hasRole('Planning Officer')) {
                $q->orWhere(fn ($owned) => $owned->forPlanner($viewer));
            }
            if ($viewer->office_id && (int) $viewer->office?->head_id === $viewer->id) {
                $q->orWhere(fn ($office) => $office->whereNull('user_id')->where('office_id', $viewer->office_id));
            }
        })->when($viewer->secondaryOfficeAppointment && ! $viewer->hasRole('Planning Officer'),
            fn ($q) => $q->where('office_id', $viewer->office_id));
    }
}
