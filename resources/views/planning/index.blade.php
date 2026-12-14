<x-app-layout>
<x-slot name="header"><h1 class="text-2xl font-bold">Commitment Planning</h1><p class="mt-1 text-sm text-gray-600">Agree on relevant targets, share responsibility, and follow their progress.</p></x-slot>
<div class="planning-page mx-auto max-w-7xl space-y-6 p-6">
@include('planning.messages')
<x-generate-ipcr />
@php
    $user = auth()->user();
    $managesPlanning = $user->hasAnyRole(['Administrator', 'Planning Officer']);
    $planLevels = $managesPlanning ? collect(['opcr', 'dpcr', 'upcr', 'ipcr']) : collect([$user->organizationalReportType(), 'ipcr'])->filter();
    $creationCycles = $openPlanningCycles->reject(fn ($cycle) => $cycle->pcr_creation_closes_at?->isPast());
    $canCreate = ! $faculty && $creationCycles->isNotEmpty() && $planOffices->isNotEmpty();
    $canPropose = $openPlanningCycles->isNotEmpty() && $user->office?->is_active && $user->office->hierarchy_verified_at;
    $plansToReview = $plans->filter(fn ($plan) => $plan->state === 'submitted' && $plan->commitmentSigner() === $user->id && $plan->cycle->isOpen());
    $hasReviews = $plansToReview->isNotEmpty() || $reviewProposals->isNotEmpty();
    $activationCycles = $managesPlanning ? $cycles->where('planning_enabled', false)->where('status', 'open') : collect();
    $hasSetup = $dutiesPeople->isNotEmpty() || $setupOffices->isNotEmpty() || $activationCycles->isNotEmpty() || $user->hasRole('Administrator');
@endphp
<nav class="spms-section-nav" aria-label="Planning sections">
    @if($assignedOfficeTargets->total())
        <a href="#assigned-targets" aria-current="location">My Targets</a>
    @endif
    <a href="#plans" @if(!$assignedOfficeTargets->total()) aria-current="location" @endif>My commitments</a>
    @if($managesPlanning)<a href="#target-entry">Prepare targets</a>@endif
    @if($canCreate)<a href="#new-plan">{{ $managesPlanning ? 'Create OPCR or other plan' : 'Create a plan' }}</a>@endif
    @if($canPropose)<a href="#proposals">Propose a target</a>@endif
    @if($hasReviews)<a href="#reviews">Targets to review</a>@endif
    @if($myProposals->isNotEmpty())<a href="#my-proposals">My proposals</a>@endif
    @if($hasSetup)<a href="#office-setup">Duties &amp; office setup</a>@endif
</nav>
@if($canCreate || $canPropose)
    <section class="planning-card space-y-3" aria-label="Planning directions">
        @foreach($openPlanningCycles->groupBy(fn ($cycle) => implode(' → ', $cycle->planningLevels())) as $path => $periods)
            @php($levels = $periods->first()->planningLevels())
            <div>
                @if($openPlanningCycles->count() > 1)
                    <p class="mb-2 text-sm font-semibold">{{ $periods->pluck('label')->join(', ') }}</p>
                @endif
                <div class="grid gap-3 {{ $canPropose ? 'md:grid-cols-2' : '' }}">
                    <div>
                        <h2>{{ $canCreate && $planLevels->contains('opcr') ? 'Start with '.head($levels) : 'How targets reach your IPCR' }}</h2>
                        <p class="text-sm text-slate-600">{{ $path }}</p>
                        <p class="mt-1 text-sm">Each office passes its share of the target to the responsible teams and employees.</p>
                    </div>
                    @if($canPropose)
                        <div>
                            <h2>Start with an individual proposal</h2>
                            <p class="text-sm text-slate-600">{{ implode(' → ', array_reverse($levels)) }}</p>
                            <p class="mt-1 text-sm">You can propose a target even before parent plans exist. Each responsible head reviews it in turn.</p>
                        </div>
                    @endif
                </div>
            </div>
        @endforeach
    </section>
@endif
@if($managesPlanning)
    @include('planning.target-entry')
