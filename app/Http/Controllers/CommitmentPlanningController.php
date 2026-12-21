<?php

namespace App\Http\Controllers;

use App\Models\Campus;
use App\Models\CommitmentPlan;
use App\Models\Evaluation;
use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\OfficeTarget;
use App\Models\Opcr;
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
use App\Services\CommitmentPlanning;
use App\Services\DocumentTargetAssignment;
use App\Services\EvidenceAi;
use App\Services\GuidedTargetPlanning;
use App\Services\PcrDecisions;
use App\Services\PcrSuggestions;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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

    /** Use the same eligibility rules for the settings link and direct requests. */
    private function planningContext(User $user): array
    {
        $organization = $this->planning->organization;
        $managesPlanning = $user->hasAnyRole(['Administrator', 'Planning Officer']);
        $offices = Office::forCampus()->orderBy('name')->get();
        $ownedIds = $organization->ownedOfficeIds($user);
        $ownedOffices = $offices->whereIn('id', $ownedIds);
        $planOffices = $offices->filter(fn ($office) => $office->is_active && $office->hierarchy_verified_at
            && ($ownedOffices->contains($office) || ($office->id === $user->office_id && trim($user->planning_duties ?? '') !== '')));
        $cycles = EvaluationCycle::orderByDesc('year')->get();
        $openPlanningCycles = $cycles->filter(fn ($cycle) => $cycle->planning_enabled && $cycle->isOpen());
        $creationCycles = $openPlanningCycles->reject(fn ($cycle) => $cycle->pcr_creation_closes_at?->isPast());
        $canCreate = $creationCycles->isNotEmpty() && $planOffices->isNotEmpty();

        return compact('managesPlanning', 'offices', 'ownedIds', 'ownedOffices', 'planOffices',
            'cycles', 'openPlanningCycles', 'creationCycles', 'canCreate');
    }

    public function advancedSettings(Request $request)
    {
        $user = $request->user();
        $context = $this->planningContext($user);
        abort_unless($context['canCreate'], 403);
        $planOffices = $context['planOffices'];
        $ownedIds = $context['ownedIds'];
        $creationCycles = $context['creationCycles'];

        // A manual plan can only use its own office or its immediate parent.
        $parentOfficeIds = $planOffices->flatMap(fn ($office) => in_array($office->id, $ownedIds, true)
            ? [$office->id, $office->parent_office_id] : [$office->id])
            ->filter()->unique()->values();
        $parentPlans = CommitmentPlan::with('office:id,name,organization_scope')
            ->whereIn('office_id', $parentOfficeIds)->whereIn('evaluation_cycle_id', $creationCycles->modelKeys())
            ->whereNull('employee_id')->whereIn('level', ['opcr', 'dpcr', 'upcr'])->latest()->get();
        // An immediate parent may be visible for linking without granting access to its recipients.
        $allocationOffices = $planOffices->whereIn('id', $ownedIds)->keyBy('id');
        $periods = $creationCycles->keyBy('id');
        $allocationPlans = $parentPlans->filter(fn ($plan) => $allocationOffices->has($plan->office_id)
            && (!$user->secondaryOfficeAppointment || $user->office_id === $plan->office_id))
            ->load(['report:id,status', 'targets:id,commitment_plan_id,plan_revision,target,quantity,unit,measurement,whole_numbers'])
            ->filter(fn ($plan) => $plan->targets->isNotEmpty() && $plan->report && !$plan->report->isFinished())
            ->each(fn ($plan) => $plan->setRelation('cycle', $periods->get($plan->evaluation_cycle_id))
                ->setRelation('office', $allocationOffices->get($plan->office_id)));
        $people = User::with('office:id,name')->select('id', 'name', 'office_id', 'planning_duties')
            ->whereIn('office_id', $planOffices->modelKeys())->orderBy('name')
            ->when(!$user->hasRole('Administrator'), fn ($query) => $query
                ->where(fn ($person) => $person->whereKey($user->id)->orWhereIn('office_id', $ownedIds)))->get();
        $allocationTarget = null;
        $allocationData = [];
        if ($request->filled('target_id')) {
            $id = $request->validate(['target_id' => ['required', 'integer', 'min:1']])['target_id'];
            $plan = $allocationPlans->first(fn ($plan) => $plan->targets->contains((int) $id));
            abort_unless($plan, 403);
            $allocationTarget = $plan->targets->find($id)->setRelation('plan', $plan);
            $this->authorizeAllocation($request, $allocationTarget);
            $allocationData = [
                'offices' => Office::forCampus()->where('parent_office_id', $plan->office_id)
                    ->whereNotNull('head_id')->whereNotNull('hierarchy_verified_at')->orderBy('name')->get(['id', 'name']),
                'personnel' => $people->where('office_id', $plan->office_id)->filter(fn ($person) => filled($person->planning_duties)),
                'eligibilities' => DB::table('target_eligibilities')->where('performance_target_id', $id)->get(),
                'suggestion' => $this->planning->suggestion($allocationTarget),
            ];
        }
        return view('planning.advanced-settings', [
            'allocationPlans' => $allocationPlans, 'allocationTarget' => $allocationTarget, 'allocationData' => $allocationData,
            'user' => $user, 'managesPlanning' => $context['managesPlanning'],
            'planOffices' => $planOffices, 'creationCycles' => $creationCycles,
            'parentPlans' => $parentPlans, 'people' => $people,
        ]);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $context = $this->planningContext($user);
        $managesPlanning = $context['managesPlanning'];
        $offices = $context['offices'];
        $ownedIds = $context['ownedIds'];
        $cycles = $context['cycles'];
        $plans = $this->planning->organization->visiblePlans($user)->with(['employee:id,name', 'lastAmendment'])->latest()->get();
        $officeMap = $offices->keyBy('id');
        $cycleMap = $cycles->keyBy('id');
        if ($officeMap->has($user->office_id)) $user->setRelation('office', $officeMap[$user->office_id]);
        foreach ($plans as $plan) {
            if ($cycleMap->has($plan->evaluation_cycle_id)) $plan->setRelation('cycle', $cycleMap[$plan->evaluation_cycle_id]);
        }
        $setupOffices = $managesPlanning ? $context['ownedOffices'] : collect();
        $people = $setupOffices->isEmpty() ? collect() : User::select('id', 'name', 'office_id')->orderBy('name')
            ->when(! $user->hasRole('Administrator'), fn ($query) => $query
                ->where(fn ($person) => $person->whereKey($user->id)->orWhereIn('office_id', $ownedIds)))->get();

        // Include archived offices in labels only, never in the selectable office list.
        $models = $plans->toBase()->concat($people);
        $missing = $models->pluck('office_id')->filter()->unique()->diff($officeMap->keys());
        if ($missing->isNotEmpty()) {
            $officeMap = $officeMap->merge(Office::whereKey($missing->all())->get())->keyBy('id');
        }
        foreach ($models as $model) $model->setRelation('office', $officeMap->get($model->office_id));

        $proposals = TargetProposal::with(['office', 'reviewOffice', 'cycle', 'author'])
            ->whereNull('proposal->kind')->where(fn ($query) => $query
                ->where('submitted_by', $user->id)->orWhereIn('review_office_id', $ownedIds))->latest()->get();

        $workspace = app(\App\Services\OpcrWorkspace::class);
        $roots = $workspace->roots($user);
        $uploadCycles = $cycles->filter(fn ($cycle) => $cycle->isOpen() &&
            ($managesPlanning || $workspace->forCycle($roots, $cycle)->isNotEmpty()));
        $sharedRoots = $uploadCycles->mapWithKeys(fn ($cycle) => [$cycle->id => $workspace->forCycle($roots, $cycle)
            ->map->only(['id', 'name'])->values()]);
        return view('planning.index', [
            'uploadCycles' => $uploadCycles, 'sharedRoots' => $sharedRoots,
            'canUploadOpcr' => $managesPlanning || $roots->isNotEmpty(),
            'sharedUploads' => $roots->isEmpty() ? collect() : $workspace->documents($user, $roots)
                ->whereNotNull('workspace_office_id')->whereIn('evaluation_cycle_id', $uploadCycles->modelKeys())
                ->with(['workspaceOffice:id,name', 'evaluationCycle', 'uploader:id,name'])
                ->withCount(['drafts', 'drafts as remaining_count' => fn ($drafts) => $drafts
                    ->whereNull('office_target_id')->whereNull('performance_target_id')])
                ->latest('id')->limit(5)->get(),
            'plans' => $plans,
            'assignedOfficeTargets' => OfficeTarget::with(['createdBy', 'evaluationCycle'])
                ->whereNull('performance_target_id')->assignedTo($user)
                ->latest()->orderByDesc('id')->paginate(10, pageName: 'assigned_page')->withQueryString()->fragment('assigned-targets'),
            'managesPlanning' => $managesPlanning,
            'canCreate' => $context['canCreate'],
            'cycles' => $cycles,
            'manualEntries' => $managesPlanning ? TargetDocument::where('path', '')
                ->when(! $user->hasRole('Administrator'), fn ($query) => $query->where('created_by', $user->id))
                ->with(['drafts', 'evaluationCycle'])->latest()->paginate(10, pageName: 'manual_page') : null,
            'openPlanningCycles' => $context['openPlanningCycles'],
            'offices' => $offices,
            'setupOffices' => $setupOffices,
            'people' => $people,
            'myProposals' => $proposals->where('submitted_by', $user->id),
            'reviewProposals' => $proposals->where('submitted_by', '!=', $user->id),
        ]);
    }

    public function organization(Request $r, Office $office)
    {
        abort_unless($this->planning->organization->hasGrant($r->user(), $office), 403);
        if ($office->parent_office_id) {
            $r->mergeIfMissing(['parent_office_id' => $office->parent_office_id, 'head_id' => $office->head_id]);
        }
        $data = $r->validate(['parent_office_id' => ['nullable', 'integer', Rule::exists('offices', 'id')->where('is_active', true)], 'planning_level' => ['required', Rule::in(['office', 'division', 'unit'])], 'mandate' => ['required', 'string', 'max:10000'], 'head_id' => ['required', Rule::exists('users', 'id')], 'planning_reviewer_id' => ['required_without:parent_office_id', 'nullable', Rule::exists('users', 'id')], 'verified' => ['accepted']]);
        DB::transaction(function () use ($office, $data, $r) {
            // Serialize hierarchy changes so concurrent reparenting cannot create cycles.
            Office::orderBy('id')->lockForUpdate()->get();
            if (CommitmentPlan::where('office_id', $office->id)->exists()) {
                throw ValidationException::withMessages(['office_id' => 'This office has commitment plans. Keep the historical reporting structure; configure a new office for a changed structure.']);
            }
            unset($data['verified']);
            if (! empty($data['parent_office_id'])) {
                $data['planning_reviewer_id'] = Office::findOrFail($data['parent_office_id'])->head_id;
                if (! $data['planning_reviewer_id']) {
                    throw ValidationException::withMessages(['parent_office_id' => 'Set the responsible head of the parent office first.']);
                }
            }
            $office->update([...$data, 'hierarchy_verified_at' => now()]);
            $office->refresh();
            $this->planning->organization->verify($office);
            if ($office->wasChanged('head_id')) {
                Office::where('parent_office_id', $office->id)->update(['planning_reviewer_id' => $office->head_id]);
            }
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
        $needsAssignmentPublication = $plan->state === 'draft' && ! $plan->isPlannerAssigned()
            && \App\Models\PlanningEvent::whereIn('commitment_plan_id', PerformanceTarget::whereIn('id', $plan->targets()->select('root_target_id'))->select('commitment_plan_id'))
                ->whereIn('action', ['Document target assigned to personnel drafts', 'Document target assigned and approved'])->exists();
        $canManage = $this->planning->organization->canPrepare($r->user(), $plan);
        $draft = $canManage && $plan->state === 'draft';
        $rootDraft = $draft && !$plan->parent_id;
        $lines = $this->planning->lines($plan, withEvidence: true);
        $ids = $lines->pluck('target.id');

        // The parent picker is only rendered while editing a child draft.
        $sources = $draft && $plan->parent ? $this->planning->draftSources($plan) : collect();
        $delegations = $plan->level === 'ipcr' || $ids->isEmpty() ? collect() : PerformanceTarget::assignedChildren($ids)
            ->get(['parent_target_id', 'commitment_plan_id', 'quantity', 'unit']);
        $delegatedIds = $delegations->pluck('parent_target_id')->all();
        if ($delegations->isNotEmpty() && $plan->belongsToActiveRecipient($r->user())) {
            $delegations->load(['plan.employee:id,name', 'plan.office:id,name']);
        }

        if ($r->user()->office_id === $plan->office_id) $r->user()->setRelation('office', $plan->office);
        if ($plan->employee_id === $r->user()->id && !$r->session()->get('use_secondary_office')) {
            $plan->setRelation('employee', $r->user());
        }
        $plan->report?->setRelation('commitmentPlan', $plan);
        if ($plan->state === 'approved') {
            $plan->report?->loadMissing('statusHistories.actor:id,name');
        }
        if ($plan->report?->office_id === $plan->office_id && $plan->level !== 'opcr') {
            $plan->report->setRelation('reportOffice', $plan->office);
        }
        if ($plan->employee_id && $plan->report?->employee_id === $plan->employee_id) {
            $plan->report->setRelation('employee', $plan->employee);
        }

        $suggestions = app(PcrSuggestions::class);
        $indicators = $plan->state === 'approved' ? $suggestions->indicators($plan, $lines->pluck('target')) : [];
        $canRateTargets = $plan->state === 'approved' && $plan->cycle->isOpen() && !$plan->report->isFinished()
            && $this->isRatingReviewer($r->user(), $plan);
        $savedScores = $canRateTargets ? Evaluation::whereIn('performance_target_id', $ids)
            ->where('employee_id', $plan->responsibleUserId())->get()->keyBy('performance_target_id') : collect();
        $reviewHints = $canRateTargets && $plan->report->status !== 'returned'
            ? $this->ratingDrafts($plan, $lines, enqueue: true) : [];

        $events = $plan->events()->select('planning_events.*')
            ->selectSub(User::select('name')->whereColumn('users.id', 'planning_events.actor_id'), 'actor_name')
            ->paginate(20);
        if ($events->onFirstPage()) {
            $amendment = $events->getCollection()->first(fn ($event) => in_array($event->action, \App\Services\PlanAmendment::ACTIONS, true));
            if ($amendment || !$events->hasMorePages()) $plan->setRelation('lastAmendment', $amendment);
        }

        $canDelegate = $lines->contains(fn ($line) => $plan->canDelegate($r->user(), $line['target'])
            && !in_array($line['target']->id, $delegatedIds, true) && $line['summary']['outputs']->isEmpty())
            && !$plan->openAmendment();
        $capacities = $canDelegate ? DB::table('planning_drivers')->whereIn('performance_target_id', $ids)
            ->where('office_id', $plan->office_id)->whereNotNull('employee_id')->whereNotNull('capacity')
            ->whereDate('valid_until', '>=', today())->get(['performance_target_id', 'employee_id', 'capacity'])
            ->groupBy('performance_target_id') : collect();

        return view('planning.show', [
            'capacities' => $capacities,
            'delegationEmployees' => $canDelegate ? app(DocumentTargetAssignment::class)->directory($r->user(), $plan->office_id) : null,
            'indicators' => $indicators, 'reviewHints' => $reviewHints, 'savedScores' => $savedScores, 'canRateTargets' => $canRateTargets,
            'plan' => $plan, 'lines' => $lines, 'sources' => $sources, 'canManage' => $canManage,
            'delegatedIds' => $delegatedIds, 'delegatedLines' => $delegations->groupBy('parent_target_id'),
            'needsAssignmentPublication' => $needsAssignmentPublication,
            'scopeDrafts' => $rootDraft ? TargetScopeDraft::where('commitment_plan_id', $plan->id)->where('plan_revision', $plan->revision)
                ->where('created_by', $r->user()->id)->whereNull('performance_target_id')->latest()->get() : collect(),
            'recipientOffices' => $rootDraft && $lines->contains(fn ($line) => $line['target']->scope_metadata)
                ? Office::where('planning_level', 'division')->with('campusRecord')->get()
                    ->filter(fn ($o) => in_array($plan->office_id, $this->planning->organization->ancestors($o), true)) : collect(),
            'campuses' => $rootDraft && $plan->cycle->multi_campus_enabled ? Campus::where('is_active', true)->get() : collect(),
            'events' => $events,
        ]);
    }

    public function target(Request $r, CommitmentPlan $plan)
    {
        $this->manage($r, $plan);
        if (! $plan->parent_id) {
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
            abort_unless($target->plan_revision === $locked->revision, 422);
            if (! $plan->parent_id) {
                $data = $this->targetData($r);
                if ($target->scope_metadata) {
                    $scope = $r->validate(GuidedTargetController::scopeRules());
                    $data = app(GuidedTargetPlanning::class)->normalize($plan, [...$data, ...$scope]);
                    $data['scope_metadata'] += ['confirmed_by' => $r->user()->id, 'confirmed_at' => now()->toIso8601String()];
                }
            } else {
                $data = $r->validate(['quantity' => ['required', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'], 'weight' => ['required', 'numeric', 'min:0', 'max:100'], 'source_target_id' => ['required', Rule::exists('performance_targets', 'id')], 'override_reason' => ['required', 'string', 'max:5000']]);
                $source = PerformanceTarget::findOrFail($data['source_target_id']);
                abort_unless($source->commitment_plan_id === $plan->parent_id && $source->plan_revision === $plan->parent->revision && $this->planning->eligible($source, $plan), 422, 'Select a current eligible parent target.');
                abort_unless($source->root_target_id === $target->root_target_id, 422, 'Reconcile with the same OPCR target lineage. Add a separate target for a different responsibility.');
                foreach (['measurement', 'unit', 'whole_numbers', 'standards', 'deadline', 'source_evidence', 'success_indicator'] as $key) {
                    $data[$key] = $source->$key;
                }
                if ($source->measurement !== 'count') {
                    $data['quantity'] = $source->quantity;
                }
                $data += ['scope_metadata' => $source->scope_metadata, 'parent_target_id' => $source->id, 'source_revision' => $plan->parent->revision, 'needs_reconciliation' => false, 'allocation_basis' => ['override_reason' => $data['override_reason'], 'confirmed_by' => $r->user()->id, 'suggestion' => $this->planning->suggestion($source)]];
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
            if (! $plan->parent_id && $target->supersedes_id) {
                $previous = PerformanceTarget::findOrFail($target->supersedes_id);
                abort_if($data['measurement'] !== $previous->measurement || $data['unit'] !== $previous->unit, 422, 'Keep the approved measurement and unit. Add a separate target for a different measure.');
            }
            if ($data['measurement'] === 'shared') {
                $data['quantity'] = $target->contributes_only ? 0 : 1;
            }
            $locked->cycle->validateSchedule($data);
            $before = $target->toArray();
            $target->update($data);
            if ($target->scope_metadata) {
                DB::table('target_eligibilities')->where('performance_target_id', $target->id)->whereNull('employee_id')->delete();
                app(GuidedTargetPlanning::class)->syncEligibility($target, $r->user());
            }
            WorkflowAudit::record($target, 'Commitment target edited', $before, $target->fresh()->toArray());
            $locked->update(['agreed_at' => null]);
            $this->planning->event($plan, $r->user(), 'Draft target changed', ['target_id' => $target->id]);
        });

        return back()->with('status', 'Draft target updated.');
    }

    private function authorizeAllocation(Request $request, PerformanceTarget $target): void
    {
        $plan = $target->plan ?? abort(404);
        abort_unless(!$plan->employee_id && in_array($plan->level, ['opcr', 'dpcr', 'upcr'], true)
            && $this->planning->organization->isOwner($request->user(), $plan->office), 403);
        $plan->cycle->ensurePcrCreationOpen();
        abort_unless($plan->office->is_active && $plan->office->hierarchy_verified_at
            && $plan->cycle->planning_enabled && $target->plan_revision === $plan->revision
            && $plan->report && !$plan->report->isFinished(), 422, 'Choose a current office target in an open planning period.');
    }

    public function eligibility(Request $r, PerformanceTarget $target)
    {
        $this->authorizeAllocation($r, $target);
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
            ($person ?? $office->head)?->notify(new PlanningNotification($target->plan, 'A target has been confirmed as relevant to your duties. Open Commitment Planning to prepare or review your draft.', route('planning.index')));
        });

        return redirect()->route('planning.advanced-settings', ['target_id' => $target->id])
            ->with('status', 'Target relevance confirmed.');
    }

    public function driver(Request $r, PerformanceTarget $target)
    {
        $this->authorizeAllocation($r, $target);
        abort_unless($target->measurement === 'count', 422, 'Calculated shares apply only to count targets.');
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

        return redirect()->route('planning.advanced-settings', ['target_id' => $target->id])
            ->with('status', 'Workload saved. Review the suggested shares below.');
    }

    public function suggest(Request $r, CommitmentPlan $plan, AiAssistant $ai)
    {
        $this->manage($r, $plan);
        $context = ['office_mandate' => $plan->office->mandate, 'employee_duties' => $plan->employee?->planning_duties, 'targets' => $plan->parent?->targets()->get(['id', 'target', 'success_indicator', 'standards'])->toArray() ?? []];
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
            abort_unless($plan->cycle->isOpen() && ($plan->isPlannerAssigned()
                ? $plan->canAcceptAssignment($r->user())
                : $plan->employee_id === $r->user()->id && in_array($plan->state, ['draft', 'submitted'])), 403);
            $r->validate(['confirmed' => ['accepted']]);
            DB::transaction(function () use ($plan, $r) {
                $this->planning->lockRoot($plan);
                $plan->refresh();
                abort_unless($plan->cycle->isOpen() && ! $plan->targets()->where('needs_reconciliation', true)->exists()
                    && !$plan->report->isFinished(), 422, 'The assignments changed or the final report is archived.');
                if ($plan->agreed_at) return;
                if ($plan->isPlannerAssigned()) {
                    abort_unless($plan->canAcceptAssignment($r->user()), 403);
                    if (!$plan->employee_id && $plan->report->status === 'draft') {
                        $plan->report->update(['prepared_by' => $r->user()->id]);
                    }
                }
                $plan->update(['agreed_at' => now()]);
                $this->planning->event($plan, $r->user(), $plan->employee_id ? 'Employee agreed' : 'Office head accepted targets');
                if ($plan->isPlannerAssigned() && $plan->state === 'approved') $this->planning->project($plan);
            });
        } elseif ($action === 'approve' && $plan->level === 'opcr' && $plan->report->internalReviewOnly()) {
            $this->planning->approve($plan, $r->user());
        } elseif ($action === 'approve') {
            $d = $r->validate(['pmt_reviewer' => ['nullable', 'string', 'max:255'], 'university_approver' => ['nullable', 'string', 'max:255'], 'approved_on' => ['nullable', 'date', 'before_or_equal:today'], 'evidence' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240']]);
            $path = $r->file('evidence')?->store('planning-approvals', 'local');
            try {
                $this->planning->approve($plan, $r->user(), [...$d, 'evidence' => $path]);
            } catch (\Throwable $e) {
                if ($path) {
                    Storage::disk('local')->delete($path);
                } throw $e;
            }
        } elseif (in_array($action, ['amend', 'resubmit-amendment', 'withdraw-amendment', 'approve-amendment', 'return-amendment'], true)) {
            $status = app(\App\Services\PlanAmendment::class)->handle($plan, $r->user(), $action, $r->all());

            return redirect(route('planning.show', $plan).'#amendment')->with('status', $status);
        } elseif ($action === 'return') {
            abort_unless($r->user()->id === $plan->reviewer_id && in_array($plan->state, ['submitted', 'endorsed'], true), 403);
            if ($r->user()->hasRole('Campus Director')) {
                abort_unless(app(\App\Services\TargetHierarchy::class)->isParentOfficeHead($r->user(), $plan->office), 403);
            }
            $d = $r->validate(['reason' => ['required', 'string', 'max:5000']]);
            $plan->update(['state' => 'draft', 'agreed_at' => null]);
            $this->planning->event($plan, $r->user(), 'Returned for correction', $d);
        } else {
            abort(404);
        }

        return back()->with('status', 'Commitment planning updated.');
    }

    public function delegate(Request $r, PerformanceTarget $target, DocumentTargetAssignment $assignment)
    {
        $data = $r->validate([
            'allocations' => ['required', 'array', 'min:1', 'max:100'],
            'allocations.*' => ['nullable', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'],
            'confirmed' => ['accepted'],
        ]);
        try {
            $assignment->delegate($target, $r->user(), $data['allocations']);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            if ($e->getStatusCode() !== 422) throw $e;
            throw ValidationException::withMessages(['assignment' => $e->getMessage() ?: 'Check the employee IPCR and office assignment.']);
        }

        return redirect(route('planning.show', $target->commitment_plan_id).'#target-'.$target->id)
            ->with('status', 'Employees notified. They can accept the target in My Assigned Targets and upload their MOV.');
    }

    public function output(Request $r, PerformanceTarget $target)
    {
        abort_unless($target->plan, 404);
        $p = $target->plan;
        abort_unless($p->isPlannerAssigned() ? $p->belongsToActiveRecipient($r->user()) : $p->responsibleUserId() === $r->user()->id, 403);
        abort_unless($p->state === 'approved' && $p->cycle->isOpen() && $target->plan_revision === $p->revision && ! $target->needs_reconciliation, 422, 'Approve and reconcile commitments before reporting output.');
        abort_if($p->isPlannerAssigned() && ! $p->agreed_at, 422, 'Accept your assigned targets before recording accomplishments.');
        if ($p->isPlannerAssigned()) {
            $r->merge([
                'reference' => $r->filled('reference') ? $r->input('reference') : 'OUTPUT-'.\Illuminate\Support\Str::uuid(),
                'details' => $r->filled('details') ? $r->input('details') : 'User-reported accomplishment; quantity supplied separately. Evidence verification pending.',
            ]);
        }
        abort_if($target->contributes_only, 422, 'Record a contribution against the accountable owner’s output; do not report another copy.');
        abort_if(PerformanceTarget::where('parent_target_id', $target->id)->whereHas('plan', fn ($q) => $q->where('state', 'approved'))->exists(), 422, 'Record work against its responsible lower-level target, not its parent summary.');
        // Existing single-file clients and the multi-file picker share the same storage layout.
        $files = array_values(\Illuminate\Support\Arr::wrap($r->file('evidence')));
        validator(['files' => $files], [
            'files' => ['required', 'array', 'min:1', 'max:11'],
            'files.*' => ['required', ...\App\Support\MovUpload::IMAGE_RULES],
        ])->validate();
        $d = $r->validate(['reference' => ['required', 'string', 'max:255'], 'details' => ['required', 'string', 'max:5000'], 'quantity' => ['required', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'], 'numerator' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'], 'denominator' => ['nullable', 'numeric', 'gt:0', 'max:9999999999.99']]);
        if (collect($files)->sum(fn ($file) => $file->getSize()) > 32 * 1024 * 1024) {
            throw ValidationException::withMessages(['evidence' => 'Use at most 32 MB of supporting images for one accomplishment.']);
        }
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
        abort_if($p->isPlannerAssigned() && isset($mode['submission_mode']) && $mode['submission_mode'] !== 'cumulative', 422, 'Report the cumulative actual total for this assigned target.');
        $d['submission_mode'] = $mode['submission_mode'] ?? ($p->isPlannerAssigned() ? 'cumulative' : 'incremental');
        $d['reference'] = mb_strtoupper(trim($d['reference']));
        $stored = [];
        $outputId = null;
        try {
            foreach ($files as $file) {
                $path = $file->store('planning-outputs', 'local');
                if (!$path) throw ValidationException::withMessages(['evidence' => 'Could not save the MOV. Please try again.']);
                $stored[] = ['path' => $path, 'name' => $file->getClientOriginalName()];
            }
            $evidence = $stored[0];
            if (count($stored) > 1) $evidence['attachments'] = array_slice($stored, 1);
            DB::transaction(function () use ($d, $r, $evidence, $target, $p, &$outputId) {
                $this->planning->lockRoot($p);
                $p->refresh();
                $target->refresh();
                $report = $p->report()->lockForUpdate()->firstOrFail();
                \App\Services\ReportCorrection::assertEvidenceEditable($report);
                if ($p->isPlannerAssigned()) {
                    abort_unless(in_array($report->status, ['draft', 'returned'], true), 422, 'The performance report is under review or archived.');
                    abort_if($p->level !== 'ipcr' && $target->hasAssignedChildren(), 422, 'This target is delegated. Report the work on the receiving plan.');
                }
                abort_unless($p->state === 'approved' && $p->cycle->isOpen() && ! $target->needs_reconciliation && !$p->report->isFinished(), 422, 'Commitments changed or the final report is archived. Refresh before reporting.');
                abort_if($p->isPlannerAssigned() && ! $p->agreed_at, 422, 'Accept your assigned targets before recording accomplishments.');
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
                $out = PlanningOutput::create([...$d, 'performance_target_id' => $target->id, 'root_target_id' => $target->root_target_id, 'evidence' => $evidence, 'submitted_by' => $r->user()->id]);
                $outputId = $out->id;
                $this->planning->event($p, $r->user(), 'Output reported', ['output_id' => $out->id, 'reference' => $d['reference']]);
                $p->reviewer->notify(new PlanningNotification($p, 'Supporting output is ready for validation.'));
                $this->planning->project($p);
            });
        } catch (\Throwable $e) {
            foreach ($stored as $file) Storage::disk('local')->delete($file['path']);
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
        abort_unless(($p->isPlannerAssigned() ? $p->isAssignedReviewer($r->user()) : $p->reviewer_id === $r->user()->id) && $output->submitted_by !== $r->user()->id && $p->cycle->isOpen(), 403);
        DB::transaction(function () use ($output, $r, $p) {
            $this->planning->lockRoot($p);
            abort_if($p->report->isFinished(), 422, 'The final performance report is archived.');
            $output = PlanningOutput::whereKey($output->id)->lockForUpdate()->firstOrFail();
            if ($p->isPlannerAssigned() && $output->target->measurement === 'count') {
                abort_unless($output->analysis?->isReady() && ($output->analysis->findings['reported_quantity_supported'] ?? false),
                    422, 'AI has not verified the complete reported quantity. Review or add supporting evidence first.');
                abort_unless(is_numeric($output->analysis->findings['verified_completed_value'] ?? null)
                    && $output->analysis->findings['verified_completed_value'] >= $output->quantity, 422, 'The verified quantity does not cover this claim.');
            }
            if ($output->validated_at) {
                return;
            }
            $output->update(['validated_at' => now(), 'validated_by' => $r->user()->id]);
            $this->planning->event($p, $r->user(), 'Output validated', ['output_id' => $output->id]);
            User::find($output->submitted_by)?->notify(new PlanningNotification($p, 'Supporting output was validated. Performance ratings remain separate.'));
        });

        if (PcrSuggestions::enabled()) {
            DB::afterCommit(fn () => app(PcrSuggestions::class)->onValidation($output->target));
        }

        return back()->with('status', 'Output validated. Ratings remain a separate decision.');
    }

    public function download(Request $r, PlanningOutput $output)
    {
        $canContribute = PerformanceTarget::where('root_target_id', $output->root_target_id)->where('contributes_only', true)->get()->contains(fn ($t) => $this->planning->organization->canView($r->user(), $t->plan));
        abort_unless($canContribute || $this->planning->organization->canView($r->user(), $output->target->plan), 403);

        $file = $output->evidence;
        if ($r->filled('attachment')) {
            $d = $r->validate(['attachment' => ['required', 'integer', 'min:0', 'max:9']]);
            $file = $output->evidence['attachments'][$d['attachment']] ?? abort(404);
        }

        return Storage::disk('local')->download($file['path'], $file['name']);
    }

    public function correctClaim(Request $r, PlanningOutput $output)
    {
        $plan = $output->target->plan;
        abort_unless($plan->isPlannerAssigned() && $plan->belongsToActiveRecipient($r->user()) && $output->submitted_by === $r->user()->id && $plan->cycle->isOpen(), 403);
        $data = $r->validate(['quantity' => ['required', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2']]);
        DB::transaction(function () use ($plan, $output, $data, $r) {
            $this->planning->lockRoot($plan);
            $output->refresh();
            $report = $plan->report->newQuery()->whereKey($plan->report_id)->lockForUpdate()->firstOrFail();
            abort_unless($report->status === 'draft' && ! $output->validated_at, 422, 'A reviewed or submitted claim cannot be changed here.');
            abort_unless($output->target->measurement === 'count' && $output->submission_mode === 'cumulative'
                && ! PlanningOutput::where('performance_target_id', $output->performance_target_id)->where('id', '>', $output->id)->exists(), 422, 'Correct only the latest cumulative claim.');
            abort_if($output->target->whole_numbers && floor((float) $data['quantity']) !== (float) $data['quantity'], 422, 'Enter a whole output quantity.');
            $validated = PlanningOutput::where('performance_target_id', $output->performance_target_id)->whereNotNull('validated_at')->max('quantity') ?? 0;
            abort_if($data['quantity'] < $validated, 422, 'A previously validated total needs reviewer reconciliation before it can decrease.');
            $before = $output->quantity;
            $output->update(['quantity' => $data['quantity']]);
            $this->planning->event($plan, $r->user(), 'Reported claim corrected before validation', ['output_id' => $output->id, 'previous_quantity' => $before, 'corrected_quantity' => $data['quantity']]);
            $this->planning->project($plan);
        });
        app(\App\Services\EvidenceProcessing::class)->queue($output->fresh(), (bool) config('spms.ai.enabled'));

        return back()->with('status', 'Claim corrected and queued for evidence reanalysis.');
    }

    public function supplement(Request $r, PlanningOutput $output)
    {
        $plan = $output->target->plan;
        abort_unless((! $plan->isPlannerAssigned() || $plan->belongsToActiveRecipient($r->user())) && $output->submitted_by === $r->user()->id && $plan->cycle->isOpen() && !$plan->report->isFinished(), 403);
        $r->validate(['evidence' => ['required', ...\App\Support\MovUpload::IMAGE_RULES]]);
        $path = $r->file('evidence')->store('planning-outputs', 'local');
        try {
            DB::transaction(function () use ($output, $plan, $path, $r) {
                $this->planning->lockRoot($plan);
                $output = PlanningOutput::whereKey($output->id)->lockForUpdate()->firstOrFail();
                $report = $plan->report()->lockForUpdate()->firstOrFail();
                \App\Services\ReportCorrection::assertEvidenceEditable($report);
                if ($plan->isPlannerAssigned()) {
                    abort_unless(in_array($report->status, ['draft', 'returned'], true), 422, 'The performance report is under review or archived.');
                }
                abort_if($report->isFinished(), 422, 'The final performance report is archived.');
                $evidence = $output->evidence;
                $files = $evidence['attachments'] ?? [];
                abort_if(count($files) >= 10, 422, 'This output already has ten additional files.');
                $bytes = collect([$evidence, ...$files])->sum(fn ($item) => Storage::disk('local')->size($item['path']));
                if ($bytes + $r->file('evidence')->getSize() > 32 * 1024 * 1024) {
                    throw ValidationException::withMessages(['evidence' => 'Use at most 32 MB of supporting images for one accomplishment.']);
                }
                $files[] = ['path' => $path, 'name' => $r->file('evidence')->getClientOriginalName()];
                $output->update(['evidence' => [...$evidence, 'attachments' => $files]]);
                if ($plan->isPlannerAssigned() && $output->validated_at) {
                    $this->planning->event($plan, $r->user(), 'New evidence requires renewed output validation', $output->only(['id', 'validated_at', 'validated_by']));
                    $output->update(['validated_at' => null, 'validated_by' => null]);
                }
                $this->planning->event($plan, $r->user(), 'Supporting file added without changing output quantity', ['output_id' => $output->id]);
                $plan->reviewer->notify(new PlanningNotification($plan, 'Additional supporting evidence is available. The reported quantity is unchanged.'));
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        app(\App\Services\EvidenceProcessing::class)->queue($output->fresh(), (bool) config('spms.ai.enabled'));

        return back()->with('status', 'Supporting file added and queued for analysis with the original MOV. The output was not counted again.');
    }

    public function contribution(Request $r, PlanningOutput $output)
    {
        $d = $r->validate(['performance_target_id' => ['required', Rule::exists('performance_targets', 'id')], 'details' => ['required', 'string', 'max:5000']]);
        $target = PerformanceTarget::findOrFail($d['performance_target_id']);
        abort_unless($target->plan && $target->root_target_id === $output->root_target_id, 422);
        $this->manage($r, $target->plan);
        DB::table('planning_contributions')->updateOrInsert(['planning_output_id' => $output->id, 'performance_target_id' => $target->id], ['details' => $d['details'], 'created_at' => now(), 'updated_at' => now()]);
        $this->planning->event($target->plan, $r->user(), 'Contribution recorded without additional quantity', ['output_id' => $output->id]);

        return back()->with('status', 'Contribution recorded; the output is still counted once.');
    }

    private function isRatingReviewer(User $actor, CommitmentPlan $plan): bool
    {
        $ownerId = $plan->responsibleUserId();
        if (!$ownerId || $actor->id === $ownerId || $plan->reviewer_id !== $actor->id
            || ($plan->isPlannerAssigned() && !$plan->isAssignedReviewer($actor))) {
            return false;
        }

        return !$actor->hasRole('Campus Director') || (app(\App\Services\TargetHierarchy::class)->isParentOfficeHead($actor, $plan->office)
            && User::officeHeads()->whereKey($ownerId)->exists());
    }

    private function ratingDrafts(CommitmentPlan $plan, Collection $lines, bool $enqueue, ?int $retryId = null): array
    {
        $amending = $plan->openAmendment()?->data['target_id'] ?? null;
        $eligible = $lines->reject(fn ($line) => $line['target']->evaluations_exists || $line['target']->id === $amending);
        abort_if($retryId && !$eligible->contains('target.id', $retryId), 422);

        return app(PcrSuggestions::class)->reviews($eligible, $enqueue, $retryId);
    }

    public function ratingSuggestions(Request $r, CommitmentPlan $plan)
    {
        $this->viewPlan($r, $plan);
        abort_unless($this->isRatingReviewer($r->user(), $plan), 403);
        $data = $r->validate([
            'workspace' => ['required', 'string'],
            'revision' => ['required', 'integer'],
            'retry_id' => ['nullable', 'integer', 'min:1'],
        ]);
        abort_unless($data['workspace'] === $r->user()->workspaceKey() && (int) $data['revision'] === $plan->revision
            && $plan->state === 'approved' && $plan->cycle->isOpen()
            && !$plan->report->isFinished() && $plan->report->status !== 'returned', 409);

        $drafts = $this->ratingDrafts($plan, $this->planning->lines($plan, withEvidence: true), false, $r->integer('retry_id') ?: null);

        return response()->json(['drafts' => $drafts])->header('Cache-Control', 'private, no-store');
    }

    public function rate(Request $r, PerformanceTarget $target)
    {
        $plan = $target->plan;
        abort_unless($plan, 404);
        $employeeId = $plan->responsibleUserId();
        abort_unless($this->isRatingReviewer($r->user(), $plan), 403);
        abort_unless($plan->state === 'approved' && $plan->cycle->isOpen() && $target->plan_revision === $plan->revision && ! $target->needs_reconciliation, 422);
        $data = $r->validate([
            'quality_rating' => ['required', 'numeric', 'min:0', 'max:5'],
            'efficiency_rating' => ['required', 'numeric', 'min:0', 'max:5'],
            'timeliness_rating' => ['required', 'numeric', 'min:0', 'max:5'],
            'verified_ratings' => ['sometimes', 'accepted'],
            'remarks' => ['nullable', 'string', 'max:5000'],
            'approve_target' => ['sometimes', 'accepted'],
        ]);
        $approve = $r->boolean('approve_target');
        unset($data['approve_target'], $data['verified_ratings']);
        $message = DB::transaction(function () use ($target, $plan, $r, $data, $approve, $employeeId) {
            $this->planning->lockRoot($plan);
            $plan = CommitmentPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $target->refresh();
            $report = $plan->report()->lockForUpdate()->firstOrFail();
            abort_if($report->status === 'returned', 422, 'Wait for the corrected report before rating the target.');
            abort_if(($plan->openAmendment()?->data['target_id'] ?? null) === $target->id, 422, 'Resolve the amendment before rating this target.');
            abort_if($report->isFinished() || $plan->state !== 'approved' || $target->plan_revision !== $plan->revision
                || $target->needs_reconciliation || $employeeId !== $plan->responsibleUserId() || $plan->reviewer_id !== $r->user()->id,
                422, 'The report changed. Reload the plan before rating.');
            $summary = $this->planning->summary($target);
            $outputs = $summary['outputs'];
            abort_if($outputs->whereNull('validated_at')->isNotEmpty() || ($outputs->isEmpty()
                && max($data['quality_rating'], $data['efficiency_rating'], $data['timeliness_rating']) > 0),
                422, 'Validate supporting output before recording a positive rating.');
            // Check the current evidence on the server, even if a client omits the draft controls.
            $draft = null;
            if (PcrSuggestions::enabled() && $outputs->isNotEmpty() && !$target->evaluations()->exists()) {
                (new \Illuminate\Database\Eloquent\Collection($outputs->all()))->loadMissing('analysis');
                $target->setRelation('plan', $plan);
                $hints = app(PcrSuggestions::class)->reviews(collect([compact('target', 'summary')]), enqueue: false);
                $draft = $hints[$target->id] ?? null;
                if (($draft['status'] ?? null) === 'ready' && !$r->boolean('verified_ratings')) {
                    throw ValidationException::withMessages(['verified_ratings' => 'Check the AI scores and remarks against the MOV before saving.']);
                }
            }
            $campus = $report instanceof Opcr && $report->internalReviewOnly();
            $decisions = app(PcrDecisions::class);
            if ($campus) {
                abort_if($approve, 403);
                abort_unless((!$plan->isPlannerAssigned() || $plan->agreed_at)
                    && $report->prepared_by !== $r->user()->id && $report->status !== 'returned'
                    && $decisions->validatedMov($summary), 422, 'Complete acceptance and validate the supporting MOV before rating this campus target.');
            } elseif ($approve) {
                abort_unless($plan->isPlannerAssigned() && $plan->agreed_at && $report->status !== 'returned'
                    && $report->prepared_by !== $r->user()->id && $outputs->isNotEmpty()
                    && $outputs->every(fn ($out) => $out->validated_by && filled($out->evidence['name'] ?? null)),
                    422, 'Accept the targets and validate the submitted MOV before approving this target.');
                $line = collect([['target' => $target, 'summary' => $summary]]);
                $issues = app(\App\Services\ReportEvidence::class)->issues($report, $line);
                if ($issues) throw ValidationException::withMessages(['mov' => $issues]);
            }
            if ($summary['validated'] !== null && $summary['validated'] <= 0) {
                $data['quality_rating'] = $data['efficiency_rating'] = $data['timeliness_rating'] = 0;
            }
            $average = Evaluation::computeAverage($data['quality_rating'], $data['efficiency_rating'], $data['timeliness_rating']);
            $score = Evaluation::updateOrCreate(['performance_target_id' => $target->id, 'employee_id' => $employeeId],
                [...$data, 'rated_by' => $r->user()->id, 'rating' => $average,
                    'computed_rating' => Evaluation::computeRating($average, $target->weight),
                    'adjectival_rating' => Evaluation::adjectivalRating($average)]);
            $event = ['target_id' => $target->id, 'ratings' => $data];
            if (($draft['status'] ?? null) === 'ready') {
                $event['ai_draft_verified'] = true;
            }
            if ($campus || $approve) $event['fingerprint'] = $decisions->fingerprint($target, $score->fresh(), $summary);
            $action = $campus ? PcrDecisions::REVIEWED : ($approve ? PcrDecisions::APPROVED : PcrDecisions::RATED);
            $this->planning->event($plan, $r->user(), $action, $event);
            if ($campus && $decisions->finalizeCampus($report)) return 'OPCR finalized. All targets have validated MOV and reviewer ratings.';
            User::find($employeeId)?->notify(new PlanningNotification($plan, $action.' for '.$target->target.'.'));

            return $campus ? 'Campus target reviewed and rated. The OPCR will finalize automatically when all targets are ready.' : null;
        });

        return back()->with('status', $message ?? ($approve ? 'Target approved and rated for the final PCR.' : 'Reviewer rating recorded separately from commitment approval.'));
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
        abort_if($draft->document->workspace_office_id, 403, 'Assign shared targets from the campus OPCR workspace.');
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
        $data = ['plan' => $plan, 'lines' => $this->planning->lines($plan)];
        if ($format === 'pdf') {
            return Pdf::loadView('planning.export', $data)->setPaper('a4', 'landscape')->download('commitments-'.$plan->id.'.pdf');
        }
        abort_unless($format === 'excel', 404);

        return response()->streamDownload(fn () => print (view('planning.export', $data)->render()), 'commitments-'.$plan->id.'.xls', ['Content-Type' => 'application/vnd.ms-excel; charset=UTF-8']);
    }
}
