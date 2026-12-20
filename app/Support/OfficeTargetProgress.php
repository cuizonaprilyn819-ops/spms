<?php

namespace App\Support;

use App\Models\OfficeTarget;
use App\Models\User;
use Illuminate\Support\Collection;

class OfficeTargetProgress
{
    public function forUser(User $user): Collection
    {
        $managed = app(\App\Services\TargetHierarchy::class)->managedOfficeIds($user);
        $head = count($managed) > 0;
        $director = $user->hasRole('Campus Director');
        $query = OfficeTarget::whereNull('performance_target_id');
        if ($head) {
            $query->where(function ($q) use ($managed, $director, $user) {
                $q->whereHas('offices', fn ($offices) => $offices->whereIn('offices.id', $managed));
                if ($director) $q->orWhere('created_by', $user->id);
            });
        } elseif ($director) {
            $query->where('created_by', $user->id);
        } elseif (! $user->hasAnyRole(['Administrator', 'Planning Officer'])) {
            $query->whereHas('assignedEmployees', fn ($q) => $q->whereKey($user->id));
        }
        $personal = ! $head && ! $director && ! $user->hasAnyRole(['Administrator', 'Planning Officer']);

        return $query->with(['offices', 'assignedEmployees' => function ($q) use ($personal, $user) {
            if ($personal) {
                $q->whereKey($user->id);
            }
        }])->orderBy('deadline')->get()->map(function ($target) use ($head, $director, $personal, $user, $managed) {
            $scopedHead = $head && ! ($director && (int) $target->created_by === $user->id);
            $people = $target->assignedEmployees->filter(fn ($person) => $target->offices->contains('id', $person->office_id));
            if ($scopedHead) $people = $people->whereIn('office_id', $managed);
            $required = $personal ? $people->first()?->pivot->allocated_target_value
                : ($scopedHead ? $target->offices->whereIn('id', $managed)->sum(fn ($office) => (float) $office->pivot->allocated_target_value) : $target->target_value);
            return $this->row($target, $people, $required);
        });
    }

    public function row(OfficeTarget $target, Collection $people, float|string|null $required): array
    {
        $known = $required !== null && (float) $required > 0;
        $done = $people->sum(fn ($person) => $person->pivot->allocated_target_value === null ? 0
            : (float) ($person->pivot->completed_value ?? ($person->pivot->completed_at ? $person->pivot->allocated_target_value : 0)));
        $attainment = $known ? round(100 * $done / (float) $required, 1) : null;
        $percent = $known ? min(100, $attainment) : null;

        return ['id' => $target->id, 'title' => $target->title, 'unit' => $target->unit_of_measure,
            'required' => $required, 'completed' => $done, 'percent' => $percent, 'attainment' => $attainment,
            'deadline' => $target->deadline?->format('M d, Y'),
            'overdue' => $target->deadline?->endOfDay()->isPast() && ($percent === null || $percent < 100),
            'status' => match (true) {
                !$known => 'Allocation needed',
                $attainment > 100 => 'Exceeded',
                $percent >= 100 => 'Reported complete',
                $done > 0 => 'In progress',
                default => 'Not started',
            }];
    }
}
