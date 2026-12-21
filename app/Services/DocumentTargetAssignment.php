<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\Office;
use App\Models\PerformanceTarget;
use App\Models\SecondaryOfficeAppointment;
use App\Models\TargetDocumentDraft;
use App\Models\User;
use App\Notifications\PlanningNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DocumentTargetAssignment
{
    public function __construct(private CommitmentPlanning $planning, private GuidedTargetPlanning $guided) {}

    public function directory(User $actor, ?int $officeId = null): Collection
    {
        $people = User::with(['office.head.secondaryOfficeAppointment', 'office.parentOffice.parentOffice', 'roles',
            'secondaryOfficeAppointment.office.head.secondaryOfficeAppointment', 'secondaryOfficeAppointment.office.parentOffice.parentOffice', 'secondaryOfficeAppointment.role'])
            ->when($officeId, fn ($q) => $q->withRoleAtOffice($officeId, ['Employee'])->whereKeyNot($actor->id))
            ->when($officeId && $actor->is_demo, fn ($q) => $q->where('is_demo', true))
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'office_id', 'planning_duties', 'is_demo']);
        $directory = collect();
        foreach ($people as $person) {
            if (!$officeId || ($person->office_id === $officeId && $person->hasRole('Employee'))) {
                $directory->put($person->id, $person);
            }
            $appointment = $person->secondaryOfficeAppointment;
            if ($actor->is_demo || !$appointment?->office?->is_active || $appointment->office_id === $person->office_id
                || !in_array($appointment->role?->name, SecondaryOfficeAppointment::ROLES, true)
                || ($officeId && ($appointment->office_id !== $officeId || $appointment->role->name !== 'Employee'))) {
                continue;
            }
            // Resolve the appointment from the database; never trust a posted office or role.
            $alternate = clone $person;
            $alternate->setAttribute('office_id', $appointment->office_id)->syncOriginalAttribute('office_id');
            $alternate->setRelation('office', $appointment->office);
            $alternate->setRelation('roles', new \Illuminate\Database\Eloquent\Collection([$appointment->role]));
            $directory->put($person->id.'_office_'.$appointment->office_id.'_'.$appointment->role_id, $alternate);
        }
        return $directory;
    }

    public function recipients(User $actor, ?Collection $directory = null, ?array $scope = null): Collection
    {
        $people = ($directory ?? $this->directory($actor))->filter(function ($person, $key) use ($actor, $directory, $scope) {
            // AI personnel IDs identify a user, so do not send ambiguous alternate IDs.
            if ($directory === null && $key !== $person->id) return false;
            return $person->office?->is_active && $person->office->head_id && $person->office->hierarchy_verified_at && trim($person->planning_duties ?? '') !== ''
                && ($person->office->planning_level === 'unit'
                    || (!$actor->is_demo && $person->office->planning_level === 'office'
                        && $person->hasRole('Employee') && $person->office->head_id !== $person->id)
                    || ($person->office->planning_level === 'division' && ($person->office->head_id === $person->id
                        || (!$actor->is_demo && $person->hasRole('Employee')))))
                && ($scope ? in_array($person->office_id, $scope, true) : $this->planning->organization->isOwner($actor, $person->office))
                && (! $actor->is_demo || ($person->is_demo && $person->hasAnyRole(['Division Head', 'Unit Head', 'Employee'])));
        });
        return $directory === null ? new \Illuminate\Database\Eloquent\Collection($people->values()->all()) : $people;
    }

    public function director(User $actor, Office $root): ?User
    {
        if ($actor->is_demo || $root->planning_level !== 'office'
            || !$root->is_active || !$root->hierarchy_verified_at || !$this->planning->organization->isOwner($actor, $root)) {
            return null;
        }
        $head = $root->head;
        return $head && $head->office_id === $root->id && $head->hasRole('Campus Director')
            && filled($head->planning_duties) ? $head : null;
    }

    public function offices(User $actor, Office $root, ?array $scope = null): Collection
    {
        if ($actor->is_demo) {
            return collect();
        }
        return Office::whereIn('id', $scope ?? $this->planning->organization->ownedOfficeIds($actor))
            ->where('is_active', true)->whereNotNull('hierarchy_verified_at')->whereNotNull('head_id')
            ->where('organization_scope', $root->organization_scope)->where('campus_id', $root->campus_id)
            ->where('campus', $root->campus)
            ->with(['parentOffice', 'head.roles', 'head.secondaryOfficeAppointment.role'])->orderBy('name')->get()
            ->filter(function ($office) use ($root) {
                if (!$office->assignmentReportType()) return false;
                if ($office->planning_level === 'office') return $office->is($root);
                $division = $office->planning_level === 'unit' ? $office->parentOffice : $office;
                return $division?->planning_level === 'division' && $division->is_active && $division->head_id
                    && $division->hierarchy_verified_at && $division->parent_office_id === $root->id;
            })->values();
    }

    public function assign(TargetDocumentDraft $draft, CommitmentPlan $root, User $actor, array $data, array $shares, string $level = 'ipcr'): PerformanceTarget
    {
        return DB::transaction(function () use ($draft, $root, $actor, $data, $shares, $level) {
            $byOffice = $level !== 'ipcr';
            $this->planning->lockRoot($root);
            $draft = TargetDocumentDraft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
            $cascade = DocumentCascade::forDocument($draft->document, $actor);
            abort_unless($root->level === 'opcr' && ! $root->parent_id
                && $root->evaluation_cycle_id === $draft->document->evaluation_cycle_id
                && ($cascade ? $root->office_id === $cascade->rootId : $this->planning->organization->canPrepare($actor, $root)), 403);
            $approval = app(AssignmentApproval::class);
            $approval->openForAssignment($root, $actor, $cascade);
            $review = \Illuminate\Support\Arr::only($data, ['review_hierarchy', 'review_program', 'review_program_outcome']);
            $data = \Illuminate\Support\Arr::except($data, array_keys($review));
            abort_if($draft->performance_target_id || $draft->office_target_id, 422, 'This target was already assigned.');
            if (! in_array($data['measurement'], ['count', 'rate'], true)) {
                throw ValidationException::withMessages(['assignment' => 'Shared outputs and narrative targets require their existing accountability review; this form supports counts and percentage standards.']);
            }
            $shares = collect($shares)->filter(fn ($value) => $value !== null && $value !== '');
            if ($shares->keys()->contains(fn ($id) => !preg_match($byOffice ? '/^[1-9]\d*$/D' : '/^[1-9]\d*(?:_office_\d+_\d+)?$/D', (string)$id))) {
                throw ValidationException::withMessages(['assignment' => 'Choose recipients from the displayed list.']);
            }
            $director = $byOffice ? null : $this->director($actor, $root->office);
            $includesDirector = $director && $shares->has($director->id);
            $recipients = $byOffice ? $this->offices($actor, $root->office, $cascade?->officeIds)->toBase()->keyBy('id')->only($shares->keys()->all())
                : $this->recipients($actor, $this->directory($actor), $cascade?->officeIds)->only($shares->keys()->all());
            if ($includesDirector) {
                $recipients->put($director->id, $director);
            }
            if ($shares->isEmpty() || $recipients->count() !== $shares->count()) {
                throw ValidationException::withMessages(['assignment' => 'Select at least one eligible recipient under this OPCR. Check the selected office and personnel duties.']);
            }
            // Previously opened forms used a single office option. Resolve it without allowing a campus assignment.
            if ($level === 'office') {
                $level = $recipients->first()->assignmentReportType();
                if ($level === 'opcr') {
                    throw ValidationException::withMessages(['assignment' => 'Select OPCR explicitly to assign to the campus office.']);
                }
            }
            if ($byOffice && $recipients->contains(fn ($office) => $office->assignmentReportType() !== $level)) {
                throw ValidationException::withMessages(['assignment' => 'Choose a headed office that prepares the selected PCR.']);
            }
            $campusOffice = $byOffice && $level === 'opcr';
            $this->validateShares($data, $shares, $recipients);
            $appointmentShares = $shares->all();
            $shares = $recipients->mapWithKeys(fn ($person, $key) => [$person->id => $shares[$key]]);
            $branches = [];
            $paths = [];
            $this->planning->organization->verify($root->office);
            foreach ($recipients as $recipient) {
                $path = [];
                $office = $byOffice ? $recipient : $recipient->office;
                while (! $office->is($root->office)) {
                    if (isset($path[$office->id]) || !$office->parentOffice) {
                        throw ValidationException::withMessages(['assignment' => 'Choose a recipient under the selected campus OPCR.']);
                    }
                    $this->planning->organization->verify($office);
                    $path[$office->id] = $office;
                    $office = $office->parentOffice;
                }
                $path = array_reverse($path, true);
                if ($path && reset($path)->planning_level !== 'division') {
                    throw ValidationException::withMessages(['assignment' => 'Choose a division or unit recipient beneath this OPCR.']);
                }
                foreach ($path as $office) {
                    if ($byOffice && $recipient->id !== $office->id && $shares->has($office->id)) {
                        throw ValidationException::withMessages(['assignment' => 'Choose either the division or its units to avoid double counting.']);
                    }
                    $branches[$office->id] = $data['measurement'] === 'rate' ? $data['quantity']
                        : ($branches[$office->id] ?? 0) + (float) $shares[$recipient->id];
                }
                $paths[$recipient->id] = $path;
            }
            $departments = collect($paths)->filter()->map(fn ($path) => reset($path))->unique('id');
            $reason = $byOffice ? 'Office responsibility confirmed from the document.'
                : 'Document responsibility and personnel duties reviewed during assignment.';
            $directorOnly = $includesDirector && $recipients->count() === 1;
            $normalized = $departments->isEmpty() ? [...$data, 'scope_metadata' => [
                'coverage' => 'campus', 'campus_ids' => array_filter([$root->office->campus_id]), 'recipient_ids' => [$root->office_id],
                'entered_quantity' => $data['quantity'], 'quantity_basis' => 'total',
                'matching_reason' => $directorOnly ? 'Campus Director selected during assignment review.' : $reason,
            ]] : $this->guided->normalize($root, [...$data, 'coverage' => 'departments',
                'campus_ids' => $departments->pluck('campus_id')->filter()->unique()->values()->all(),
                'recipient_ids' => $departments->pluck('id')->all(), 'quantity_basis' => 'total', 'matching_reason' => $reason]);
            if ($directorOnly) $normalized['scope_metadata']['director_id'] = $director->id;
            if ($campusOffice) $normalized['scope_metadata']['office_only'] = $root->office_id;
            if (!$byOffice && !$directorOnly) {
                $directIds = array_keys(array_filter($paths, fn ($path) => !$path));
                if ($directIds) $normalized['scope_metadata']['direct_employee_ids'] = $directIds;
            }
            $source = $this->planning->addTarget($root, $actor, $normalized, cascade: $cascade);
            $approval->publish($root, $actor, $cascade);
            $basis = ['document_draft_id' => $draft->id, 'confirmed_by' => $actor->id, 'period_id' => $root->evaluation_cycle_id];
            $targets = [$root->office_id => $source];
            $plans = [$root->office_id => $root];
            $personalAssignments = [];
            foreach ($recipients as $recipient) {
                $parent = $root;
                $parentTarget = $source;
                foreach ($paths[$recipient->id] as $office) {
                    if (! isset($plans[$office->id])) {
                        $this->eligibility($parentTarget, $office->id, null, $actor, $reason);
                        $childLevel = ['division' => 'dpcr', 'unit' => 'upcr'][$office->planning_level] ?? abort(422);
                        $plan = $this->planning->createPlan($actor, $root->cycle, $office, $childLevel, $parent, documentAssignment: true, cascade: $cascade);
                        $plan->refresh();
                        $approval->openForAssignment($plan, $actor, $cascade);
                        abort_unless($plan->parent_id === $parent->id, 422);
                        $targets[$office->id] = $this->planning->addTarget($plan, $actor,
                            ['target' => $data['target'], 'quantity' => $branches[$office->id], 'weight' => $data['weight'],
                                'allocation_basis' => $basis + ['confirmed_quantity' => $branches[$office->id]]], $parentTarget, $cascade);
                        $approval->publish($plan, $actor, $cascade);
                        $plans[$office->id] = $plan;
                    }
                    $parent = $plans[$office->id];
                    $parentTarget = $targets[$office->id];
                }
                if (!$byOffice) {
                    $personalAssignments[] = $this->personalAssignment($parent, $parentTarget, $actor, $recipient,
                        $shares[$recipient->id], $basis, $reason, $cascade);
                }
            }
            $rules = app(TargetConflictRules::class);
            foreach ($plans as $officeId => $officePlan) {
                $rules->checkAssignment($officePlan, $targets[$officeId]);
            }
            $this->notifyEmployees($personalAssignments, $data['target']);
            foreach ($plans as $officePlan) {
                $label = $officePlan->level === 'dpcr' && $officePlan->office->assignmentReportType() === 'upcr'
                    ? 'UPCR' : $officePlan->level_label;
                $officePlan->office->head?->notify(new PlanningNotification($officePlan,
                    "New {$label} target for {$officePlan->office->name}: {$data['target']}. Review the allocation."));
            }
            $original = $draft->proposal;
            $reviewed = [...$original, 'original_extraction' => $original, 'cd_only' => $directorOnly, 'title' => $data['target'],
                'success_indicator' => $data['success_indicator'], 'target_value' => $data['quantity'],
                'unit_of_measure' => $data['unit'], 'weight' => $data['weight'], 'deadline' => $data['deadline']];
            foreach (['review_hierarchy' => 'goal_hierarchy', 'review_program' => 'program', 'review_program_outcome' => 'program_outcome'] as $key => $field) {
                if (array_key_exists($key, $review)) {
                    $reviewed[$field] = $review[$key];
                }
            }
            $draft->forceFill(['performance_target_id' => $source->id, 'proposal' => $reviewed])->save();
            $assignment = ['recipient_type' => $byOffice ? 'office' : 'individual', 'recipient_level' => $level, 'shares' => $appointmentShares];
            if ($cascade) {
                \App\Models\WorkflowAudit::record($draft->document, 'OPCR target reviewed and assigned', $original, [
                    'draft_id' => $draft->id, 'target_id' => $source->id, 'reviewed' => $data, 'details' => $review,
                    ...$assignment,
                ]);
            }
            $this->planning->event($root, $actor, 'Document target assigned and approved', ['document_draft_id' => $draft->id,
                'reviewed_target' => $data, 'reviewed_hierarchy' => $review, ...$assignment]);
            if (PcrSuggestions::enabled()) {
                DB::afterCommit(fn () => app(PcrSuggestions::class)->onAssignment($source->id));
            }

            return $source;
        });
    }

    private function validateShares(array $data, Collection $shares, Collection $recipients): void
    {
        if ($data['measurement'] === 'count') {
            $total = (int) round($data['quantity'] * 100);
            $allocated = $shares->sum(fn ($value) => (int) round($value * 100));
            if ($allocated !== $total) {
                $difference = abs($allocated - $total) / 100;
                $correction = $allocated > $total ? "Reduce the allocations by $difference" : "Allocate the remaining $difference";
                throw ValidationException::withMessages(['assignment' => 'Allocated '.($allocated / 100).' of '.($total / 100).' '.$data['unit'].'. '.$correction.' before assigning.']);
            }
            if ($data['whole_numbers'] && $shares->contains(fn ($value) => floor((float) $value) !== (float) $value)) {
                throw ValidationException::withMessages(['assignment' => 'Use whole numbers for each recipient.']);
            }
        } elseif ($shares->contains(fn ($value) => (float) $value !== (float) $data['quantity'])) {
            throw ValidationException::withMessages(['assignment' => 'Each recipient must receive the full '.$data['quantity'].'% standard. Do not split a rate.']);
        }
        if ($recipients->pluck('id')->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['assignment' => 'Choose one appointment per person for this target to avoid counting the same output twice.']);
        }
    }

    private function personalAssignment(CommitmentPlan $parent, PerformanceTarget $target, User $actor, User $person,
        float $quantity, array $basis, string $reason, ?DocumentCascade $cascade): array
    {
        $this->eligibility($target, $person->office_id, $person->id, $actor, $reason);
        $personal = $this->planning->createPlan($actor, $parent->cycle, $person->office, 'ipcr', $parent, $person,
            $person->office->head_id === $person->id ? 'Personal deliverable assigned from the uploaded source at the head’s actual office level.' : null,
            documentAssignment: true, cascade: $cascade);
        abort_unless($personal->parent_id === $parent->id, 422, 'Check the existing IPCR parent plan before assigning.');
        $approval = app(AssignmentApproval::class);
        $approval->openForAssignment($personal, $actor, $cascade);
        $line = $this->planning->addTarget($personal, $actor, ['target' => $target->target,
            'quantity' => $quantity, 'weight' => $target->weight,
            'allocation_basis' => $basis + ['confirmed_quantity' => $quantity]], $target, $cascade);
        $approval->publish($personal, $actor, $cascade);
        app(TargetConflictRules::class)->checkAssignment($personal, $line);

        return [$person, $personal];
    }

    private function notifyEmployees(array $assignments, string $title): void
    {
        foreach ($assignments as [$person, $personal]) {
            $person->notify(new PlanningNotification($personal, "New IPCR target for {$person->office->name}: $title. Review and accept your targets."));
        }
    }

    public function delegate(PerformanceTarget $target, User $actor, array $allocations): void
    {
        DB::transaction(function () use ($target, $actor, $allocations) {
            $parent = $target->plan ?? abort(404);
            $cycle = $parent->cycle()->lockForUpdate()->firstOrFail();
            $this->planning->lockRoot($parent);
            $parent = CommitmentPlan::lockForUpdate()->findOrFail($parent->id);
            $parent->setRelation('cycle', $cycle);
            $parent->setRelation('office', $parent->office()->lockForUpdate()->firstOrFail());
            $cascade = DocumentCascade::forOfficeHead($parent, $actor);
            $parent->setRelation('report', $parent->report()->lockForUpdate()->firstOrFail());
            $target->refresh();
            $cycle->ensurePcrCreationOpen();
            $this->planning->organization->verify($parent->office);
            if (!$parent->canDelegate($actor, $target) || $parent->openAmendment()
                || $this->planning->summary($target)['outputs']->isNotEmpty()
                || $target->evaluations()->exists() || $target->hasAssignedChildren()
                || PerformanceTarget::currentPlanningRevision()->where('parent_target_id', $target->id)->exists()) {
                throw ValidationException::withMessages(['assignment' =>
                    'Accept the current office plan first. Only unassigned targets without recorded work, ratings or a pending amendment can be delegated.']);
            }
            $shares = collect($allocations)->filter(fn ($value) => filled($value));
            $people = $this->directory($actor, $parent->office_id)->only($shares->keys()->all());
            if ($shares->isEmpty() || $people->count() !== $shares->count()) {
                throw ValidationException::withMessages(['assignment' => 'Choose employees from your active office. Refresh the page if an appointment has changed.']);
            }
            if ($missing = $people->first(fn ($person) => blank($person->planning_duties))) {
                throw ValidationException::withMessages(['assignment' => $missing->name.' has no recorded duties. Choose another employee or ask the Planning Officer to update their duties.']);
            }
            $this->validateShares($target->only(['quantity', 'measurement', 'whole_numbers', 'unit']), $shares, $people);
            if (PerformanceTarget::where('root_target_id', $target->root_target_id)
                ->whereHas('plan', fn ($q) => $q->whereIn('employee_id', $people->pluck('id'))
                    ->whereColumn('commitment_plans.revision', 'performance_targets.plan_revision'))->exists()) {
                throw ValidationException::withMessages(['assignment' => 'An employee already has this target under another appointment. Choose a different employee.']);
            }
            $basis = ['confirmed_by' => $actor->id, 'period_id' => $cycle->id,
                'delegated_from' => $target->id, 'override_reason' => 'Office head assigned the employee and quantity. SPMS verified office membership and the presence of recorded duties.'];
            $assignments = [];
            foreach ($people as $key => $person) {
                $assignments[] = $this->personalAssignment($parent, $target, $actor, $person, $shares[$key],
                    $basis, $basis['override_reason'], $cascade);
            }
            $this->planning->event($parent, $actor, 'Office target delegated to employees', [
                'target_id' => $target->id, 'shares' => $shares->all(),
            ]);
            $this->notifyEmployees($assignments, $target->target);
            if (PcrSuggestions::enabled()) {
                DB::afterCommit(fn () => app(PcrSuggestions::class)->onAssignment($target->root_target_id));
            }
        });
    }

    private function eligibility(PerformanceTarget $source, int $office, ?int $person, User $actor, string $reason): void
    {
        if (DB::table('target_eligibilities')->where('performance_target_id', $source->id)
            ->where('office_id', $office)->where('employee_id', $person)->exists()) {
            return;
        }
        DB::table('target_eligibilities')->insertOrIgnore(['performance_target_id' => $source->id, 'office_id' => $office,
            'employee_id' => $person, 'reason' => $reason, 'confirmed_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
    }
}