@endif
@if($assignedOfficeTargets->total())
<section id="assigned-targets" class="planning-card">
    <h2>Separate office assignments</h2>
    <p class="text-sm text-slate-500">Open an assigned target to view its details, submit evidence, or check progress.</p>
    <x-assigned-office-target-list :office-targets="$assignedOfficeTargets" show-period />
</section>
@endif
<section id="plans" class="planning-card"><div class="mb-4 flex flex-wrap items-center justify-between gap-3"><div><h2 class="!mb-1">My commitments</h2><p class="text-sm text-slate-500">Open a plan to review its targets, allocation, and supporting work.</p></div><span class="text-xs text-slate-500">{{ $plans->count() }} {{ Str::plural('plan', $plans->count()) }} on this page</span></div><div class="overflow-x-auto"><table data-workspace-table class="planning-table planning-plan-list"><thead><tr><th>Plan</th><th>Office / person</th><th>Period</th><th>Commitments</th><th>Revision</th></tr></thead><tbody>
@forelse($plans as $p)<tr><td data-label="Plan"><a class="font-semibold text-blue-800 underline decoration-blue-200 underline-offset-4 hover:decoration-blue-700" href="{{ route('planning.show',$p) }}">{{ strtoupper($p->level) }} #{{ $p->id }}</a></td><td data-label="Office / person"><span class="font-medium">{{ $p->office->name }}</span>@if($p->employee)<span class="block text-xs text-slate-500">{{ $p->employee->name }}</span>@endif</td><td data-label="Period">{{ $p->cycle->label }}</td><td data-label="Commitments"><x-planning-status :state="$p->state" /></td><td data-label="Revision">{{ $p->revision }}</td></tr>
@empty<tr><td colspan="5" class="!py-8"><p class="font-medium">No plans are available to you yet.</p></td></tr>
@endforelse
</tbody></table></div></section>
@if($canCreate)
<details id="new-plan" class="planning-card"><summary>{{ $managesPlanning ? 'Create OPCR or other commitment plan' : 'Create a commitment plan' }}</summary><p class="mt-2 text-sm text-slate-500">Select the immediate parent for a plan below the OPCR root.</p><form class="planning-form" method="post" action="{{ route('planning.store') }}">
@csrf
<div class="grid gap-3 sm:grid-cols-3"><label>Period<select name="evaluation_cycle_id" required>
@foreach($creationCycles as $c)<option value="{{ $c->id }}">{{ $c->label }} · {{ $c->usesUniversityOpcr() ? 'University-based' : 'Campus-based' }}</option>
@endforeach</select></label>
@if($planLevels->count() === 1)
    <input type="hidden" name="level" value="{{ $planLevels->first() }}">
@else
<label>Level<select name="level">
@foreach($planLevels as $l)<option value="{{ $l }}">{{ strtoupper($l) }}</option>
@endforeach</select></label>
@endif
@if($planOffices->count() === 1)
    <input type="hidden" name="office_id" value="{{ $planOffices->first()->id }}">
@else
<label>Responsible office<select name="office_id">
@foreach($planOffices as $o)<option value="{{ $o->id }}" @selected($o->id===auth()->user()->office_id)>{{ $o->name }} — {{ $o->planning_level ?: 'Not configured' }}</option>
@endforeach</select></label>
@endif
</div>
<label>Parent plan (blank only for the root OPCR)<select name="parent_id"><option value="">No parent</option>
@foreach($parentPlans as $p)<option value="{{ $p->id }}">#{{ $p->id }} {{ strtoupper($p->level) }} · {{ $p->office->name }} · {{ $p->state }}</option>
@endforeach</select></label>
@if($planLevels->count() === 1 && $people->count() === 1)
    <input type="hidden" name="employee_id" value="{{ $user->id }}">
@else
<label>Employee (IPCR only)<select name="employee_id"><option value="">Office commitment</option>
@foreach($people as $person)<option value="{{ $person->id }}" @selected($planLevels->first()==='ipcr' && $person->id===auth()->id())>{{ $person->name }} — {{ $person->office?->name }}</option>
@endforeach</select></label>
@endif
@if($managesPlanning || $dutiesPeople->isNotEmpty())
    <label>Head’s actual-level IPCR explanation, when applicable<textarea name="head_exception_reason"></textarea></label>
