<?php

namespace App\Services;

use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\TargetDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Assignment authority is limited to documents bound to a verified campus root. */
class OpcrWorkspace
{
    public function __construct(private PlanningOrganization $organization) {}

    public function roots(User $user): Collection
    {
        if ($user->is_demo || !$user->hasAnyRole(['Campus Director', 'Planning Officer'])) {
            return collect();
        }

        return Office::where('planning_level', 'office')->where('is_active', true)
            ->whereIn('organization_scope', ['legacy', 'campus'])->whereNotNull('hierarchy_verified_at')
            ->with(['head', 'planningReviewer.roles', 'campusRecord', 'parentOffice'])->get()
            ->filter(function (Office $root) use ($user) {
                $director = $user->hasRole('Campus Director') && $root->head_id === $user->id
                    && $user->office_id === $root->id;
                try {
                    $planner = $user->hasRole('Planning Officer') && $this->organization->hasGrant($user, $root);
                    if ($planner && ($user->secondaryOfficeAppointment || $root->organization_scope === 'legacy')) {
                        $planner = $user->office && in_array($root->id, $this->organization->ancestors($user->office), true);
                    }
                    if (!$director && !$planner) return false;
                    $this->organization->verify($root);
                    return true;
                } catch (ValidationException) {
                    return false;
                }
            })->keyBy('id');
    }

    public function forCycle(Collection $roots, EvaluationCycle $cycle): Collection
    {
        if (!$cycle->planning_enabled || $cycle->usesUniversityOpcr()) return collect();

        return $roots->where('organization_scope', $cycle->multi_campus_enabled ? 'campus' : 'legacy');
    }

    public function uploadRoot(User $user, EvaluationCycle $cycle, ?int $requested): ?Office
    {
        $eligible = $this->forCycle($this->roots($user), $cycle);
        if ($requested) {
            abort_unless($eligible->has($requested), 403);
            return $eligible->get($requested);
        }
        if ($eligible->count() > 1) {
            throw ValidationException::withMessages(['workspace_office_id' => 'Choose the campus OPCR for this document.']);
        }
        abort_unless($eligible->isNotEmpty() || $user->hasAnyRole(['Administrator', 'Planning Officer']), 403);

        return $eligible->first();
    }

    public function documents(User $user, Collection $roots): Builder
    {
        return TargetDocument::where('path', '!=', '')
            ->when(!$user->hasRole('Administrator'), function (Builder $query) use ($user, $roots) {
                $query->where(function (Builder $allowed) use ($user, $roots) {
                    $allowed->whereIn('workspace_office_id', $roots->keys());
                    if ($user->hasRole('Planning Officer')) {
                        $allowed->orWhere(fn ($private) => $private->whereNull('workspace_office_id')->where('created_by', $user->id));
                    }
                });
            });
    }

    public function authorize(User $user, TargetDocument $document): void
    {
        if ($user->hasRole('Administrator')) return;
        if (!$document->workspace_office_id) {
            abort_unless($user->hasRole('Planning Officer') && $document->created_by === $user->id, 403);
            return;
        }
        abort_unless(!$document->isManual() && $this->forCycle($this->roots($user), $document->evaluationCycle)
            ->has($document->workspace_office_id), 403);
    }

    /** Only the direct divisions and their units may receive campus assignments. */
    public function officeIds(Office $root): array
    {
        $base = Office::where('organization_scope', $root->organization_scope)->where('campus_id', $root->campus_id)
            ->where('campus', $root->campus)->where('is_active', true)->whereNotNull('hierarchy_verified_at');
        $divisions = (clone $base)->where('planning_level', 'division')->where('parent_office_id', $root->id)->pluck('id');
        $units = $base->where('planning_level', 'unit')->whereIn('parent_office_id', $divisions)->pluck('id');

        return [$root->id, ...$divisions, ...$units];
    }
}
