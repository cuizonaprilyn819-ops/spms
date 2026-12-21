<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\Dpcr;
use App\Models\EvaluationCycle;
use App\Models\Ipcr;
use App\Models\Office;
use App\Models\OfficeTarget;
use App\Models\Opcr;
use App\Models\PerformanceTarget;
use App\Models\PlanningEvent;
use App\Models\PlanningOutput;
use App\Models\Upcr;
use App\Models\User;
use App\Notifications\PlanningNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CommitmentPlanning
{
    public const REPORTS = ['opcr' => Opcr::class, 'dpcr' => Dpcr::class, 'upcr' => Upcr::class, 'ipcr' => Ipcr::class];

    public function __construct(public PlanningOrganization $organization, public TargetAllocation $allocation) {}

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['planning' => $message]);
    }

    public function lockRoot(CommitmentPlan $plan): void
    {
        $seen = [];
        while ($plan->parent_id) {
            if (isset($seen[$plan->id])) {
                $this->fail('The report lineage contains a cycle.');
            }
            $seen[$plan->id] = true;
            $plan = $plan->parent;
        }
        CommitmentPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
    }

    public static function legacyOnly(?EvaluationCycle $cycle): void
    {
        abort_if($cycle?->planning_enabled, 422, 'This period uses Commitment Planning. Create and cascade commitments there.');
    }

    public function event(?CommitmentPlan $plan, User $actor, string $action, array $data = []): void
    {
        PlanningEvent::create(['commitment_plan_id' => $plan?->id, 'actor_id' => $actor->id, 'action' => $action, 'data' => $data]);
    }

    public function writable(CommitmentPlan $plan): void
    {
        if (! $plan->cycle->planning_enabled || ! $plan->cycle->isOpen()) {
            $this->fail('This planning period is not open.');
        }
        if ($plan->state !== 'draft') {
            $this->fail('Return or amend this plan before changing its commitments.');
        }
    }

    public function createPlan(User $actor, EvaluationCycle $cycle, Office $office, string $level, ?CommitmentPlan $parent, ?User $employee = null, ?string $reason = null, bool $documentAssignment = false, ?DocumentCascade $cascade = null): CommitmentPlan
    {
        $shared = $documentAssignment && $cascade?->allows($actor, $cycle, $office);
        if ($cascade?->delegatingPlanId) {
            abort_unless($shared && $level === 'ipcr' && $parent?->id === $cascade->delegatingPlanId
                && $employee?->hasRole('Employee') && !$actor->is($employee), 403);
        }
        if (!$shared && $level !== 'ipcr' && ! $actor->hasAnyRole(['Administrator', 'Planning Officer'])) {
            abort_unless($level === $actor->planningCommitmentType(), 403, 'Prepare the organizational report assigned to your role and office level.');
        }
        $reviewOnAssignment = $documentAssignment && DB::transactionLevel() > 0 && $level === 'opcr' && !$parent
            && $office->organization_scope === 'campus' && $actor->hasRole('Planning Officer');
        $directIpcr = $documentAssignment && DB::transactionLevel() > 0 && $level === 'ipcr'
            && ($shared || $actor->hasAnyRole(['Administrator', 'Planning Officer'])) && $parent?->office_id === $office->id
            && $parent->isPlannerAssigned() && in_array($office->organization_scope, ['campus', 'legacy'], true);
        $directorIpcr = $directIpcr && $parent->level === 'opcr' && $office->head_id === $employee?->id
            && $employee?->hasRole('Campus Director') && $actor->hasRole('Planning Officer');
        return DB::transaction(function () use ($actor, $cycle, $office, $level, $parent, $employee, $reason, $reviewOnAssignment, $directIpcr, $directorIpcr, $shared) {
            $cycle = EvaluationCycle::whereKey($cycle->id)->lockForUpdate()->firstOrFail();
            if (! $cycle->planning_enabled || ! $cycle->isOpen()) {
                $this->fail('Choose an open period with commitment planning enabled.');
            }
            $cycle->ensurePcrCreationOpen();
            $this->organization->verify($office);
            if (! $cycle->multi_campus_enabled && $office->organization_scope !== 'legacy') {
                $this->fail('Use an activated multi-campus period for university and campus offices. Existing periods retain their workflow.');
            }
            $rootOffice = $this->organization->rootForOffice($cycle, $office);
            abort_if(!$shared && $actor->secondaryOfficeAppointment && (int) $actor->office_id !== $office->id, 403, 'Switch to the office preparing this plan.');
            if ($level !== 'ipcr' && $employee) {
                $this->fail('Choose a person only for an IPCR; organizational plans belong to their office.');
            }
            abort_unless($shared || $this->organization->isOwner($actor, $office) || ($level === 'ipcr' && $employee?->is($actor)), 403);
            $reviewerId = $office->planning_reviewer_id;
            // Unit and division employees report to their own head. Keep the
            // designated reviewer for the head's IPCR and campus-level staff.
            if ($directIpcr && $office->head_id !== $employee?->id
                && (($employee?->hasRole('Employee') && in_array($parent->level, ['upcr', 'dpcr'], true))
                    || $office->planningReviewer?->hasRole('Campus Director'))) {
                $reviewerId = $office->head_id;
            }
            if (($reviewerId === $actor->id && !$shared && !$reviewOnAssignment && !$directorIpcr) || ($employee && $reviewerId === $employee->id)) {
                $this->fail('Assign a reviewer who is separate from the preparer and ratee.');
            }
            if ($level === 'opcr') {
                $campusChild = $cycle->usesUniversityOpcr() && $office->organization_scope === 'campus';
                if ($campusChild) {
                    if (! $parent || $parent->level !== 'opcr' || $parent->parent_id || $parent->evaluation_cycle_id !== $cycle->id || $parent->office_id !== $cycle->university_office_id || (int) $office->parent_office_id !== $parent->office_id) {
                        $this->fail('A campus OPCR must select this period’s university OPCR.');
                    }
                } elseif ($parent || ! $rootOffice->is($office)) {
                    $this->fail('Start with the configured OPCR root for this period. Campus-based periods start at Campus OPCR.');
                }
                if ($office->planning_level !== 'office' || $employee) {
                    $this->fail('An OPCR belongs to a verified top-level office.');
                }
            } else {
                if (! $parent || $parent->evaluation_cycle_id !== $cycle->id) {
                    $this->fail('Select the parent commitment from the same period.');
                }
                $expected = ['dpcr' => ['opcr', 'division'], 'upcr' => ['dpcr', 'unit']];
                if ($cycle->multi_campus_enabled && ($level !== 'ipcr') && ($office->organization_scope !== 'campus' || ($level === 'dpcr' && $parent->office->organization_scope !== 'campus'))) {
                    $this->fail('Use a verified campus branch beneath its campus OPCR.');
                }
                if (isset($expected[$level]) && ($parent->level !== $expected[$level][0] || $office->planning_level !== $expected[$level][1] || (int) $office->parent_office_id !== $parent->office_id)) {
                    $this->fail('The selected report does not follow this office’s reporting structure.');
                }
                if ($level === 'ipcr') {
                    if (! $employee || (int) $employee->office_id !== $office->id || ! trim($employee->planning_duties ?? '')) {
                        $this->fail('Record the employee’s office and verified duties first.');
                    }
                    $ordinary = $parent->level === 'upcr' && $parent->office_id === $office->id;
                    if ($directIpcr && (($parent->level === 'dpcr' && $office->planning_level === 'division')
                        || ($parent->level === 'opcr' && $office->planning_level === 'office'))
                        && $employee->hasRole('Employee') && $office->head_id !== $employee->id) {
                        $ordinary = true;
                    }
                    $head = $office->head_id === $employee->id && $parent->office_id === $office->id && $parent->level === ['office' => 'opcr', 'division' => 'dpcr', 'unit' => 'upcr'][$office->planning_level];
                    if (! $ordinary && (! $head || ! trim($reason ?? ''))) {
                        $this->fail('An employee needs their unit UPCR; a head’s actual-level IPCR needs an explanation.');
                    }
                }
            }
            $existing = CommitmentPlan::where('evaluation_cycle_id', $cycle->id)->where('office_id', $office->id)->where('level', $level)->where('employee_id', $employee?->id)->first();
            if ($existing) {
                return $existing;
            }
            $model = self::REPORTS[$level] ?? abort(422);
            // The assigner is recorded on the plan and its events. The ratee owns the new report.
            $reportOwner = $shared ? ($employee?->id ?? $office->head_id) : $actor->id;
            $data = ['title' => strtoupper($level).' · '.$office->name.($employee ? ' · '.$employee->name : ''), 'prepared_by' => $reportOwner, 'status' => 'draft'];
            if ($level === 'opcr') {
                $data += ['office_id' => $office->id, 'evaluation_cycle_id' => $cycle->id];
            }
            if ($level === 'dpcr') {
                $data += ['opcr_id' => $parent->report_id, 'office_id' => $office->id, 'employee_id' => $office->head_id];
            }
            if ($level === 'upcr') {
                $data += ['dpcr_id' => $parent->report_id, 'office_id' => $office->id, 'employee_id' => $office->head_id];
            }
            if ($level === 'ipcr') {
                $data += ['upcr_id' => $parent->level === 'upcr' ? $parent->report_id : null, 'office_id' => $office->id, 'employee_id' => $employee->id];
            }
            $report = new $model;
            $report->forceFill($data)->save();
            $plan = CommitmentPlan::create(['report_type' => $model, 'report_id' => $report->id, 'evaluation_cycle_id' => $cycle->id, 'office_id' => $office->id, 'employee_id' => $employee?->id, 'parent_id' => $parent?->id, 'prepared_by' => $actor->id, 'reviewer_id' => $reviewerId, 'level' => $level, 'head_exception_reason' => $reason]);
            $this->event($plan, $actor, 'Plan created');

            return $plan;
        });
    }

    public function addTarget(CommitmentPlan $plan, User $actor, array $data, ?PerformanceTarget $parent = null, ?DocumentCascade $cascade = null): PerformanceTarget
    {
        abort_unless($cascade?->allows($actor, $plan->cycle, $plan->office) || $this->organization->canPrepare($actor, $plan), 403);

        return DB::transaction(function () use ($plan, $actor, $data, $parent) {
            $this->lockRoot($plan);
            $plan = CommitmentPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $this->writable($plan);
            if ($plan->cycle->multi_campus_enabled && ! $plan->parent_id && empty($data['scope_metadata'])) {
                $this->fail('Use guided target setting to confirm coverage, departments and quantity basis.');
            }
            if ($plan->parent_id && ! $parent) {
                $this->fail('Select a relevant target from the parent plan.');
            }
            if (! $parent && $plan->targets()->where('target', $data['target'])->where('success_indicator', $data['success_indicator'])->where('source_evidence', $data['source_evidence'])->exists()) {
                $this->fail('This source target is already in the OPCR draft.');
            }
            if ($parent) {
                if ($parent->commitment_plan_id !== $plan->parent_id || $parent->plan_revision !== $plan->parent->revision) {
                    $this->fail('Select a target from the current parent revision.');
                }
                if (! $this->eligible($parent, $plan)) {
                    $this->fail('The parent head must confirm this target’s relevance to the office or employee first.');
                }
                $data['scope_metadata'] = $parent->scope_metadata;
                if ($plan->targets()->where('root_target_id', $parent->root_target_id ?: $parent->id)->exists()) {
                    $this->fail('This target is already included. Amend the draft rather than fetching it twice.');
                }
                foreach (['measurement', 'unit', 'whole_numbers', 'standards', 'deadline', 'source_evidence', 'success_indicator'] as $key) {
                    $data[$key] = $parent->$key;
                }
                $data['source_revision'] = $parent->plan->revision;
                $data['parent_target_id'] = $parent->id;
                app(GuidedTargetPlanning::class)->assertDepartmentShare($parent, $plan, (float) $data['quantity']);
                $data['root_target_id'] = $parent->root_target_id ?: $parent->id;
                if ($parent->measurement === 'rate') {
                    $data['quantity'] = $parent->quantity;
                }
                if ($parent->measurement === 'shared') {
                    $data['quantity'] = 1;
                }
                if (! empty($data['contributes_only'])) {
                    if ($parent->measurement !== 'shared') {
                        $this->fail('Contribution-only targets are for shared outputs.');
                    }
                    $data['quantity'] = 0;
                }
            }
            if (($data['whole_numbers'] ?? true) && $data['measurement'] === 'count' && floor((float) $data['quantity']) !== (float) $data['quantity']) {
                $this->fail('Enter a whole number for this output.');
            }
            if ($data['measurement'] === 'rate' && (float) $data['quantity'] > 100) {
                $this->fail('A percentage standard cannot exceed 100%.');
            }
            if ($data['measurement'] === 'shared' && ! $parent) {
                $data['quantity'] = 1;
            }
            $plan->cycle->validateSchedule($data);
            $target = $plan->report->performanceTargets()->create([...$data, 'commitment_plan_id' => $plan->id, 'plan_revision' => $plan->revision, 'created_by' => $actor->id, 'weight' => $data['weight'] ?? 0]);
            if (! $parent) {
                $target->update(['root_target_id' => $target->id]);
            }
            $this->event($plan, $actor, 'Target drafted', ['target_id' => $target->id]);
            app(GuidedTargetPlanning::class)->syncEligibility($target, $actor);
            $plan->update(['agreed_at' => null]);

            return $target;
        });
    }

    public function eligible(PerformanceTarget $source, CommitmentPlan $destination): bool
    {
        if (!$this->fitsScope($source, $destination)) return false;
        $q = DB::table('target_eligibilities')->where('performance_target_id', $source->id)->where('office_id', $destination->office_id);

        return $destination->level === 'ipcr' ? $q->where('employee_id', $destination->employee_id)->exists() : $q->whereNull('employee_id')->exists();
    }

    private function fitsScope(PerformanceTarget $source, CommitmentPlan $destination, ?Collection $offices = null): bool
    {
        if (isset($source->scope_metadata['direct_employee_ids']) && $source->plan->level === 'opcr' && $destination->level === 'ipcr') {
            return $destination->office_id === $source->plan->office_id
                && in_array($destination->employee_id, $source->scope_metadata['direct_employee_ids'], true);
        }
        if (isset($source->scope_metadata['office_only']) && $destination->office_id !== $source->scope_metadata['office_only']) {
            return false;
        }
        if (isset($source->scope_metadata['direct_employee_id']) && $destination->level === 'ipcr'
            && $source->plan->level === 'opcr' && $destination->employee_id !== $source->scope_metadata['direct_employee_id']) {
            return false;
        }
        if (isset($source->scope_metadata['director_id']) && ($destination->level !== 'ipcr'
            || $destination->employee_id !== $source->scope_metadata['director_id'] || $destination->office_id !== $source->plan->office_id)) {
            return false;
        }
        if ($source->scope_metadata) {
            $recipients = $offices?->only($source->scope_metadata['recipient_ids'])
                ?? Office::whereIn('id', $source->scope_metadata['recipient_ids'])->get();
            $branch = $this->organization->ancestors($destination->office);
            $relevant = $recipients->contains(fn ($o) => in_array($destination->office_id, $this->organization->ancestors($o), true) || in_array($o->id, $branch, true));
            if (! $relevant) {
                return false;
            }
        }

        return true;
    }

    public function draftSources(CommitmentPlan $plan): Collection
    {
        $parent = $plan->parent;
        $lines = $parent->targets()->get()->each(fn ($t) => $t->setRelation('plan', $parent));
        if ($lines->isEmpty()) return collect();

        $eligible = DB::table('target_eligibilities')->whereIn('performance_target_id', $lines->modelKeys())
            ->get()->groupBy('performance_target_id');
        $recipientIds = $lines->flatMap(fn ($t) => $t->scope_metadata['recipient_ids'] ?? [])->unique();
        $offices = $recipientIds->isEmpty() ? collect() : Office::whereKey($recipientIds->all())->with('parentOffice.parentOffice')->get()->keyBy('id');
        $employee = $plan->level === 'ipcr' ? $plan->employee_id : null;
        $lines = $lines->filter(fn ($t) => $eligible->get($t->id, collect())->contains(fn ($row) =>
            $row->office_id === $plan->office_id && $row->employee_id === $employee)
            && $this->fitsScope($t, $plan, $offices));
        if ($lines->isEmpty()) return collect();

        $drivers = DB::table('planning_drivers')->whereIn('performance_target_id', $lines->modelKeys())->get()->groupBy('performance_target_id');
        $summaries = $this->summaries($lines, totalsOnly: true);

        return $lines->map(fn ($t) => [
            'target' => $t, 'eligible' => true, 'summary' => $summaries[$t->id],
            'suggestion' => $this->suggestFromRows($t, $drivers->get($t->id, collect()), $eligible->get($t->id)),
        ]);
    }

    public function used(PerformanceTarget $parent, ?int $exceptPlan = null): float
    {
        $sourceIds = [$parent->id];
        $previous = $parent;
        while ($previous->supersedes_id) {
            $previous = PerformanceTarget::findOrFail($previous->supersedes_id);
            $sourceIds[] = $previous->id;
        }

        return (float) PerformanceTarget::whereIn('parent_target_id', $sourceIds)
            ->where('contributes_only', false)
            ->whereHas('plan', fn ($q) => $q->whereNotNull('approved_revision')->when($exceptPlan, fn ($q) => $q->where('id', '!=', $exceptPlan)))
            ->get()->filter(fn ($t) => $t->plan_revision === $t->plan->approved_revision)->sum('quantity');
    }

    public function suggestion(PerformanceTarget $parent): array
    {
        return $this->suggestFromRows($parent, DB::table('planning_drivers')->where('performance_target_id', $parent->id)->get(),
            $parent->measurement === 'count' ? DB::table('target_eligibilities')->where('performance_target_id', $parent->id)->get() : collect());
    }

    private function suggestFromRows(PerformanceTarget $parent, Collection $rows, Collection $eligible): array
    {
        $drivers = [];
        foreach ($rows as $d) {
            $drivers[$d->id] = ['value' => (float) $d->value, 'capacity' => $d->capacity === null ? null : (float) $d->capacity, 'office_id' => $d->office_id, 'employee_id' => $d->employee_id, 'name' => $d->name, 'source' => $d->source, 'valid_until' => $d->valid_until];
        }
        if ($parent->measurement !== 'count') {
            return ['drivers' => $drivers, 'shares' => [], 'unallocated' => null];
        }
        $missing = $eligible->contains(fn ($e) => ! $rows->contains(fn ($r) => $r->office_id === $e->office_id && $r->employee_id === $e->employee_id && $r->valid_until >= today()->toDateString()));
        if ($missing || $rows->contains(fn ($r) => $r->valid_until < today()->toDateString())) {
            return ['drivers' => $drivers, 'shares' => [], 'unallocated' => $parent->quantity, 'requires_manual' => 'Record current inputs for every eligible recipient, or enter quantities manually.'];
        }

        return [...$this->allocation->suggest((float) $parent->quantity, $drivers, $parent->whole_numbers), 'drivers' => $drivers];
    }

    public function reviewedShares(PerformanceTarget $source, ?int $exceptPlan = null): float
    {
        $ids = [$source->id];
        $old = $source;
        while ($old->supersedes_id) {
            $old = PerformanceTarget::findOrFail($old->supersedes_id);
            $ids[] = $old->id;
        }

        return PerformanceTarget::whereIn('parent_target_id', $ids)->with('plan')->get()->groupBy('commitment_plan_id')->sum(function ($lines) use ($source, $exceptPlan) {
            $plan = $lines->first()->plan;
            if ($plan->id === $exceptPlan) {
                return 0;
            }
            $reviewed = $plan->state === 'endorsed' ? $lines->first(fn ($t) => $t->plan_revision === $plan->revision && $t->parent_target_id === $source->id && ! $t->needs_reconciliation) : null;
            $effective = $reviewed ?? $lines->first(fn ($t) => $t->plan_revision === $plan->approved_revision);

            return $effective && ! $effective->contributes_only ? (float) $effective->quantity : 0;
        });
    }

    public function submit(CommitmentPlan $plan, User $actor): void
    {
        abort_unless($this->organization->canPrepare($actor, $plan), 403);
        DB::transaction(function () use ($plan, $actor) {
            $this->lockRoot($plan);
            $plan = CommitmentPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $this->writable($plan);
            if (! $plan->targets()->exists() || $plan->targets()->where('needs_reconciliation', true)->exists()) {
                $this->fail('Add and reconcile the plan’s target lines before submitting.');
            }
            $plan->update(['state' => 'submitted']);
            app(PcrCompliance::class)->recordSubmission($plan->report, 'commitment');
            $this->event($plan, $actor, 'Commitments submitted');
            $plan->reviewer->notify(new PlanningNotification($plan, 'Commitments are ready for your review.'));
            if (config('spms.target_assistance.enabled')) {
                DB::afterCommit(fn () => app(TargetConflictReview::class)->scan($plan->fresh(), $actor, true, true));
            }
        });
    }

    public function approve(CommitmentPlan $plan, User $actor, array $external = []): void
    {
        abort_unless($actor->id === $plan->reviewer_id && $actor->id !== $plan->prepared_by && $actor->id !== $plan->employee_id, 403);
        abort_if($actor->secondaryOfficeAppointment && (int) $actor->office_id !== (int) $plan->office->parent_office_id, 403, 'Switch to the office reviewing this plan.');
        DB::transaction(function () use ($plan, $actor, $external) {
            $this->lockRoot($plan);
            // All siblings acquire the same parent lock before reserving quantities.
            if ($plan->parent_id) {
                CommitmentPlan::whereKey($plan->parent_id)->lockForUpdate()->firstOrFail();
            }
            $plan = CommitmentPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            if ($actor->hasRole('Campus Director')) {
                abort_unless(app(TargetHierarchy::class)->isParentOfficeHead($actor, $plan->office), 403);
            }
            if (! $plan->cycle->isOpen() || ! $plan->cycle->planning_enabled || ! in_array($plan->state, ['submitted', 'endorsed'], true)) {
                $this->fail('Only submitted commitments in an open planning period can be approved.');
            }
            if ($plan->level === 'ipcr' && ! $plan->agreed_at) {
                $this->fail('The employee must record agreement before commitment approval.');
            }
            $internal = $plan->level === 'opcr' && $plan->report->internalReviewOnly();
            if ($internal) $external = [];
            if (!$internal && $plan->level === 'opcr' && (empty($external['pmt_reviewer']) || empty($external['university_approver']) || empty($external['evidence']) || empty($external['approved_on']))) {
                $this->fail('Record the named PMT review and university approval evidence first.');
            }
            $awaitingParent = $plan->parent_id && $plan->parent->state !== 'approved';
            app(TargetConflictReview::class)->assertApproval($plan, $actor);
            if ($plan->targets->groupBy('root_target_id')->contains(fn ($lines) => $lines->count() > 1)) {
                $this->fail('Keep one target line per OPCR source lineage in each plan.');
            }
            foreach ($plan->targets as $target) {
                if ($target->needs_reconciliation) {
                    $this->fail('Reconcile changed parent targets before approval.');
                }
                if (! $awaitingParent && $target->measurement === 'count' && $this->reviewedShares($target) > $target->quantity) {
                    $this->fail('Existing confirmed child shares exceed this revised quantity. Reconcile allocations before approval.');
                }
                if ($plan->parent_id) {
                    $parent = $target->parentTarget;
                    if (! $parent || $parent->plan_revision !== $plan->parent->revision || $target->source_revision !== $plan->parent->revision || ! $this->eligible($parent, $plan)) {
                        $this->fail('The source revision or eligibility changed. Refresh and reconcile this target.');
                    }
                    if ($parent->measurement === 'count') {
                        app(GuidedTargetPlanning::class)->assertDepartmentShare($parent, $plan, (float) $target->quantity);
                        $this->allocation->assertAvailable((float) $parent->quantity, $awaitingParent ? 0 : $this->reviewedShares($parent, $plan->id), (float) $target->quantity);
                    }
                    $driver = DB::table('planning_drivers')->where('performance_target_id', $parent->id)->where('office_id', $plan->office_id)->where('employee_id', $plan->employee_id)->whereDate('valid_until', '>=', today())->first();
                    if ($parent->measurement === 'count' && $driver?->capacity !== null && $target->quantity > (float) $driver->capacity) {
                        $this->fail('The share exceeds recorded capacity. Record and explain a revised capacity before approval.');
                    }
                    if (! $awaitingParent && $parent->measurement === 'shared' && ! $target->contributes_only && $this->reviewedShares($parent, $plan->id) > 0) {
                        $this->fail('A shared output already has an accountable owner at this level. Record other involvement as a contribution.');
                    }
                }
            }
            if ($awaitingParent) {
                $plan->update(['state' => 'endorsed']);
                $this->event($plan, $actor, 'Reviewed; awaiting parent commitment approval', $external);
                User::find($plan->prepared_by)?->notify(new PlanningNotification($plan, 'Your reviewer endorsed this draft. It is not confirmed until its parent commitments are approved.'));

                return;
            }
            $plan->update(['state' => 'approved', 'approved_at' => now(), 'approved_revision' => $plan->revision]);
            $this->event($plan, $actor, $internal ? 'Campus commitments reviewed' : 'Commitments approved', $external);
            $this->project($plan);
            User::find($plan->prepared_by)?->notify(new PlanningNotification($plan, $internal ? 'Campus commitments reviewed. Performance ratings will follow.' : 'Commitments approved. Final performance review remains separate.'));
            foreach (CommitmentPlan::where('parent_id', $plan->id)->where('state', 'endorsed')->get() as $reviewedChild) {
                $evidence = $reviewedChild->events()->where('action', 'Reviewed; awaiting parent commitment approval')->first()?->data ?? [];
                $this->approve($reviewedChild, $reviewedChild->reviewer, [...$evidence, 'published_after_parent_approval' => true]);
            }
        });
    }

    public function amend(CommitmentPlan $plan, User $actor, string $reason): void
    {
        abort_unless($this->organization->canPrepare($actor, $plan), 403);
        DB::transaction(function () use ($plan, $actor, $reason) {
            $this->lockRoot($plan);
            $plan = CommitmentPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            if (! $plan->cycle->isOpen() || $plan->state !== 'approved') {
                $this->fail('Only an approved plan in an open period can be amended.');
            }
            if ($plan->report->isFinished()) {
                $this->fail('The final performance report is archived. Use a later period rather than changing its commitments.');
            }
            if ($plan->openAmendment()) $this->fail('Resolve the pending amendment before starting a new plan revision.');
            $old = $plan->targets()->get();
            $plan->update(['state' => 'draft', 'revision' => $plan->revision + 1, 'approved_at' => null, 'agreed_at' => null]);
            foreach ($old as $target) {
                $copy = $target->replicate();
                $copy->plan_revision = $plan->revision;
                $copy->supersedes_id = $target->id;
                $copy->save();
                if (! $target->parent_target_id) {
                    $copy->update(['root_target_id' => $target->root_target_id ?: $target->id]);
                }
                foreach (['target_eligibilities', 'planning_drivers'] as $table) {
                    foreach (DB::table($table)->where('performance_target_id', $target->id)->get() as $row) {
                        $attributes = (array) $row;
                        unset($attributes['id']);
                        DB::table($table)->insert([...$attributes, 'performance_target_id' => $copy->id]);
                    }
                }
            }
            $frontier = [$plan->id];
            while ($frontier) {
                $children = CommitmentPlan::whereIn('parent_id', $frontier)->get();
                foreach ($children as $child) {
                    $child->targets()->update(['needs_reconciliation' => true]);
                    if ($child->state === 'endorsed') {
                        $child->update(['state' => 'draft', 'agreed_at' => null]);
                    }
                    $this->event($child, $actor, 'Parent revision needs reconciliation', ['parent_plan_id' => $plan->id, 'reason' => $reason]);
                }
                $frontier = $children->modelKeys();
            }
            $this->event($plan, $actor, 'Amendment opened', ['reason' => $reason, 'revision' => $plan->revision]);
        });
    }

    /** Keep the last published revision visible during an amendment. */
    public function dashboard(User $actor, EvaluationCycle $period): Collection
    {
        $plans = $this->organization->visiblePlans($actor)->where('evaluation_cycle_id', $period->id)
            ->where(fn ($q) => $q->where('state', 'approved')->orWhereNotNull('approved_revision'))
            ->when($actor->usesMyReports(), fn ($q) => $q->where('employee_id', $actor->id)->where('office_id', $actor->office_id))
            ->when(!$actor->hasRole('Administrator') && $actor->secondaryOfficeAppointment, function ($q) use ($actor) {
                // A named reviewer or preparer may also have records from their other appointment.
                if (! $actor->hasAnyRole(['Planning Officer', 'Campus Director'])) {
                    $q->whereIn('office_id', app(TargetHierarchy::class)->managedOfficeIds($actor) ?: [$actor->office_id]);
                }
                $q->where(fn ($q) => $q->whereNull('employee_id')->orWhere('employee_id', '!=', $actor->id)
                    ->orWhere('office_id', $actor->office_id));
            })
            ->select('commitment_plans.*')
            ->addSelect(['responsibility' => Office::select('name')->whereColumn('offices.id', 'commitment_plans.office_id'),
                'head_id' => Office::select('head_id')->whereColumn('offices.id', 'commitment_plans.office_id'),
                'person' => User::select('name')->whereColumn('users.id', 'commitment_plans.employee_id'),
                'office_scope' => Office::select('organization_scope')->whereColumn('offices.id', 'commitment_plans.office_id')])
            ->get()->keyBy('id');
        if ($plans->isEmpty()) return collect();
        $targets = PerformanceTarget::whereIn('commitment_plan_id', $plans->keys())
            ->whereHas('plan', fn ($p) => $p->whereRaw('performance_targets.plan_revision = COALESCE(commitment_plans.approved_revision, commitment_plans.revision)'))
            ->orderBy('root_target_id')->orderBy('id')->get(['id', 'commitment_plan_id', 'parent_target_id', 'root_target_id',
                'supersedes_id', 'measurement', 'target', 'quantity', 'unit', 'needs_reconciliation', 'contributes_only'])
            ->each(fn ($target) => $target->setRelation('plan', $plans[$target->commitment_plan_id]));
        $summaries = $this->summaries($targets, totalsOnly: true);

        return $targets->toBase()->map(fn ($t) => [
            'plan' => $t->plan, 'target' => $t, 'progress' => $summaries[$t->id],
            'label' => $t->plan->level === 'opcr' && $period->multi_campus_enabled
                ? ($t->plan->office_scope === 'campus' ? 'Campus OPCR' : 'University OPCR')
                : strtoupper($t->plan->level),
        ]);
    }

    public function lines(CommitmentPlan $plan, bool $withEvidence = false): Collection
    {
        $targets = $plan->targets()->withExists('evaluations')->get()->each(fn ($target) => $target->setRelation('plan', $plan));
        $summaries = $this->summaries($targets);
        if ($withEvidence) {
            $files = new \Illuminate\Database\Eloquent\Collection($summaries->flatMap(fn ($s) => $s['outputs'])->unique('id')->all());
            $files->loadMissing(['analysis', 'target.plan']);
        }

        return $targets->map(fn ($t) => ['target' => $t, 'summary' => $summaries[$t->id]]);
    }

    public function summary(PerformanceTarget $target): array
    {
        return $this->summaries(collect([$target]))[$target->id];
    }

    /**
     * Fetch a whole page of related commitments in batches. Only the requested
     * line and its revisions seed a roll-up. Sibling allocations stay separate.
     */
    public function summaries(Collection $targets, bool $totalsOnly = false): Collection
    {
        if ($targets->isEmpty()) {
            return collect();
        }
        $targets = new \Illuminate\Database\Eloquent\Collection($targets->all());
        $targets->loadMissing('plan');
        $nodes = $targets->keyBy('id')->all();
        $this->loadPrevious($nodes, $targets);
        $frontier = array_keys($nodes);
        $children = $reserved = [];
        $visited = [];
        while ($frontier) {
            $visited += array_fill_keys($frontier, true);
            $rows = PerformanceTarget::query()
                ->leftJoin('commitment_plans as cp', 'cp.id', '=', 'performance_targets.commitment_plan_id')
                ->whereIn('parent_target_id', $frontier)
                ->get(['performance_targets.id', 'parent_target_id', 'supersedes_id', 'contributes_only',
                    'quantity', 'plan_revision', 'cp.approved_revision']);
            $frontier = [];
            foreach ($rows as $row) {
                $nodes[$row->id] ??= $row;
                $children[$row->parent_target_id][] = $row->id;
                if (!isset($visited[$row->id])) {
                    $frontier[] = $row->id;
                }
                if (!$row->contributes_only && $row->approved_revision !== null && $row->plan_revision === $row->approved_revision) {
                    $reserved[$row->parent_target_id] = ($reserved[$row->parent_target_id] ?? 0) + $row->quantity;
                }
            }
        }

        $shared = $targets->filter(fn ($t) => $t->contributes_only && $t->plan->state === 'approved')
            ->pluck('root_target_id')->filter()->unique();
        $query = PlanningOutput::whereIn('performance_target_id', array_keys($nodes));
        if ($shared->isNotEmpty() && !$totalsOnly) {
            $query->orWhereIn('root_target_id', $shared);
        }
        if ($totalsOnly) {
            $query->select(['id', 'performance_target_id', 'root_target_id', 'quantity', 'submission_mode',
                'numerator', 'denominator', 'validated_at']);
        }
        $outputs = $query->orderBy('id')->get();
        $byLine = $outputs->groupBy('performance_target_id');
        $byRoot = $shared->isEmpty() ? collect() : $outputs->groupBy('root_target_id');
        $rowsWithOutputs = collect($nodes)->only($byLine->keys()->all());
        $this->loadPrevious($nodes, $rowsWithOutputs);
        $origins = [];
        foreach ($rowsWithOutputs as $line) {
            $origins[$line->id] = last($this->revisionIds($line, $nodes));
        }

        return $targets->toBase()->mapWithKeys(function ($target) use ($nodes, $children, $reserved, $byLine, $byRoot, $origins) {
            $revisions = $this->revisionIds($target, $nodes);
            $remaining = $target->measurement === 'count' && $target->plan->level !== 'ipcr'
                ? max(0, $target->quantity - array_sum(array_map(fn ($id) => $reserved[$id] ?? 0, $revisions))) : null;
            if ($target->contributes_only) {
                $files = $target->plan->state === 'approved' ? $byRoot->get($target->root_target_id, collect()) : collect();
            } else {
                $ids = [];
                $pending = $revisions;
                while ($pending) {
                    $id = array_pop($pending);
                    if (isset($ids[$id])) continue;
                    $ids[$id] = true;
                    foreach ($children[$id] ?? [] as $child) $pending[] = $child;
                }
                $files = collect(array_keys($ids))->flatMap(fn ($id) => $byLine->get($id, []))->sortBy('id')->values();
            }
            return [$target->id => $this->summarize($target, $files, $origins, $remaining)];
        });
    }

    private function loadPrevious(array &$nodes, Collection $lines): void
    {
        while ($lines->isNotEmpty()) {
            $missing = $lines->pluck('supersedes_id')->filter()->unique()->reject(fn ($id) => isset($nodes[$id]));
            if ($missing->isEmpty()) return;
            $lines = PerformanceTarget::whereKey($missing->all())->get(['id', 'supersedes_id']);
            $nodes += $lines->keyBy('id')->all();
        }
    }

    private function revisionIds(PerformanceTarget $line, array $nodes): array
    {
        $ids = [$line->id];
        while ($line->supersedes_id) {
            if (!isset($nodes[$line->supersedes_id]) || in_array($line->supersedes_id, $ids, true)) {
                $this->fail('Check the revision history of this target.');
            }
            $line = $nodes[$line->supersedes_id];
            $ids[] = $line->id;
        }
        return $ids;
    }

    private function summarize(PerformanceTarget $target, Collection $outputs, array $origins, ?float $remaining): array
    {
        $value = function ($rows) use ($target, $origins) {
            $rows = $rows->groupBy(fn ($out) => $origins[$out->performance_target_id])
                ->flatMap(fn ($group) => $group->first()->submission_mode === 'cumulative' ? [$group->sortByDesc('id')->first()] : $group->all());
            if ($target->measurement === 'rate') {
                $denominator = (float) $rows->sum('denominator');

                return $denominator > 0 ? round(100 * $rows->sum('numerator') / $denominator, 2) : null;
            }
            if ($target->measurement === 'manual') {
                return null;
            }

            return (float) $rows->sum('quantity');
        };
        $reported = $target->contributes_only ? null : $value($outputs);
        $validated = $target->contributes_only ? null : $value($outputs->whereNotNull('validated_at'));

        return ['required' => $target->quantity, 'reported' => $reported, 'validated' => $validated,
            'percent' => $reported === null || ! $target->quantity ? null : round(100 * $reported / $target->quantity, 2),
            'unallocated' => $remaining,
            'extra' => $reported === null || ! in_array($target->measurement, ['count', 'shared']) ? null : max(0, $reported - $target->quantity), 'outputs' => $outputs];
    }

    public function project(CommitmentPlan $plan): void
    {
        foreach ($plan->targets as $line) {
            if ($line->contributes_only) {
                continue;
            }
            $root = $line;
            while ($root->parent_target_id) {
                $root = $root->parentTarget;
            }
            if ($root->measurement === 'manual') {
                continue;
            }
            $identity = $root->root_target_id ?: $root->id;
            $projection = OfficeTarget::where('performance_target_id', $identity)->first() ?? new OfficeTarget;
            $projection->forceFill(['performance_target_id' => $identity, 'title' => $root->target, 'description' => 'Confirmed commitments. Manage quantities and evidence in Commitment Planning.', 'evaluation_cycle_id' => $root->plan->evaluation_cycle_id, 'success_indicator' => $root->success_indicator, 'target_value' => $root->quantity, 'unit_of_measure' => $root->unit, 'weight' => $root->weight, 'deadline' => $root->deadline, 'created_by' => $root->created_by])->save();
            if ($plan->level === 'dpcr') {
                $projection->offices()->syncWithoutDetaching([$plan->office_id => ['allocated_target_value' => $line->quantity]]);
            }
            if ($plan->level === 'ipcr') {
                $summary = $this->summary($line);
                if (! $projection->offices()->whereKey($plan->office_id)->exists()) {
                    $projection->offices()->syncWithoutDetaching([$plan->office_id => ['allocated_target_value' => $line->parentTarget?->quantity ?? $line->quantity]]);
                }
                $projection->assignedEmployees()->syncWithoutDetaching([$plan->employee_id => ['assigned_by' => $line->allocation_basis['confirmed_by'] ?? $plan->prepared_by, 'accepted_at' => $plan->agreed_at, 'allocated_target_value' => $line->quantity, 'completed_value' => $summary['reported'] ?? 0]]);
            }
        }
    }
}