@endif
<button>Create draft</button></form></details>
@endif
@if($canPropose)
<details id="proposals" class="planning-card"><summary>Propose a target</summary><p class="mt-2 text-sm text-gray-600">Start from your planned IPCR work. Your unit head reviews it for UPCR, the department head reviews it for DPCR, and the campus head reviews it for Campus OPCR. You can propose before any plan exists. A campus-based period stops at Campus OPCR; university-based periods continue to the University OPCR. Approved commitments change through reviewed amendments.</p>
<form class="planning-form" method="post" action="{{ route('planning.proposal') }}">
@csrf<label>Period<select name="evaluation_cycle_id">
@foreach($openPlanningCycles as $c)<option value="{{ $c->id }}">{{ $c->label }}</option>
@endforeach</select></label>
<label>Existing OPCR target ID to amend (optional)<input name="amends_target_id" type="number" min="1"></label>
@include('planning.target-fields')<button>Send proposal</button></form></details>
@endif
@foreach(['reviews' => $reviewProposals, 'my-proposals' => $myProposals] as $sectionId => $proposals)
@if($proposals->isNotEmpty() || ($sectionId === 'reviews' && $plansToReview->isNotEmpty()))
<div id="{{ $sectionId }}" class="space-y-4">
<h2 class="text-lg font-semibold">{{ $sectionId === 'reviews' ? 'Targets to review' : 'My proposals' }}</h2>
@if($sectionId === 'reviews')
    @foreach($plansToReview as $plan)
        <p class="planning-card"><a class="font-semibold text-blue-800 underline" href="{{ route('planning.show', $plan) }}">{{ $plan->scorecard?->reviewed_at ? 'Approve' : 'Review' }} {{ $plan->level_label }} · {{ $plan->employee?->name ?? $plan->office->name }} · {{ $plan->cycle->label }}</a></p>
    @endforeach
@endif
@foreach($proposals as $proposal)<section class="planning-card"><h2>Proposal #{{ $proposal->id }} · {{ $proposal->proposal['target'] }}</h2><p><x-planning-status :state="$proposal->state" /> <span class="ml-2 text-sm text-slate-500">{{ $proposal->office->name }}</span></p><p class="mt-2 text-sm text-slate-600">Current review office: {{ $proposal->reviewOffice->name }} · {{ $proposal->cycle->label }}</p><p>{{ $proposal->review_notes }}</p>
<p class="mt-2 text-sm text-slate-600">Proposed by {{ $proposal->author->name }}</p>
<dl class="mt-3 grid gap-3 sm:grid-cols-3">
    <div><dt class="text-sm text-slate-600">Proposed quantity</dt><dd class="font-semibold">{{ $proposal->proposal['quantity'] }} {{ $proposal->proposal['unit'] }}</dd></div>
    <div><dt class="text-sm text-slate-600">Measurement</dt><dd>{{ $proposal->proposal['measurement'] }}</dd></div>
    <div><dt class="text-sm text-slate-600">Proposed deadline</dt><dd>{{ $proposal->proposal['deadline'] }}</dd></div>
