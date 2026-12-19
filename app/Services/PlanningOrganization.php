<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\PlanningGrant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PlanningOrganization
{
    public function hasGrant(User $user, Office $office): bool
    {
        if ($user->hasRole('Administrator')) {
            return true;
        }
        if (! $user->hasRole('Planning Officer')) {
            return false;
        }
        if ($office->organization_scope === 'legacy') {
            return (int) $office->campus === (int) config('hinunangan.campus_id');
        }

        return PlanningGrant::where('user_id', $user->id)->where(fn ($q) => $q->where('scope', 'central')
            ->when($office->campus_id, fn ($q) => $q->orWhere(fn ($q) => $q->where('scope', 'campus')->where('campus_id', $office->campus_id))))->exists();
    }

    public function accessibleOfficeIds(User $user): array
    {
        return $this->officePermissions($user)['accessible'];
    }

    public function ownedOfficeIds(User $user): array
    {
        return $this->officePermissions($user)['owned'];
    }

    private function officePermissions(User $user): array
    {
        return $this->rememberForGet($user, 'offices', function () use ($user) {
            if ($user->hasRole('Administrator')) {
                $ids = Office::pluck('id')->all();

                return ['accessible' => $ids, 'owned' => $ids, 'plan' => $ids];
            }

            $offices = $this->directory();
            $planner = $user->hasRole('Planning Officer');
            $grants = $planner ? PlanningGrant::where('user_id', $user->id)->get() : collect();
            $central = $grants->contains('scope', 'central');
            $campuses = $grants->where('scope', 'campus')->pluck('campus_id')->filter()->all();
            $owned = $plan = $accessible = [];
            $appointment = $user->secondaryOfficeAppointment;

            foreach ($offices as $office) {
                $granted = $planner && ($office->organization_scope === 'legacy'
                    ? (int) $office->campus === (int) config('hinunangan.campus_id')
                    : ($central || in_array($office->campus_id, $campuses, true)));
                $isHead = (int) $office->head_id === $user->id && (! $appointment || (int) $user->office_id === $office->id);
                if ($granted || $isHead) {
                    $owned[] = $office->id;
                }

                $seen = [];
                $headed = false;
                $ancestor = $office;
                while ($ancestor && ! isset($seen[$ancestor->id])) {
                    $seen[$ancestor->id] = true;
                    $headed = $headed || ((int) $ancestor->head_id === $user->id && (! $appointment || (int) $user->office_id === $ancestor->id));
                    $ancestor = $offices->get($ancestor->parent_office_id);
                }
                if ($granted || ($headed && ! $ancestor)) {
                    $plan[] = $office->id;
                }
                if ($granted || $headed || (int) $user->office_id === $office->id) {
                    $accessible[] = $office->id;
                }
            }

            return ['accessible' => $accessible, 'owned' => $owned, 'plan' => $plan];
        });
    }

    /** One hierarchy snapshot for permission checks and lineage labels on a GET. */
    private function directory(): \Illuminate\Support\Collection
    {
        $request = request();
        $key = self::class.'.directory';
        if ($request->isMethod('GET') && $request->attributes->has($key)) {
            return $request->attributes->get($key);
        }
        $offices = Office::get(['id', 'name', 'parent_office_id', 'head_id', 'organization_scope', 'campus', 'campus_id'])->keyBy('id');
        if ($request->isMethod('GET')) $request->attributes->set($key, $offices);

        return $offices;
    }

    /** Only the current chain is returned, even if two offices share a period. */
    public function lineage(CommitmentPlan $plan): array
    {
        $nodes = [$plan->id => $plan];
        $cursor = $plan;
        while ($cursor->parent_id && !isset($nodes[$cursor->parent_id]) && $cursor->parent) {
            $cursor = $cursor->parent;
            $nodes[$cursor->id] = $cursor;
        }
        if (count($nodes) > 1) {
            $offices = $this->directory();
            foreach ($nodes as $node) {
                if ($node === $plan) continue;
                if ($node->evaluation_cycle_id === $plan->evaluation_cycle_id) $node->setRelation('cycle', $plan->cycle);
                if ($offices->has($node->office_id)) $node->setRelation('office', $offices[$node->office_id]);
            }
        }

        return array_reverse($nodes);
    }

    public function isScoped(Office $office): bool
    {
        return $office->organization_scope !== 'legacy';
    }

    public function ancestors(Office $office): array
    {
        $ids = [];
        while ($office) {
            if (in_array($office->id, $ids)) {
                throw ValidationException::withMessages(['office_id' => 'The reporting structure contains a cycle.']);
            }
            $ids[] = $office->id;
            $office = $office->parentOffice;
        }

        return $ids;
    }

    public function verify(Office $office): void
    {
        if ($office->organization_scope === 'legacy' && (int) $office->campus !== (int) config('hinunangan.campus_id')) {
            throw ValidationException::withMessages(['office_id' => 'Choose an active Hinunangan Campus 6 office.']);
        }
        $this->ancestors($office);
        $expected = ['office' => null, 'division' => 'office', 'unit' => 'division'];
        if (! array_key_exists($office->planning_level, $expected) || ! $office->hierarchy_verified_at || ! trim($office->mandate ?? '') || ! $office->head_id || ! $office->planning_reviewer_id || ! $office->is_active) {
            throw ValidationException::withMessages(['office_id' => 'Verify this office’s reporting level, mandate, head and reviewer first.']);
        }
        $campusRoot = $office->organization_scope === 'campus' && $office->planning_level === 'office';
        if ($office->organization_scope === 'campus' && (! $office->campus_id || ! $office->campusRecord?->is_active)) {
            throw ValidationException::withMessages(['campus_id' => 'Assign an active verified campus.']);
        }
        if ($office->organization_scope === 'university' && ($office->campus_id || $office->planning_level !== 'office')) {
            throw ValidationException::withMessages(['office_id' => 'The university root is an office without a campus assignment.']);
        }
        if ($campusRoot ? ($office->parent_office_id && ($office->parentOffice?->organization_scope !== 'university' || $office->parentOffice?->planning_level !== 'office')) : ($office->planning_level === 'office' ? $office->parent_office_id !== null : $office->parentOffice?->planning_level !== $expected[$office->planning_level])) {
            throw ValidationException::withMessages(['office_id' => 'Use Office → Division → Unit reporting relationships.']);
        }
        if ((int) $office->head_id === (int) $office->planning_reviewer_id || ! $office->head?->belongsToOffice($office->id)) {
            throw ValidationException::withMessages(['office_id' => 'The head must belong to this office and have a separate reviewer.']);
        }
        if (! $office->planningReviewer?->hasAnyRole(['Administrator', 'Planning Officer', 'Campus Director', 'Supervisor', 'Division Head', 'Unit Head', 'HR Head', 'HR'])) {
            throw ValidationException::withMessages(['planning_reviewer_id' => 'Assign a reviewer with an existing management role.']);
        }
        if ($office->parentOffice && ! $campusRoot && ($office->parentOffice->campus !== $office->campus || $office->parentOffice->campus_id !== $office->campus_id || $office->parentOffice->organization_scope !== $office->organization_scope)) {
            throw ValidationException::withMessages(['office_id' => 'Parent and child offices must belong to the same campus.']);
        }
        if ($office->parentOffice) {
            $this->verify($office->parentOffice);
        }
    }

    public function canView(User $user, CommitmentPlan $plan): bool
    {
        if (in_array($user->id, [$plan->prepared_by, $plan->reviewer_id, $plan->employee_id], true) || $this->hasGrant($user, $plan->office)) {
            return true;
        }
        if ($user->hasRole('Campus Director') && $plan->state === 'approved'
            && $this->approvedCampusPlans(CommitmentPlan::whereKey($plan->id), $user)->exists()) {
            return true;
        }

        if (!request()->isMethod('GET')) {
            return Office::whereIn('id', $this->ancestors($plan->office))->where('head_id', $user->id)->exists();
        }
        $directory = $this->directory();
        $office = $directory->get($plan->office_id);
        $seen = [];
        $headed = false;
        while ($office) {
            if (isset($seen[$office->id])) {
                throw ValidationException::withMessages(['office_id' => 'The reporting structure contains a cycle.']);
            }
            $seen[$office->id] = true;
            $headed = $headed || $office->head_id === $user->id;
            $office = $directory->get($office->parent_office_id);
        }

        return $headed;
    }

    public function rootOfficeIds(EvaluationCycle $cycle): array
    {
        if ($cycle->usesUniversityOpcr()) {
            return $cycle->university_office_id ? [(int) $cycle->university_office_id] : [];
        }

        return Office::where('organization_scope', $cycle->multi_campus_enabled ? 'campus' : 'legacy')
            ->where('planning_level', 'office')->where('is_active', true)->pluck('id')->all();
    }

    public function rootForOffice(EvaluationCycle $cycle, Office $office): Office
    {
        $roots = $this->rootOfficeIds($cycle);
        foreach ($this->ancestors($office) as $id) {
            if (in_array($id, $roots, true)) {
                return Office::findOrFail($id);
            }
        }

        throw ValidationException::withMessages(['office_id' => 'This office has no reporting path to an OPCR root configured for this period.']);
    }

    public function nextProposalOffice(EvaluationCycle $cycle, Office $office): ?Office
    {
        $root = $this->rootForOffice($cycle, $office);

        return $root->is($office) ? null : $office->parentOffice;
    }

    public function firstProposalOffice(EvaluationCycle $cycle, Office $office, User $author): Office
    {
        $this->rootForOffice($cycle, $office);

        return (int) $office->head_id === $author->id ? ($this->nextProposalOffice($cycle, $office) ?? $office) : $office;
    }

    public function canPrepare(User $user, CommitmentPlan $plan): bool
    {
        if ($user->secondaryOfficeAppointment && (int) $user->office_id !== (int) $plan->office_id) {
            return false;
        }
        return $this->hasGrant($user, $plan->office) || $plan->prepared_by === $user->id || $plan->office->head_id === $user->id
            || ($plan->isPlannerAssigned() && $plan->employee_id === $user->id);
    }

    public function isOwner(User $user, Office $office): bool
    {
        if ($user->secondaryOfficeAppointment && (int) $user->office_id !== $office->id) {
            return false;
        }
        return $this->hasGrant($user, $office) || (int) $office->head_id === $user->id;
    }

    public function visiblePlans(User $user): Builder
    {
        $query = CommitmentPlan::query();
        if ($user->hasRole('Administrator')) {
            return $query;
        }

        $officeIds = $this->officePermissions($user)['plan'];

        return $query->where(function ($plans) use ($user, $officeIds) {
            $plans->where('prepared_by', $user->id)->orWhere('reviewer_id', $user->id)
                ->orWhere('employee_id', $user->id)->orWhereIn('office_id', $officeIds);
            if ($user->hasRole('Campus Director')) {
                $plans->orWhere(fn ($approved) => $this->approvedCampusPlans($approved, $user));
            }
        });
    }

    private function approvedCampusPlans(Builder $plans, User $director): Builder
    {
        $office = $director->office;

        return $plans->where('state', 'approved')->whereHas('office', function ($offices) use ($office) {
            if ($office?->campus_id !== null) {
                $offices->where('campus_id', $office->campus_id);
            } else {
                // Legacy campus numbers can be shared by unrelated office trees.
                $offices->whereKey($office?->id);
            }
        });
    }

    public function visiblePlanIds(User $user): array
    {
        return $this->rememberForGet($user, 'plans', fn () => $this->visiblePlans($user)->pluck('id')->all());
    }

    private function rememberForGet(User $user, string $scope, callable $resolve): array
    {
        $request = app()->bound('request') ? app('request') : null;
        if (! $request instanceof Request || ! $request->isMethod('GET')) {
            return $resolve();
        }

        // Reuse authorization lookups within a page, while writes always read current permissions.
        $key = self::class.'.'.$scope.'.'.$user->id.'.'.$user->office_id;
        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, $resolve());
        }

        return $request->attributes->get($key);
    }
}
