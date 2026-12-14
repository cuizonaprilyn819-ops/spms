<?php

namespace App\Http\Controllers;

use App\Models\Campus;
use App\Models\CommitmentPlan;
use App\Models\Evaluation;
use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\OfficeTarget;
use App\Models\PerformanceTarget;
use App\Models\PlanningEvent;
use App\Models\PlanningOutput;
use App\Models\TargetDocument;
use App\Models\TargetDocumentDraft;
use App\Models\TargetProposal;
use App\Models\TargetScopeDraft;
use App\Models\User;
use App\Models\WorkflowAudit;
use App\Notifications\PlanningNotification;
use App\Notifications\TargetProposalNotification;
use App\Services\AiAssistant;
use App\Services\CommitmentCascade;
use App\Services\FacultyIpcr;
use App\Services\IpcrIndicatorReview;
use App\Services\CommitmentPlanning;
use App\Services\EvidenceAi;
use App\Services\GuidedTargetPlanning;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CommitmentPlanningController extends Controller
{
    public function __construct(private CommitmentPlanning $planning) {}

    private function viewPlan(Request $request, CommitmentPlan $plan): void
    {
        abort_unless($this->planning->organization->canView($request->user(), $plan), 403);
    }

    private function manage(Request $request, CommitmentPlan $plan): void
    {
        abort_unless($this->planning->organization->canPrepare($request->user(), $plan), 403);
    }

    private function notifyProposal(TargetProposal $proposal): void
    {
        $office = Office::findOrFail($proposal->review_office_id);
        $recipient = $office->head;
        if ((int) $office->head_id === (int) $proposal->submitted_by) {
            $reviewer = $office->planningReviewer;
            $recipient = $reviewer && $reviewer->id !== $proposal->submitted_by && $this->planning->organization->isOwner($reviewer, $office)
                ? $reviewer : User::role('Administrator')->whereKeyNot($proposal->submitted_by)->first();
        }
        User::role('Planning Officer')->whereKeyNot($proposal->submitted_by)->whereKeyNot($recipient?->id ?? 0)->get()->filter(fn ($person) => $this->planning->organization->hasGrant($person, $office))->each(fn ($person) => $person->notify(new TargetProposalNotification($proposal->id, 'A target proposal is ready for validation.')));
        $recipient?->notify(new TargetProposalNotification($proposal->id, 'A target proposal is ready for supervisory review.'));
    }

    private function targetData(Request $r): array
    {
        return $r->validate(self::targetRules());
    }

    public static function targetRules(): array
    {
        return ['target' => ['required', 'string', 'max:255'], 'success_indicator' => ['required', 'string', 'max:5000'], 'measurement' => ['required', Rule::in(['count', 'rate', 'shared', 'manual'])], 'quantity' => ['required', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'], 'unit' => ['required', 'string', 'max:100'], 'whole_numbers' => ['required', 'boolean'], 'standards' => ['required', 'string', 'max:5000'], 'deadline' => ['required', 'date'], 'source_evidence' => ['required', 'string', 'max:10000'], 'weight' => ['required', 'numeric', 'min:0', 'max:100']];
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $organization = $this->planning->organization;
        $managesPlanning = $user->hasAnyRole(['Administrator', 'Planning Officer']);
        $plans = $organization->visiblePlans($user)->with(['office', 'cycle', 'employee', 'scorecard'])->latest()->get();
        $offices = Office::forCampus()->orderBy('name')->get();
        $ownedIds = $organization->ownedOfficeIds($user);
        $ownedOffices = $offices->whereIn('id', $ownedIds);
        $planOffices = $offices->filter(fn ($office) => $office->is_active && $office->hierarchy_verified_at
            && ($ownedOffices->contains($office) || ($office->id === $user->office_id && trim($user->planning_duties ?? '') !== '')));
        $cycles = EvaluationCycle::orderByDesc('year')->get();
        $openPlanningCycles = $cycles->filter(fn ($cycle) => $cycle->planning_enabled && $cycle->isOpen());
        $faculty = app(FacultyIpcr::class)->availableTo($user);
        $parents = $plans;
        if (! $faculty && $openPlanningCycles->isNotEmpty() && $planOffices->isNotEmpty()) {
            $parentOfficeIds = $offices->filter(fn ($office) => $ownedOffices->contains($office) || $office->id === $user->office_id)
                ->flatMap(fn ($office) => [$office->id, $office->parent_office_id])->filter()->unique()->all();
            $parents = $parents->merge(CommitmentPlan::with('office')->whereIn('office_id', $parentOfficeIds)
                ->whereKeyNot($plans->modelKeys())->get());
        }
        $people = User::with('office')->orderBy('name')
            ->when(! $user->hasRole('Administrator'), fn ($query) => $query
                ->where(fn ($person) => $person->whereKey($user->id)->orWhereIn('office_id', $ownedIds)))->get();

        $proposals = TargetProposal::with(['office', 'reviewOffice', 'cycle', 'author'])
            ->whereNull('proposal->kind')->where(fn ($query) => $query
                ->where('submitted_by', $user->id)->orWhereIn('review_office_id', $ownedIds))->latest()->get();

        return view('planning.index', [
            'plans' => $plans,
            'assignedOfficeTargets' => OfficeTarget::with(['createdBy', 'evaluationCycle'])
                ->whereNull('performance_target_id')->assignedTo($user)
                ->latest()->orderByDesc('id')->paginate(10, pageName: 'assigned_page')->withQueryString()->fragment('assigned-targets'),
            'faculty' => $faculty,
            'parentPlans' => $parents,
            'cycles' => $cycles,
            'manualEntries' => $managesPlanning ? TargetDocument::where('path', '')
                ->when(! $user->hasRole('Administrator'), fn ($query) => $query->where('created_by', $user->id))
                ->with(['drafts', 'evaluationCycle'])->latest()->paginate(10, pageName: 'manual_page') : null,
            'openPlanningCycles' => $openPlanningCycles,
            'offices' => $offices,
            'planOffices' => $planOffices,
            'setupOffices' => $managesPlanning ? $ownedOffices : collect(),
            'people' => $people,
            'dutiesPeople' => $people->filter(fn ($person) => $user->hasRole('Administrator') || in_array($person->office_id, $ownedIds, true)),
            'myProposals' => $proposals->where('submitted_by', $user->id),
            'reviewProposals' => $proposals->where('submitted_by', '!=', $user->id),
        ]);
    }

    public function organization(Request $r, Office $office)
    {
        abort_unless($this->planning->organization->hasGrant($r->user(), $office), 403);
        $data = $r->validate(['parent_office_id' => ['nullable', 'integer', Rule::exists('offices', 'id')->where('is_active', true)], 'planning_level' => ['required', Rule::in(['office', 'division', 'unit'])], 'mandate' => ['required', 'string', 'max:10000'], 'head_id' => ['required', Rule::exists('users', 'id')], 'planning_reviewer_id' => ['required', Rule::exists('users', 'id')], 'verified' => ['accepted']]);
        DB::transaction(function () use ($office, $data, $r) {
            // Serialize hierarchy changes so concurrent reparenting cannot create cycles.
            Office::orderBy('id')->lockForUpdate()->get();
            if (CommitmentPlan::where('office_id', $office->id)->exists()) {
                throw ValidationException::withMessages(['office_id' => 'This office has commitment plans. Keep the historical reporting structure; configure a new office for a changed structure.']);
            }
            unset($data['verified']);
            $office->update([...$data, 'hierarchy_verified_at' => now()]);
            $office->refresh();
            $this->planning->organization->verify($office);
            $this->planning->event(null, $r->user(), 'Organization verified', ['office_id' => $office->id, ...$data]);
        });

        return back()->with('status', 'Reporting structure verified.');
    }

    public function duties(Request $r, User $person)
    {
        abort_unless($r->user()->hasRole('Administrator') || ($person->office && $this->planning->organization->isOwner($r->user(), $person->office)), 403);
        $person->update($r->validate(['planning_duties' => ['required', 'string', 'max:10000']]));
        $this->planning->event(null, $r->user(), 'Duties recorded', ['employee_id' => $person->id]);

        return back()->with('status', 'Personnel duties recorded.');
    }

    public function activate(Request $r, EvaluationCycle $cycle)
    {
        abort_unless($r->user()->hasAnyRole(['Administrator', 'Planning Officer']), 403);
        $data = $r->validate(['planning_readiness' => ['required', 'string', 'min:20', 'max:5000'], 'confirmed' => ['accepted']]);
        DB::transaction(function () use ($cycle, $r, $data) {
            $cycle = EvaluationCycle::whereKey($cycle->id)->lockForUpdate()->firstOrFail();
            if ($cycle->planning_enabled) {
                return;
            }
            abort_unless($cycle->isOpen(), 422, 'Open this period first.');
            abort_if($cycle->opcrs()->exists() || OfficeTarget::where('evaluation_cycle_id', $cycle->id)->exists(), 422, 'Activate a new period before creating reports or assignments. Existing periods retain their workflow.');
            $roots = Office::where('organization_scope', 'legacy')->where('planning_level', 'office')->whereNotNull('hierarchy_verified_at')->get();
            abort_if($roots->isEmpty(), 422, 'Verify an office reporting structure first.');
            foreach ($roots as $office) {
                $this->planning->organization->verify($office);
            }
            $cycle->update(['planning_enabled' => true, 'planning_readiness' => $data['planning_readiness']]);
            $this->planning->event(null, $r->user(), 'Planning activated', ['cycle_id' => $cycle->id, 'readiness' => $data['planning_readiness']]);
        });

        return back()->with('status', 'Commitment planning enabled for this period.');
    }

    public function store(Request $r)
    {
        $d = $r->validate(['evaluation_cycle_id' => ['required', Rule::exists('evaluation_cycles', 'id')], 'office_id' => ['required', Rule::exists('offices', 'id')->where('is_active', true)], 'level' => ['required', Rule::in(array_keys(CommitmentPlanning::REPORTS))], 'parent_id' => ['nullable', Rule::exists('commitment_plans', 'id')], 'employee_id' => ['nullable', Rule::exists('users', 'id')], 'head_exception_reason' => ['nullable', 'string', 'max:5000']]);
        $p = $this->planning->createPlan($r->user(), EvaluationCycle::findOrFail($d['evaluation_cycle_id']), Office::findOrFail($d['office_id']), $d['level'], CommitmentPlan::find($d['parent_id'] ?? null), User::find($d['employee_id'] ?? null), $d['head_exception_reason'] ?? null);

        return redirect()->route('planning.show', $p);
    }

    public function show(Request $r, CommitmentPlan $plan)
    {
        $this->viewPlan($r, $plan);
        $sources = $plan->parent?->targets()->get() ?? collect();
        $sources = $sources->filter(fn ($t) => $this->planning->eligible($t, $plan))->map(fn ($t) => ['target' => $t, 'eligible' => true, 'summary' => $this->planning->summary($t), 'suggestion' => $this->planning->suggestion($t)]);

        $issues = $plan->state === 'approved' ? [] : $this->planning->issues($plan);
        $correction = $plan->latestCorrection();
        $notified = $plan->events()->where('action', 'Target recipient notified')->get()
            ->groupBy('data.target_id')->map(fn ($events) => $events->pluck('data.recipient_id'));
        $recipientRows = $plan->targets->flatMap(fn ($t) => $this->planning->recipients($t));

        $recipientOfficesById = Office::whereIn('id', $recipientRows->pluck('office_id'))->get()->keyBy('id');
        $recipientsById = User::whereIn('id', $recipientRows->pluck('employee_id')->merge($recipientOfficesById->pluck('head_id'))->filter())->get()->keyBy('id');
        foreach ($recipientRows as $row) {
            $office = $recipientOfficesById->get($row->office_id);
            $recipientId = $row->employee_id ?? $office?->head_id;
            $row->office_name = $office?->name;
            $row->recipient_name = $recipientsById->get($recipientId)?->name;
            $row->notified = $notified->get($row->performance_target_id)?->contains($recipientId);
        }

        return view('planning.show', ['issues' => $issues, 'correction' => $correction, 'plan' => $plan, 'lines' => $plan->targets->map(fn ($t) => ['target' => $t, 'summary' => $this->planning->summary($t)]), 'sources' => $sources, 'canManage' => $this->planning->organization->canPrepare($r->user(), $plan), 'offices' => Office::forCampus()->where('parent_office_id', $plan->office_id)->get(), 'people' => User::where('office_id', $plan->office_id)->get(), 'eligibilities' => $recipientRows, 'scopeDrafts' => TargetScopeDraft::where('commitment_plan_id', $plan->id)->where('plan_revision', $plan->revision)->where('created_by', $r->user()->id)->whereNull('performance_target_id')->latest()->get(), 'recipientOffices' => Office::where('planning_level', 'division')->with('campusRecord')->get()->filter(fn ($o) => in_array($plan->office_id, $this->planning->organization->ancestors($o), true)), 'campuses' => Campus::where('is_active', true)->get(), 'events' => $plan->events()->with('actor')->paginate(20)]);
    }

    public function target(Request $r, CommitmentPlan $plan)
    {
        $this->manage($r, $plan);
        if ($r->has('duty_reason')) {
            abort_unless($plan->level==='ipcr' && filled($plan->employee?->planning_duties),422);
            $data = $this->targetData($r);
            $data['allocation_basis'] = $r->validate(['duty_reason'=>'required|string|max:2000']) + ['duties'=>$plan->employee->planning_duties];
        } elseif (! $plan->parent_id) {
            $data = $this->targetData($r);
        } else {
            $data = $r->validate(['parent_target_id' => ['required', Rule::exists('performance_targets', 'id')], 'quantity' => ['required', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'], 'weight' => ['required', 'numeric', 'min:0', 'max:100'], 'override_reason' => ['required', 'string', 'max:5000'], 'contributes_only' => ['sometimes', 'boolean']]);
            $source = PerformanceTarget::findOrFail($data['parent_target_id']);
            abort_unless($source->commitment_plan_id === $plan->parent_id, 403);
            $suggestion = $this->planning->suggestion($source);
            $local = $r->validate(['local_target' => ['nullable', 'string', 'max:255']]);
            $data['target'] = $local['local_target'] ?? mb_substr('Local commitment: '.$data['quantity'].' '.$source->unit.' — '.$source->target, 0, 255);
            $data['allocation_basis'] = ['suggestion' => $suggestion, 'confirmed_quantity' => $data['quantity'], 'override_reason' => $data['override_reason'], 'confirmed_by' => $r->user()->id, 'period_id' => $plan->evaluation_cycle_id];
            unset($data['parent_target_id'], $data['override_reason']);
        }
        $this->planning->addTarget($plan, $r->user(), $data, $source ?? null);

        return back()->with('status', 'Target added to the draft. Quantities are reserved only on approval.');
    }

    public function updateTarget(Request $r, PerformanceTarget $target)
    {
        $plan = $target->plan;
        abort_unless($plan, 404);
        $this->manage($r, $plan);
        DB::transaction(function () use ($r, $target, $plan) {
            $this->planning->lockRoot($plan);
            $locked = CommitmentPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $this->planning->writable($locked);
            $target->refresh();
            abort_unless($target->plan_revision === $locked->revision, 422);
            if (! $target->parent_target_id) {
                $data = $this->targetData($r);
                if ($target->scope_metadata) {
                    $scope = $r->validate(GuidedTargetController::scopeRules());
                    $data = app(GuidedTargetPlanning::class)->normalize($plan, [...$data, ...$scope]);
                    $data['scope_metadata'] += ['confirmed_by' => $r->user()->id, 'confirmed_at' => now()->toIso8601String()];
                }
            } else {
                $data = $r->validate(['quantity' => ['required', 'numeric', $target->measurement === 'shared' ? 'min:0' : 'gt:0', 'max:9999999999.99', 'decimal:0,2'], 'weight' => ['required', 'numeric', 'min:0', 'max:100'], 'source_target_id' => ['required', Rule::exists('performance_targets', 'id')], 'override_reason' => ['required', 'string', 'max:5000']]);
                $source = PerformanceTarget::findOrFail($data['source_target_id']);
                if ($source->needs_reconciliation) {
                    throw ValidationException::withMessages(['source_target_id' => 'Ask the parent head to reconcile this source first.']);
                }
                if ($source->measurement === 'shared') {
                    $role = $r->validate(['shared_role' => 'sometimes|in:owner,contributor']);
                    $data['contributes_only'] = isset($role['shared_role']) ? $role['shared_role'] === 'contributor' : $target->contributes_only;
                    if (! $data['contributes_only'] && ($source->contributes_only || $this->planning->reviewedShares($source, $plan->id) > 0)) {
                        throw ValidationException::withMessages(['shared_role' => 'An owner is already assigned. Choose contributor.']);
                    }
                } else {
                    $data['contributes_only'] = false;
                }
                abort_unless($source->commitment_plan_id === $plan->parent_id && $source->plan_revision === $plan->parent->revision && $this->planning->eligible($source, $plan), 422, 'Select a current eligible parent target.');
                abort_unless($source->root_target_id === $target->root_target_id, 422, 'Reconcile with the same OPCR target lineage. Add a separate target for a different responsibility.');
                foreach (['measurement', 'unit', 'whole_numbers', 'standards', 'deadline', 'source_evidence', 'success_indicator'] as $key) {
                    $data[$key] = $source->$key;
                }
                if ($source->measurement !== 'count') {
                    $data['quantity'] = $source->quantity;
                }
                $data += ['scope_metadata' => $source->scope_metadata, 'parent_target_id' => $source->id, 'source_revision' => $plan->parent->revision, 'needs_reconciliation' => false, 'allocation_basis' => ['override_reason' => $data['override_reason'], 'confirmed_by' => $r->user()->id, 'suggestion' => $this->planning->suggestion($source)]];
                if ($target->allocation_basis['generated'] ?? false) {
                    $data['allocation_basis'] += [
                        'source_signature' => FacultyIpcr::sourceSignature($source),
                        'upcr_indicator' => $source->success_indicator,
                        'dpcr_target_id' => $source->parent_target_id,
                    ] + $target->allocation_basis;
                }
                $local = $r->validate(['local_target' => ['nullable', 'string', 'max:255']]);
                if (isset($local['local_target'])) {
                    $data['target'] = $local['local_target'];
                }
                unset($data['source_target_id'], $data['override_reason']);
            }
            if (($data['whole_numbers'] ?? true) && $data['measurement'] === 'count' && floor((float) $data['quantity']) !== (float) $data['quantity']) {
                throw ValidationException::withMessages(['quantity' => 'Enter a whole number.']);
            }
            if ($data['measurement'] === 'rate') {
                abort_if($data['quantity'] > 100, 422, 'A percentage standard cannot exceed 100%.');
            }
            if (! $target->parent_target_id && $target->supersedes_id) {
                $previous = PerformanceTarget::findOrFail($target->supersedes_id);
                abort_if($data['measurement'] !== $previous->measurement || $data['unit'] !== $previous->unit, 422, 'Keep the approved measurement and unit. Add a separate target for a different measure.');
            }
            if ($data['measurement'] === 'shared') {
                $data['quantity'] = ($data['contributes_only'] ?? $target->contributes_only) ? 0 : 1;
            }
            if ($target->parent_target_id && $locked->level === 'ipcr') {
                $data = IpcrIndicatorReview::personalize($data, $source);
            }
            $locked->cycle->validateSchedule($data);
            $before = $target->toArray();
            $target->update($data);
            if ($target->scope_metadata) {
                app(GuidedTargetPlanning::class)->syncEligibility($target, $r->user());
            }
            app(CommitmentCascade::class)->sourceEdited($target, $r->user(), $before);
            WorkflowAudit::record($target, 'Commitment target edited', $before, $target->fresh()->toArray());
            $locked->update(['agreed_at' => null]);
            $this->planning->event($plan, $r->user(), 'Draft target changed', ['target_id' => $target->id]);
        });

        return back()->with('status', 'Draft target updated.');
    }

    public function eligibility(Request $r, PerformanceTarget $target)
    {
        abort_unless($target->plan, 404);
        $this->manage($r, $target->plan);
        $d = $r->validate(['office_id' => ['required', Rule::exists('offices', 'id')->where('is_active', true)], 'employee_id' => ['nullable', Rule::exists('users', 'id')], 'reason' => ['required', 'string', 'max:5000']]);
        $office = Office::findOrFail($d['office_id']);
        $this->planning->organization->verify($office);
        $person = User::find($d['employee_id'] ?? null);
        if ($person) {
            abort_unless($person->office_id === $office->id && $office->id === $target->plan->office_id && trim($person->planning_duties ?? ''), 422, 'Confirm this employee’s office and duties first.');
        } else {
            abort_unless($office->parent_office_id === $target->plan->office_id, 422, 'Choose a direct subordinate office.');
        }
        DB::transaction(function () use ($target, $office, $person, $d, $r) {
            $this->planning->lockRoot($target->plan);
            DB::table('target_eligibilities')->updateOrInsert(['performance_target_id' => $target->id, 'office_id' => $office->id, 'employee_id' => $person?->id], ['reason' => $d['reason'], 'confirmed_by' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            $this->planning->event($target->plan, $r->user(), 'Relevance confirmed', $d);
            app(CommitmentCascade::class)->handoff($target, $r->user());
        });

        return back()->with('status', 'Target relevance confirmed.');
    }

    public function driver(Request $r, PerformanceTarget $target)
    {
        abort_unless($target->plan, 404);
        $this->manage($r, $target->plan);
        $d = $r->validate(['office_id' => ['required', Rule::exists('offices', 'id')->where('is_active', true)], 'employee_id' => ['nullable', Rule::exists('users', 'id')], 'name' => ['required', 'string', 'max:255'], 'source' => ['required', 'string', 'max:5000'], 'value' => ['required', 'numeric', 'gt:0', 'max:9999999999.99'], 'capacity' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'], 'valid_until' => ['required', 'date', 'after_or_equal:today']]);
        $office = Office::findOrFail($d['office_id']);
        $person = User::find($d['employee_id'] ?? null);
        abort_unless($person ? ($person->office_id === $office->id && $office->id === $target->plan->office_id) : $office->parent_office_id === $target->plan->office_id, 422);
        abort_unless(DB::table('target_eligibilities')->where('performance_target_id', $target->id)->where('office_id', $office->id)->where('employee_id', $person?->id)->exists(), 422, 'Confirm relevance before recording an allocation driver.');
        $keys = ['performance_target_id' => $target->id, 'office_id' => $office->id, 'employee_id' => $person?->id];
        $others = DB::table('planning_drivers')->where('performance_target_id', $target->id)->where('name', '!=', $d['name'])->exists();
        abort_if($others, 422, 'Use the same confirmed driver name and unit for every recipient of this target.');
        DB::transaction(function () use ($target, $keys, $d, $person, $r) {
            $this->planning->lockRoot($target->plan);
            DB::table('planning_drivers')->updateOrInsert($keys, [...$d, 'employee_id' => $person?->id, 'confirmed_by' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            $this->planning->event($target->plan, $r->user(), 'Allocation driver recorded', $d);
        });

        return back()->with('status', 'Allocation driver recorded.');
    }

    public function suggest(Request $r, CommitmentPlan $plan, AiAssistant $ai)
    {
        $this->manage($r, $plan);
        $context = ['office_mandate' => $plan->office->mandate, 'employee_duties' => $plan->employee?->planning_duties, 'targets' => $plan->parent?->targets()->get()
            ->filter(fn ($source) => $plan->level !== 'ipcr' || $this->planning->eligible($source, $plan))
            ->map(fn ($source) => $source->only('id', 'target', 'success_indicator', 'standards'))->values()->all() ?? []];
        try {
            $draft = $ai->draft('cascade', $context);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['ai' => $e->getMessage()]);
        }
        $this->planning->event($plan, $r->user(), 'AI relevance draft', ['draft' => $draft]);

        return back()->with('ai_draft', $draft);
    }

    public function transition(Request $r, CommitmentPlan $plan, string $action)
    {
        $this->viewPlan($r, $plan);
        if ($action === 'submit') {
            $this->planning->submit($plan, $r->user());
        } elseif ($action === 'agree') {
            abort_unless($plan->employee_id === $r->user()->id, 403);
            $d = $r->validate(['confirmed' => ['accepted'], 'agreement_token' => 'required|string|size:64']);
            DB::transaction(function () use ($plan, $r, $d) {
                $this->planning->lockRoot($plan);
                $current = CommitmentPlan::lockForUpdate()->findOrFail($plan->id);
                abort_unless($current->level === 'ipcr' && $current->employee_id === $r->user()->id
                    && in_array($current->state, ['draft','submitted'], true)
                    && $current->cycle->planning_enabled && $current->cycle->isOpen(), 403);
                if ($current->targets->isEmpty() || ! hash_equals($current->agreementToken(), $d['agreement_token'])) {
                    throw ValidationException::withMessages(['agreement' => 'Reload and review the current saved commitments before agreeing.']);
                }
                $this->planning->requireReady($current);
                if (! $current->agreed_at) {
                    $current->update(['agreed_at' => now()]);
                    $this->planning->event($current, $r->user(), 'Employee agreed', [
                        'revision' => $current->revision, 'agreement_token' => $d['agreement_token'],
                    ]);
                }
            });
        } elseif ($action === 'approve') {
            abort_unless($r->user()->id === $plan->commitmentSigner(), 403);
            $d = $r->validate(['pmt_reviewer' => ['nullable', 'string', 'max:255'], 'university_approver' => ['nullable', 'string', 'max:255'], 'approved_on' => ['nullable', 'date', 'before_or_equal:today'], 'evidence' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240']]);
            $firstReview = $plan->scorecard?->commitment_approver_id && !$plan->scorecard->reviewed_at;
            $path = $firstReview ? null : $r->file('evidence')?->store('planning-approvals', 'local');
            try {
                $this->planning->approve($plan, $r->user(), [...$d, 'evidence' => $path]);
            } catch (\Throwable $e) {
                if ($path) {
                    Storage::disk('local')->delete($path);
                } throw $e;
            }
        } elseif ($action === 'amend') {
            $d = $r->validate(['reason' => ['required', 'string', 'max:5000']]);
            $this->planning->amend($plan, $r->user(), $d['reason']);
        } elseif ($action === 'return') {
            $d = $r->validate(['reason' => ['required', 'string', 'max:5000']]);
            DB::transaction(function () use ($r, $plan, $d) {
                $this->planning->lockRoot($plan);
                $plan = CommitmentPlan::lockForUpdate()->findOrFail($plan->id);
                abort_unless($r->user()->id === $plan->commitmentSigner() && in_array($plan->state, ['submitted','endorsed'],true) && $plan->cycle->isOpen(),403);
                $plan->update(['state'=>'draft','agreed_at'=>null]);
                if ($card = $plan->scorecard) {
                    $card->reviewed_at = null;
                    $card->record($r->user(),'Commitments returned',$d['reason']);
                }
                $this->planning->event($plan,$r->user(),'Returned for correction',$d);
                app(CommitmentCascade::class)->notifyAuthors($plan, $plan->level_label.' returned for correction. '.$d['reason']);
            });
        } else {
            abort(404);
        }

        return back()->with('status', 'Commitment planning updated.');
    }

    public function output(Request $r, PerformanceTarget $target)
    {
        abort_unless($target->plan, 404);
        $p = $target->plan;
        abort_unless(($p->employee_id ? $p->employee_id === $r->user()->id : $p->office->head_id === $r->user()->id), 403);
        abort_unless($p->state === 'approved' && $p->cycle->isOpen() && $target->plan_revision === $p->revision && ! $target->needs_reconciliation, 422, 'Approve and reconcile commitments before reporting output.');
        abort_if($target->contributes_only, 422, 'Record a contribution against the accountable owner’s output; do not report another copy.');
        abort_if(PerformanceTarget::where('parent_target_id', $target->id)->whereHas('plan', fn ($q) => $q->where('state', 'approved'))->exists(), 422, 'Record work against its responsible lower-level target, not its parent summary.');
        $d = $r->validate(['reference' => ['required', 'string', 'max:255'], 'details' => ['required', 'string', 'max:5000'], 'quantity' => ['required', 'numeric', ($p->scorecard && $target->measurement === 'count') ? 'min:0' : 'gt:0', 'max:9999999999.99', 'decimal:0,2'], 'numerator' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'], 'denominator' => ['nullable', 'numeric', 'gt:0', 'max:9999999999.99'], 'evidence' => ['required', ...\App\Support\MovUpload::IMAGE_RULES]]);
        if ($target->measurement === 'rate') {
            $r->validate(['numerator' => ['required', 'numeric', 'min:0', 'lte:denominator'], 'denominator' => ['required', 'numeric', 'gt:0']]);
        }
        if ($target->measurement === 'shared') {
            $d['quantity'] = 1;
        }
        if ($target->measurement === 'count' && $target->whole_numbers) {
            abort_if(floor((float) $d['quantity']) !== (float) $d['quantity'], 422, 'Record a whole output quantity.');
        }
        $mode = $r->validate(['submission_mode' => ['sometimes', Rule::in(['incremental', 'cumulative'])]]);
        $d['submission_mode'] = $mode['submission_mode'] ?? 'incremental';
        $d['reference'] = mb_strtoupper(trim($d['reference']));
        $path = $r->file('evidence')->store('planning-outputs', 'local');
        $outputId = null;
        try {
            DB::transaction(function () use ($d, $r, $path, $target, $p, &$outputId) {
                $this->planning->lockRoot($p);
                $p->refresh();
                $target->refresh();
                abort_unless($p->state === 'approved' && $p->cycle->isOpen() && ! $target->needs_reconciliation && $p->report->status !== 'approved', 422, 'Commitments changed or the final report is archived. Refresh before reporting.');
                PerformanceTarget::whereKey($target->root_target_id)->lockForUpdate()->firstOrFail();
                $identityIds = [$target->id];
                $previous = $target;
                while ($previous->supersedes_id) {
                    $previous = PerformanceTarget::findOrFail($previous->supersedes_id);
                    $identityIds[] = $previous->id;
                }
                $last = PlanningOutput::whereIn('performance_target_id', $identityIds)->latest('id')->first();
                abort_if($last && $last->submission_mode !== $d['submission_mode'], 422, 'Keep the original incremental or cumulative reporting method for this assignment.');
                if ($last && $d['submission_mode'] === 'cumulative') {
                    abort_if($d['quantity'] < $last->quantity, 422, 'A cumulative quantity cannot decrease. Submit a correction for reviewer reconciliation instead.');
                    if ($target->measurement === 'rate') {
                        abort_if($d['numerator'] < $last->numerator || $d['denominator'] < $last->denominator, 422, 'Cumulative case counts cannot decrease.');
                    }
                }
                abort_if(PlanningOutput::where('root_target_id', $target->root_target_id)->where('reference', $d['reference'])->exists(), 422, 'This output reference is already recorded. Attach a contribution instead of counting it again.');
                unset($d['evidence']);
                $out = PlanningOutput::create([...$d, 'performance_target_id' => $target->id, 'root_target_id' => $target->root_target_id, 'evidence' => ['path' => $path, 'name' => $r->file('evidence')->getClientOriginalName()], 'submitted_by' => $r->user()->id]);
                $outputId = $out->id;
                $this->planning->event($p, $r->user(), 'Output reported', ['output_id' => $out->id, 'reference' => $d['reference']]);
                $p->reviewer->notify(new PlanningNotification($p, 'Supporting output is ready for validation.'));
                $this->planning->project($p);
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        if ($outputId) {
            app(\App\Services\EvidenceProcessing::class)->queue(PlanningOutput::findOrFail($outputId), (bool) config('spms.ai.enabled'));
        }

        return back()->with('status', 'Output recorded as reported work, pending validation.');
    }

    public function validateOutput(Request $r, PlanningOutput $output)
    {
        $p = $output->target->plan;
        abort_unless($p->reviewer_id === $r->user()->id && $output->submitted_by !== $r->user()->id && $p->cycle->isOpen(), 403);
        DB::transaction(function () use ($output, $r, $p) {
            $this->planning->lockRoot($p);
            abort_if($p->report->status === 'approved', 422, 'The final performance report is archived.');
            $output = PlanningOutput::whereKey($output->id)->lockForUpdate()->firstOrFail();
            if ($output->validated_at) {
                return;
            }
            $output->update(['validated_at' => now(), 'validated_by' => $r->user()->id]);
            $this->planning->event($p, $r->user(), 'Output validated', ['output_id' => $output->id]);
            User::find($p->prepared_by)?->notify(new PlanningNotification($p, 'Supporting output was validated. Performance ratings remain separate.'));
        });

        return back()->with('status', 'Output validated. Ratings remain a separate decision.');
    }

    public function download(Request $r, PlanningOutput $output)
    {
        $canContribute = PerformanceTarget::where('root_target_id', $output->root_target_id)->where('contributes_only', true)->get()->contains(fn ($t) => $this->planning->organization->canView($r->user(), $t->plan));
        $source = $output->target;
        // Assigned reviewers can open evidence for this line's ancestors only.
        $assigned = false;
        while ($source = $source->parentTarget) {
            $card = $source->plan->scorecard;
            if ($card && in_array($r->user()->id, [$card->assessor_id, $card->reviewer_id, $card->approver_id], true)) {
                $assigned = true;
                break;
            }
        }
        abort_unless($assigned || $canContribute || $this->planning->organization->canView($r->user(), $output->target->plan), 403);

        $file = $output->evidence;
        if ($r->filled('attachment')) {
            $d = $r->validate(['attachment' => ['required', 'integer', 'min:0', 'max:9']]);
            $file = $output->evidence['attachments'][$d['attachment']] ?? abort(404);
        }

        return Storage::disk('local')->download($file['path'], $file['name']);
    }

    public function supplement(Request $r, PlanningOutput $output)
    {
        $plan = $output->target->plan;
        abort_unless($output->submitted_by === $r->user()->id && $plan->cycle->isOpen() && $plan->report->status !== 'approved', 403);
        $r->validate(['evidence' => ['required', ...\App\Support\MovUpload::IMAGE_RULES]]);
        $path = $r->file('evidence')->store('planning-outputs', 'local');
        try {
            DB::transaction(function () use ($output, $plan, $path, $r) {
                $this->planning->lockRoot($plan);
                $output = PlanningOutput::whereKey($output->id)->lockForUpdate()->firstOrFail();
                abort_if($plan->report->fresh()->status === 'approved', 422, 'The final performance report is archived.');
                $evidence = $output->evidence;
                $files = $evidence['attachments'] ?? [];
                abort_if(count($files) >= 10, 422, 'This output already has ten additional files.');
                $files[] = ['path' => $path, 'name' => $r->file('evidence')->getClientOriginalName()];
                $output->update(['evidence' => [...$evidence, 'attachments' => $files]]);
                $this->planning->event($plan, $r->user(), 'Supporting file added without changing output quantity', ['output_id' => $output->id]);
                $plan->reviewer->notify(new PlanningNotification($plan, 'Additional supporting evidence is available. The reported quantity is unchanged.'));
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        return back()->with('status', 'Supporting file added. The output was not counted again.');
    }

    public function contribution(Request $r, PlanningOutput $output)
    {
        $d = $r->validate(['performance_target_id' => ['required', Rule::exists('performance_targets', 'id')], 'details' => ['required', 'string', 'max:5000']]);
        $target = PerformanceTarget::findOrFail($d['performance_target_id']);
        abort_unless($target->plan && $target->root_target_id === $output->root_target_id, 422);
        $this->manage($r, $target->plan);
        DB::transaction(function () use ($target, $output, $d, $r) {
            $this->planning->lockRoot($target->plan);
            $target->refresh();
            $plan = $target->plan;
            abort_unless($target->contributes_only && $target->measurement === 'shared'
                && $target->plan_revision === $plan->revision && ! $target->needs_reconciliation
                && $plan->state === 'approved' && $plan->cycle->isOpen() && $plan->report->status !== 'approved'
                && $output->root_target_id === $target->root_target_id && ! $output->target->contributes_only, 422);
            $key = ['planning_output_id' => $output->id, 'performance_target_id' => $target->id];
            DB::table('planning_contributions')->updateOrInsert($key, fn ($exists) => [
                'details' => $d['details'], 'updated_at' => now(), ...($exists ? [] : ['created_at' => now()]),
            ]);
            $this->planning->event($plan, $r->user(), 'Contribution recorded without additional quantity', $key);
        });

        return back()->with('status', 'Contribution recorded; the output is still counted once.');
    }

    public function rate(Request $r, PerformanceTarget $target)
    {
        $plan = $target->plan;
        abort_unless($plan, 404);
        abort_if($plan->scorecard,422,'Rate the complete weighted scorecard.');
        $employeeId = $plan->employee_id ?: $plan->office->head_id;
        abort_unless($plan->reviewer_id === $r->user()->id && $employeeId !== $r->user()->id, 403);
        abort_unless($plan->state === 'approved' && $plan->cycle->isOpen() && $target->plan_revision === $plan->revision && ! $target->needs_reconciliation, 422);
        $summary = $this->planning->summary($target);
        abort_if($summary['outputs']->whereNull('validated_at')->isNotEmpty() || ($summary['outputs']->isEmpty() && max((float) $r->input('quality_rating'), (float) $r->input('efficiency_rating'), (float) $r->input('timeliness_rating')) > 0), 422, 'Validate supporting output before recording a positive rating.');
        $d = $r->validate(['quality_rating' => ['required', 'numeric', 'min:0', 'max:5'], 'efficiency_rating' => ['required', 'numeric', 'min:0', 'max:5'], 'timeliness_rating' => ['required', 'numeric', 'min:0', 'max:5'], 'remarks' => ['nullable', 'string', 'max:5000']]);
        if ($target->contributes_only && max($d['quality_rating'], $d['efficiency_rating'], $d['timeliness_rating']) > 0) {
            abort_unless($summary['outputs']->contains(fn ($out) => $out->validated_at
                && filled($summary['contributions']->get($out->id))), 422,
                'Record the contribution against validated owner evidence before assigning a positive rating.');
        }
        if ($summary['validated'] !== null && $summary['validated'] <= 0) {
            $d['quality_rating'] = $d['efficiency_rating'] = $d['timeliness_rating'] = 0;
        }
        $average = Evaluation::computeAverage($d['quality_rating'], $d['efficiency_rating'], $d['timeliness_rating']);
        DB::transaction(function () use ($target, $plan, $r, $d, $average, $employeeId) {
            CommitmentPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            abort_if($plan->report->status === 'approved', 422, 'The final performance report is already approved.');
            Evaluation::updateOrCreate(['performance_target_id' => $target->id, 'employee_id' => $employeeId], [...$d, 'rated_by' => $r->user()->id, 'rating' => $average, 'computed_rating' => Evaluation::computeRating($average, $target->weight), 'adjectival_rating' => Evaluation::adjectivalRating($average)]);
            $this->planning->event($plan, $r->user(), 'Performance rating recorded', ['target_id' => $target->id, 'ratings' => $d]);
        });

        return back()->with('status', 'Reviewer rating recorded separately from commitment approval.');
    }

    public function approvalEvidence(Request $r, CommitmentPlan $plan, PlanningEvent $event)
    {
        $this->viewPlan($r, $plan);
        abort_unless($event->commitment_plan_id === $plan->id && ! empty($event->data['evidence']), 404);

        return Storage::disk('local')->download($event->data['evidence']);
    }

    public function resubmitProposal(Request $r, TargetProposal $proposal)
    {
        abort_if(($proposal->proposal['kind'] ?? '') === 'office_target', 422, 'Use Office target proposals to review or revise this target.');
        abort_unless($proposal->submitted_by === $r->user()->id && $proposal->state === 'returned', 403);
        $cycle = EvaluationCycle::findOrFail($proposal->evaluation_cycle_id);
        abort_unless($cycle->planning_enabled && $cycle->isOpen(), 422);
        $data = $this->targetData($r);
        $origin = Office::findOrFail($proposal->office_id);
        $this->planning->organization->verify($origin);
        $reviewOffice = $this->planning->organization->firstProposalOffice($cycle, $origin, $r->user())->id;
        $proposal->update(['proposal' => $data, 'state' => 'pending', 'review_office_id' => $reviewOffice]);
        $this->planning->event(null, $r->user(), 'Proposal revised and resubmitted', ['proposal_id' => $proposal->id]);
        $this->notifyProposal($proposal);

        return back()->with('status', 'Revised proposal resubmitted.');
    }

    public function import(Request $r, CommitmentPlan $plan, TargetDocumentDraft $draft)
    {
        $this->manage($r, $plan);
        abort_unless($plan->level === 'opcr' && ! $plan->parent_id && ! $plan->cycle->multi_campus_enabled && ($r->user()->hasRole('Administrator') || $draft->document->created_by === $r->user()->id || $plan->office->head_id === $r->user()->id) && $draft->document->evaluation_cycle_id === $plan->evaluation_cycle_id, 403);
        $data = $this->targetData($r);
        $data['source_evidence'] = 'Document #'.$draft->document->id.' / draft #'.$draft->id.': '.$draft->proposal['source_excerpt'];
        DB::transaction(function () use ($r, $plan, $draft, $data) {
            $document = \App\Models\TargetDocument::whereKey($draft->target_document_id)->lockForUpdate()->firstOrFail();
            abort_unless($document->status === 'review', 422, 'Wait for document analysis to finish.');
            $draft = TargetDocumentDraft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
            if (isset($draft->proposal['weight_budget']) && abs($data['weight'] - $draft->proposal['weight']) > 0.0001) {
                throw \Illuminate\Validation\ValidationException::withMessages(['weight' => 'Use the distributed weight to preserve the document budgets.']);
            }
            abort_if($draft->performance_target_id, 422, 'This extracted target has already been imported.');
            $t = $this->planning->addTarget($plan, $r->user(), $data);
            $draft->forceFill(['performance_target_id' => $t->id])->save();
            WorkflowAudit::record($t, 'CD reviewed and imported AI document target', ['ai_proposal' => $draft->proposal], $t->toArray());
        });

        return redirect()->route('planning.show', $plan)->with('status', 'Extracted target saved in the OPCR draft.');
    }

    public function proposal(Request $r)
    {
        $data = $this->targetData($r);
        $d = $r->validate(['evaluation_cycle_id' => ['required', Rule::exists('evaluation_cycles', 'id')], 'amends_target_id' => ['nullable', Rule::exists('performance_targets', 'id')]]);
        $office = $r->user()->office;
        abort_unless($office, 403);
        $this->planning->organization->verify($office);
        $cycle = EvaluationCycle::findOrFail($d['evaluation_cycle_id']);
        abort_unless($cycle->planning_enabled && $cycle->isOpen(), 422);
        $rootOffice = $this->planning->organization->rootForOffice($cycle, $office);
        $amends = PerformanceTarget::find($d['amends_target_id'] ?? null);
        if ($amends) {
            $applicable = PerformanceTarget::where('root_target_id', $amends->root_target_id)->whereIn('commitment_plan_id', $this->planning->organization->visiblePlanIds($r->user()))->exists();
            $eligible = DB::table('target_eligibilities')->where('performance_target_id', $amends->id)->where('office_id', $office->id)->where(fn ($q) => $q->where('employee_id', $r->user()->id)->when($office->head_id === $r->user()->id, fn ($q) => $q->orWhereNull('employee_id')))->exists();
            abort_unless($amends->plan && ($applicable || $eligible || $this->planning->organization->canView($r->user(), $amends->plan)) && $amends->plan->level === 'opcr' && ! $amends->plan->parent_id && $amends->plan->office_id === $rootOffice->id && $amends->plan->evaluation_cycle_id === $cycle->id, 403);
        }
        $reviewOffice = $this->planning->organization->firstProposalOffice($cycle, $office, $r->user())->id;
        $proposal = TargetProposal::create([...$d, 'office_id' => $office->id, 'submitted_by' => $r->user()->id, 'review_office_id' => $reviewOffice, 'proposal' => $data]);
        $this->planning->event(null, $r->user(), 'Upward proposal submitted', ['proposal_id' => $proposal->id]);
        $this->notifyProposal($proposal);

        return back()->with('status', 'Proposal submitted for supervisory review.');
    }

    public function reviewProposal(Request $r, TargetProposal $proposal)
    {
        abort_if(($proposal->proposal['kind'] ?? '') === 'office_target', 422, 'Use Office target proposals to review or revise this target.');
        $d = $r->validate(['decision' => ['required', Rule::in(['forward', 'reject', 'return', 'materialize'])], 'review_notes' => ['required', 'string', 'max:5000'], 'root_plan_id' => ['nullable', Rule::exists('commitment_plans', 'id')]]);
        $cycle = $proposal->cycle;
        abort_unless($cycle->planning_enabled && $cycle->isOpen(), 422);
        $rootOffice = $this->planning->organization->rootForOffice($cycle, $proposal->office);
        if ($d['decision'] === 'materialize' && $cycle->multi_campus_enabled) {
            $root = CommitmentPlan::findOrFail($d['root_plan_id'] ?? null);
            abort_unless($root->level === 'opcr' && ! $root->parent_id && $root->office_id === $rootOffice->id && $root->office_id === $proposal->review_office_id && $root->evaluation_cycle_id === $proposal->evaluation_cycle_id, 422);
            abort_unless($proposal->state === 'pending' && $proposal->submitted_by !== $r->user()->id && $this->planning->organization->isOwner($r->user(), $root->office), 403);
            $this->manage($r, $root);
            if ($root->state === 'approved') {
                $this->planning->amend($root, $r->user(), $d['review_notes']);
            }
            $proposal->update(['review_notes' => $d['review_notes']]);

            return redirect()->route('planning.scope-create', ['plan' => $root, 'proposal_id' => $proposal->id]);
        }
        DB::transaction(function () use ($proposal, $r, $d) {
            $proposal = TargetProposal::whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            $office = Office::findOrFail($proposal->review_office_id);
            abort_unless($this->planning->organization->isOwner($r->user(), $office) && $r->user()->id !== $proposal->submitted_by, 403);
            abort_unless($proposal->state === 'pending' && EvaluationCycle::findOrFail($proposal->evaluation_cycle_id)->isOpen(), 422);
            if ($d['decision'] === 'forward') {
                $next = $this->planning->organization->nextProposalOffice($proposal->cycle, $office);
                abort_unless($next, 422, 'This proposal has reached its OPCR root. Review it for an OPCR draft, return it, or reject it.');
                $proposal->update(['review_office_id' => $next->id, 'review_notes' => $d['review_notes']]);
            } elseif ($d['decision'] === 'materialize') {
                $root = CommitmentPlan::findOrFail($d['root_plan_id'] ?? null);
                abort_unless($root->level === 'opcr' && $root->office_id === $office->id && $root->evaluation_cycle_id === $proposal->evaluation_cycle_id, 422);
                $this->manage($r, $root);
                if ($root->state === 'approved') {
                    $this->planning->amend($root, $r->user(), $d['review_notes']);
                }
                $root->refresh();
                if ($proposal->amends_target_id) {
                    $old = PerformanceTarget::findOrFail($proposal->amends_target_id);
                    abort_unless($old->commitment_plan_id === $root->id, 422);
                    $this->planning->writable($root);
                    abort_if($proposal->proposal['measurement'] !== $old->measurement || $proposal->proposal['unit'] !== $old->unit, 422, 'A different measure needs a separate target proposal.');
                    $target = $root->targets()->where('root_target_id', $old->root_target_id)->firstOrFail();
                    $target->update($proposal->proposal);
                    $this->planning->event($root, $r->user(), 'Reviewed proposal applied to target revision', ['proposal_id' => $proposal->id, 'target_id' => $target->id]);
                } else {
                    $target = $this->planning->addTarget($root, $r->user(), $proposal->proposal);
                }
                $proposal->update(['state' => 'accepted', 'root_plan_id' => $root->id, 'result_target_id' => $target->id, 'review_notes' => $d['review_notes']]);
            } else {
                $proposal->update(['state' => $d['decision'] === 'return' ? 'returned' : 'rejected', 'review_notes' => $d['review_notes']]);
            }
            $this->planning->event(null, $r->user(), 'Proposal reviewed', ['proposal_id' => $proposal->id, ...$d]);
            if ($proposal->state === 'pending') {
                $this->notifyProposal($proposal);
            } else {
                User::find($proposal->submitted_by)?->notify(new TargetProposalNotification($proposal->id, 'Your target proposal was '.$proposal->state.'. '.$d['review_notes']));
            }
        });

        return back()->with('status', 'Proposal review recorded.');
    }

    public function export(Request $r, CommitmentPlan $plan, string $format)
    {
        $this->viewPlan($r, $plan);
        $data = ['plan' => $plan, 'lines' => $plan->targets()->get()->map(fn ($t) => ['target' => $t, 'summary' => $this->planning->summary($t)])];
        if ($format === 'pdf') {
            return Pdf::loadView('planning.export', $data)->setPaper('a4', 'landscape')->download('commitments-'.$plan->id.'.pdf');
        }
        abort_unless($format === 'excel', 404);

        return response()->streamDownload(fn () => print (view('planning.export', $data)->render()), 'commitments-'.$plan->id.'.xls', ['Content-Type' => 'application/vnd.ms-excel; charset=UTF-8']);
    }
}
