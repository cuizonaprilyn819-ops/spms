<?php

namespace App\Services;

use App\Models\Office;
use App\Models\OfficeTarget;
use App\Models\PerformanceTarget;
use App\Models\Upcr;
use App\Models\User;

class TargetHierarchy
{
    public function isParentOfficeHead(User $user, ?Office $office): bool
    {
        $parent = $office?->parentOffice;

        return $parent && (int) $parent->id === (int) $user->office_id && ($parent->head_id
            ? (int) $parent->head_id === $user->id
            : $user->hasAnyRole(['Campus Director', 'Supervisor', 'Division Head', 'Unit Head', 'HR Head']));
    }

    /** A head sees their own office and its descendants, without duplicating allocations. */
    public function managedOfficeIds(User $user): array
    {
        if (! $user->office_id || (! $user->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head', 'HR Head', 'Campus Director']) && (int) $user->office?->head_id !== $user->id)) return [];
        $request = request();
        $key = self::class.'.managed.'.$user->id.'.'.$user->office_id;
        if ($request->isMethod('GET') && $request->attributes->has($key)) {
            return $request->attributes->get($key);
        }
        $ids = [(int) $user->office_id];
        $frontier = $ids;
        $children = Office::where('campus', $user->office->campus)->get(['id', 'parent_office_id'])->groupBy('parent_office_id');
        while ($frontier) {
            $frontier = collect($frontier)->flatMap(fn ($id) => $children->get($id, collect())->pluck('id'))
                ->reject(fn ($id) => in_array($id, $ids))->unique()->values()->all();
            $ids = array_merge($ids, $frontier);
        }

        if ($request->isMethod('GET')) {
            $request->attributes->set($key, $ids);
        }

        return $ids;
    }

    public function canView(User $user, OfficeTarget $target): bool
    {
        if ($target->performance_target_id && $target->evaluationCycle?->multi_campus_enabled) {
            return PerformanceTarget::where('root_target_id', $target->performance_target_id)
                ->whereIn('commitment_plan_id', app(PlanningOrganization::class)->visiblePlanIds($user))->exists();
        }
        if ($user->hasAnyRole(['Administrator', 'Planning Officer', 'Campus Director'])) {
            return true;
        }
        if ($target->offices()->whereIn('offices.id', $this->managedOfficeIds($user))->exists()) {
            return true;
        }

        return OfficeTarget::whereKey($target->id)->assignedTo($user)->exists();
    }

    public function reportingOfficeIds(array $officeIds): array
    {
        $ids = [];
        foreach (Office::whereIn('id', $officeIds)->get() as $office) {
            foreach (app(PlanningOrganization::class)->ancestors($office) as $id) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    public function reportingHeads(array $officeIds)
    {
        $ids = $this->reportingOfficeIds($officeIds);
        $heads = Office::whereIn('id', $ids)->whereNotNull('head_id')->pluck('head_id');
        return User::where(fn ($query) => $query->where(fn ($roles) => $roles->whereIn('office_id', $ids)
            ->whereHas('roles', fn ($r) => $r->whereIn('name', ['Supervisor', 'Division Head', 'Unit Head', 'HR Head', 'Campus Director'])))
            ->orWhereIn('id', $heads))->get();
    }

    public function eligibleUpcrs(OfficeTarget $target, Office $office)
    {
        $ancestors = app(PlanningOrganization::class)->ancestors($office);

        return Upcr::whereDoesntHave('commitmentPlan')
            ->forReportOffices([$office->id])
            ->where(fn ($parents) => $parents->whereHas('dpcr', fn ($q) => $q->forReportOffices($ancestors))
                ->orWhereHas('opcr', fn ($q) => $q->where('office_id', $office->parent_office_id)))
            ->underOpcr(fn ($q) => $q->where('evaluation_cycle_id', $target->evaluation_cycle_id)->whereIn('office_id', $ancestors))
            ->when($office->head_id, fn ($q) => $q->where('employee_id', $office->head_id))
            ->with(['employee', 'dpcr.opcr.evaluationCycle', 'opcr.evaluationCycle'])->orderByDesc('id');
    }

    public function linkAvailableUpcrs(OfficeTarget $target): void
    {
        foreach ($target->offices()->get() as $office) {
            if ($office->pivot->upcr_id) {
                continue;
            }
            $candidates = $this->eligibleUpcrs($target, $office)->get();
            $approved = $candidates->where('status', Upcr::STATUS_APPROVED);
            $choice = $approved->count() === 1 ? $approved->first() : ($candidates->count() === 1 ? $candidates->first() : null);
            if ($choice) {
                $target->offices()->updateExistingPivot($office->id, ['upcr_id' => $choice->id]);
            }
        }
        $target->unsetRelation('offices');
    }

    public function findUpcr(OfficeTarget $target, User $employee): ?Upcr
    {
        $office = $target->offices()->whereKey($employee->office_id ?? 0)->first();
        $upcr = null;
        if ($office) {
            $query = $this->eligibleUpcrs($target, $office);
            if ($office->pivot->upcr_id) {
                $upcr = $query->whereKey($office->pivot->upcr_id)->first();
            } else {
                $choices = $query->get();
                $approved = $choices->where('status', Upcr::STATUS_APPROVED);
                if ($approved->count() === 1) {
                    $upcr = $approved->first();
                } elseif ($choices->count() === 1) {
                    $upcr = $choices->first();
                }
            }
        }

        return $upcr;
    }
}