</dl>
<div class="mt-3 space-y-2 text-sm"><p><strong>Success indicator:</strong> {{ $proposal->proposal['success_indicator'] }}</p><p><strong>Quality and timeliness standards:</strong> {{ $proposal->proposal['standards'] }}</p><p class="whitespace-pre-wrap"><strong>Source:</strong> {{ $proposal->proposal['source_evidence'] }}</p></div>
@if($sectionId === 'my-proposals' && $proposal->state === 'returned' && $proposal->cycle->isOpen() && $proposal->cycle->planning_enabled)<form class="planning-form" method="post" action="{{ route('planning.proposal-resubmit',$proposal) }}">
@csrf
@include('planning.target-fields',['prefill'=>$proposal->proposal])<button>Resubmit revised proposal</button></form>
@endif
@if($sectionId === 'reviews' && $proposal->state === 'pending' && $proposal->cycle->isOpen() && $proposal->cycle->planning_enabled)<form class="planning-form" method="post" action="{{ route('planning.proposal-review',$proposal) }}">
@csrf
@php($atProposalRoot = in_array($proposal->review_office_id,app(\App\Services\PlanningOrganization::class)->rootOfficeIds($proposal->cycle),true))
<label>Decision<select name="decision">@if(!$atProposalRoot)<option value="forward">Forward to next reporting level</option>@else<option value="materialize">Review for OPCR draft / amendment</option>@endif<option value="return">Return for revision</option><option value="reject">Reject</option></select></label>
@if($atProposalRoot)<label>OPCR plan, when adding to commitments<select name="root_plan_id"><option value="">Select if applicable</option>
@foreach($plans->where('level','opcr')->whereNull('parent_id')->where('office_id',$proposal->review_office_id)->where('evaluation_cycle_id',$proposal->evaluation_cycle_id) as $p)<option value="{{ $p->id }}">#{{ $p->id }} {{ $p->level_label }} · {{ $p->office->name }}</option>
@endforeach</select></label>@endif<label>Review notes<textarea name="review_notes" required></textarea></label><button>Record decision</button></form>
@endif</section>
@endforeach
</div>
@endif
@endforeach
@if($hasSetup)
<div id="office-setup" class="space-y-4 pt-3">
<h2 class="text-lg font-semibold">Duties and reporting relationships</h2>
@role('Administrator')
    <p><a class="spms-button spms-button-secondary inline-flex" href="{{ route('planning.campuses') }}">Campuses and planning access</a></p>
@endrole
@if($dutiesPeople->isNotEmpty())
<details class="planning-card"><summary>Personnel duties</summary>
@foreach($dutiesPeople as $person)
<form class="planning-form border-b pb-4" method="post" action="{{ route('planning.duties',$person) }}">
@csrf<label>{{ $person->name }} — {{ $person->office?->name }}<textarea name="planning_duties" required>{{ $person->planning_duties }}</textarea></label><button>Save verified duties</button></form>
@endforeach</details>
@endif
@if($setupOffices->isNotEmpty())
<details class="planning-card"><summary>Reporting structure</summary><p class="text-sm text-gray-600">Verify Office → Division → Unit. A head belongs to their office; a reviewer is a separate person. Existing plan structures are preserved.</p>
@foreach($setupOffices as $o)<details class="mt-4 border-t pt-3"><summary>{{ $o->name }}</summary><form class="planning-form" method="post" action="{{ route('planning.organization',$o) }}">
@csrf
<label>Level<select name="planning_level">
@foreach(['office','division','unit'] as $l)<option
@selected($o->planning_level===$l)>{{ $l }}</option>
@endforeach</select></label>
<label>Parent<select name="parent_office_id"><option value="">None (office level)</option>
@foreach($offices->where('id','!=',$o->id) as $parent)<option value="{{ $parent->id }}"
@selected($o->parent_office_id===$parent->id)>{{ $parent->name }}</option>
@endforeach</select></label>
<div class="grid gap-3 sm:grid-cols-2">
@foreach(['head_id'=>'Responsible head','planning_reviewer_id'=>'Commitment reviewer'] as $field=>$label)<label>{{ $label }}<select name="{{ $field }}" required><option value="">Select a person</option>
@foreach($people as $person)<option value="{{ $person->id }}"
@selected($o->$field===$person->id)>{{ $person->name }} — {{ $person->office?->name }}</option>
@endforeach</select></label>
@endforeach</div>
<label>Verified mandate<textarea name="mandate" required>{{ $o->mandate }}</textarea></label><label><input name="verified" type="checkbox" value="1" required> I verified these reporting relationships and duties.</label><button>Verify structure</button></form></details>
@endforeach</details>
@endif
@if($activationCycles->isNotEmpty())
<details class="planning-card"><summary>Enable planning for a new period</summary><p>Existing reports and assignments remain unchanged. Activation is permanent for the selected period.</p>
@foreach($activationCycles as $c)<form class="planning-form" method="post" action="{{ route('planning.activate',$c) }}">
@csrf<h3>{{ $c->label }}</h3><label>Readiness record: policy checked, reporting structure, reviewers and allocation inputs<textarea name="planning_readiness" required minlength="20"></textarea></label><label><input type="checkbox" name="confirmed" value="1" required> I verified readiness and will review missing data before allocations.</label><button>Enable for this period</button></form>
@endforeach</details>
@endif
</div>
@endif
</div></x-app-layout>
