<x-app-layout>
@php
    $generationType = $plan->generationTypeFor(auth()->user());
    $officeUpcr = $plan->level === 'dpcr' && $generationType === 'upcr';
    $planLabel = $officeUpcr ? 'UPCR' : $plan->level_label;
@endphp
<x-slot name="header"><div class="flex flex-wrap items-center justify-between gap-3"><div><h1 class="text-2xl font-bold">{{ $planLabel }} · {{ $plan->office->name }}</h1><p class="text-sm text-gray-600">@if($plan->employee){{ $plan->employee->name }} · @endif{{ $plan->cycle->label }} · Revision {{ $plan->revision }}</p></div><a class="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" href="{{ route('planning.index') }}">All plans</a></div></x-slot>
<div class="planning-page mx-auto max-w-7xl space-y-6 p-6">
@include('planning.messages')
@if($needsAssignmentPublication ?? false)<p class="spms-alert" data-tone="info">The Planning Officer needs to activate approval for these older assignments once, using Approve existing assigned commitments on the uploaded document. You do not need to submit another commitment review. After activation, accept your targets and upload your accomplishment with MOV.</p>@endif
@php
    $campusReview = $plan->level === 'opcr' && $plan->report->internalReviewOnly();
    $canReviewOffice = !auth()->user()->hasRole('Campus Director') || app(\App\Services\TargetHierarchy::class)->isParentOfficeHead(auth()->user(), $plan->office);
    $canRateTargets = ($plan->isPlannerAssigned() ? $plan->isAssignedReviewer(auth()->user()) : auth()->id() === $plan->reviewer_id)
        && $plan->state === 'approved' && $plan->cycle->isOpen() && !$plan->report->isFinished()
        && $canReviewOffice && (!auth()->user()->hasRole('Campus Director') || \App\Models\User::officeHeads()->whereKey($plan->employee_id ?: $plan->office->head_id)->exists());
    $canApproveCommitment = auth()->id() === $plan->reviewer_id && $plan->state === 'submitted' && $canReviewOffice;
@endphp
<x-plan-lineage :plan="$plan" />
@if ($plan->level === 'opcr')<x-campus-pcr-overview :report="$plan->report" />@endif
@if($plan->state !== 'approved')<x-pcr-compliance :report="$plan->report" :type="$plan->level" />@endif
<div class="flex flex-wrap items-center justify-between gap-3"><nav class="spms-plan-path" aria-label="Target reporting levels">@foreach($plan->cycle->planningLevels() as $level=>$levelLabel)<span @if(($officeUpcr ? 'upcr' : ($plan->level_label==='University OPCR' ? 'university' : $plan->level))===$level) aria-current="step" @endif>{{ $levelLabel }}</span>@unless($loop->last)<span aria-hidden="true">→</span>@endunless @endforeach</nav><x-planning-status :state="$campusReview && $plan->state === 'approved' ? ($plan->report->isFinished() ? 'finalized' : 'confirmed') : $plan->state" /></div>
<nav class="spms-section-nav" aria-label="Plan sections"><a href="#responsibility" aria-current="location">Commitments</a><a href="#plan-targets">Targets</a>@if($plan->state==='approved')<a href="#performance-review">Final review</a>@endif<a href="#planning-history">History</a></nav>
<section id="responsibility" class="planning-card"><div class="flex flex-wrap justify-between gap-3"><div><h2>Commitments and responsibility</h2><p class="text-sm text-slate-600">Reviewer: {{ $plan->reviewer->name }}. {{ $campusReview ? 'Internal review and ratings only. No external approval is required.' : 'Planning approval is separate from final performance review.' }}</p>
@if($plan->parent)<a href="{{ route('planning.show',$plan->parent) }}" class="text-blue-700 underline">Parent: {{ strtoupper($plan->parent->level) }} #{{ $plan->parent_id }}</a>
@endif
@if($plan->head_exception_reason)<p>Head’s reporting path: {{ $plan->head_exception_reason }}</p>
@endif</div><div class="space-x-3">@if($campusReview && $generationType === 'opcr')
<a class="text-blue-700 underline" href="{{ route('reports.pdf',['type'=>'opcr','plan'=>$plan->id,'mode'=>$plan->report->isFinished() ? 'final' : 'draft']) }}">OPCR PDF</a>
<a class="text-blue-700 underline" href="{{ route('reports.excel',['type'=>'opcr','plan'=>$plan->id,'mode'=>$plan->report->isFinished() ? 'final' : 'draft']) }}">OPCR Excel</a>
@elseif(!$campusReview)
<a class="text-blue-700 underline" href="{{ route('planning.export',[$plan,'pdf']) }}">PDF</a><a class="text-blue-700 underline" href="{{ route('planning.export',[$plan,'excel']) }}">Excel</a>
@endif</div></div>
@if($canManage && $plan->state==='draft' && !($needsAssignmentPublication ?? false))<form class="planning-form" method="post" action="{{ route('planning.transition',[$plan,'submit']) }}">
@csrf<button>Submit commitments for review</button></form>
@endif
@php($responsible = $plan->belongsToActiveRecipient(auth()->user()))
@if($plan->isPlannerAssigned() && $plan->state==='approved')
    <p class="spms-alert mt-3" data-tone="info">
        {{ $campusReview ? 'Assigned' : 'Approved at assignment' }} by the {{ $plan->approval_method === 'campus_director_assignment' ? 'Campus Director' : 'Planning Officer' }}.
        @if($responsible && $plan->cycle->isOpen() && !$plan->report->isFinished())
            @if(!$plan->agreed_at)
                Accept your targets before recording accomplishments. No additional commitment review is needed.
            @elseif(\App\Services\ReportCorrection::wordingOnly($plan->report))
                <a href="#report-correction" class="font-semibold underline">Correct the wording</a> without replacing your MOV.
            @elseif(in_array($plan->report->status, ['draft', 'returned'], true))
                Open <a href="{{ route('my-targets.index', ['period' => $plan->evaluation_cycle_id]) }}" class="font-semibold underline">My Assigned Targets</a> and choose Upload MOV beside your own target.
            @endif
        @endif
    </p>
@endif
@if($plan->isPlannerAssigned() && !$responsible && $plan->responsibleUserId() === auth()->id())
    <p class="spms-alert mt-3" data-tone="info">Switch to {{ $plan->office->name }} in your account menu to work on this assignment.</p>
@endif
@if(!($needsAssignmentPublication ?? false) && $plan->cycle->isOpen() && ($plan->isPlannerAssigned() ? ($plan->canAcceptAssignment(auth()->user()) && !$plan->agreed_at && !$plan->report->isFinished()) : ($plan->employee_id===auth()->id() && in_array($plan->state,['draft','submitted']))))<form id="accept-targets" class="planning-form scroll-mt-32" method="post" action="{{ route('planning.transition',[$plan,'agree']) }}">
@if($plan->isPlannerAssigned())<p>Review all targets in this {{ $planLabel }} before accepting. Your agreement covers the whole plan.</p>
<ul class="list-disc pl-5">@foreach($lines as $assignment)<li>{{ $assignment['target']->target }} · {{ $assignment['target']->quantity }} {{ $assignment['target']->unit }}</li>@endforeach</ul>@endif
@csrf<label><input type="checkbox" name="confirmed" value="1" required> I reviewed and agree with my assigned targets.</label><button>{{ $plan->isPlannerAssigned() ? 'Accept assigned targets' : 'Record my agreement' }}</button></form>
@endif
@if($plan->state==='endorsed')
<p class="spms-alert mt-4 rounded bg-blue-50 p-3" data-tone="info">Reviewed and awaiting parent approval. This revision is not yet confirmed; previous approved shares remain reserved.</p>
@if(auth()->id()===$plan->reviewer_id && $canReviewOffice)
<form class="planning-form" method="post" action="{{ route('planning.transition',[$plan,'return']) }}">@csrf<label>Correction needed<textarea name="reason" required></textarea></label><button class="is-secondary">Return the reviewed draft</button></form>
@endif
@endif
@if($plan->agreed_at)<p class="mt-3">Targets accepted {{ $plan->agreed_at->format('M d, Y H:i') }}.</p>
@endif
@if($plan->state==='approved' && ($responsible || $canManage || $canRateTargets) && $generationType)
    <div class="mt-4 rounded-xl border border-blue-100 bg-blue-50 p-4">
        <div class="flex flex-wrap gap-2">
            <a class="spms-button spms-button-primary" href="{{ route('reports.show', ['type'=>$generationType,'plan'=>$plan->id,'mode'=>'draft']) }}">Generate {{ strtoupper($generationType) }} draft</a>
            <a class="spms-button spms-button-secondary" href="{{ route('reports.show', ['type'=>$generationType,'plan'=>$plan->id,'mode'=>'final']) }}">Final {{ strtoupper($generationType) }}</a>
            @if($plan->report->isFinished() && $generationType === $plan->level)
                <a class="spms-button spms-button-secondary" href="{{ route('reports.finished', [$plan->level,$plan->report_id]) }}">Open finished {{ strtoupper($plan->level) }}</a>
            @endif
        </div>
        <p class="mt-2 text-sm">Draft includes all assigned targets immediately. {{ $campusReview ? 'Final includes targets with validated MOV and reviewer ratings.' : 'Final includes only approved, rated work.' }} Download either as PDF, Word or Excel.</p>
    </div>
@endif
@if($canApproveCommitment)<form class="planning-form" method="post" enctype="multipart/form-data" action="{{ route('planning.transition',[$plan,'approve']) }}">
@csrf
@if($plan->level==='opcr' && !$campusReview)<h3>External review and approval</h3><label>PMT reviewer<input name="pmt_reviewer" required></label><label>University approver<input name="university_approver" required></label><label>Approval date<input type="date" name="approved_on" required max="{{ today()->toDateString() }}"></label><label>Approval evidence (PDF or image)<input type="file" name="evidence" accept=".pdf,.jpg,.jpeg,.png" required></label>
@endif<button>{{ $campusReview ? 'Complete internal review' : 'Approve commitments' }}</button></form>
<form class="planning-form" method="post" action="{{ route('planning.transition',[$plan,'return']) }}">
@csrf<label>Correction needed<textarea name="reason" required></textarea></label><button class="is-secondary">Return to preparer</button></form>
@endif
@if($plan->state === 'approved' && $plan->cycle->isOpen() && $plan->report->status === 'draft')
    @include('planning.amendment')
@endif
</section>
@if($plan->parent && $canManage && $plan->state==='draft')<section class="planning-card"><h2>Get relevant targets</h2><p>Drafts do not reserve quantities. Approval checks the remaining allocation again.</p><form method="post" action="{{ route('planning.suggest',$plan) }}" class="planning-form">
@csrf<button>Suggest relevance from verified duties</button></form>
@forelse($sources as $source)
@php($t=$source['target'])<div class="my-4 rounded border p-4"><h3>#{{ $t->id }} · {{ $t->target }}</h3><p>{{ $indicators[$t->id] ?? $t->success_indicator }}</p><p>{{ $t->quantity }} {{ $t->unit }} · {{ $t->standards }}</p><p>Unallocated: {{ $source['summary']['unallocated'] ?? 'Not a divisible count' }}</p>
@if($source['eligible'])<form class="planning-form" method="post" action="{{ route('planning.target',$plan) }}">
@csrf<input type="hidden" name="parent_target_id" value="{{ $t->id }}"><label>Local target title (optional)<input name="local_target" maxlength="255" placeholder="Use wording appropriate to your office"></label><label>Your committed quantity<input type="number" name="quantity" min="0.01" step="0.01" value="{{ $t->measurement==='count' ? ($t->scope_metadata['allocation_quantities'][$plan->office_id] ?? '') : $t->quantity }}" required></label>
@foreach($source['suggestion']['drivers'] as $id=>$driver)
@if($driver['office_id']===$plan->office_id && ($driver['employee_id'] ?? null)===$plan->employee_id)<p>Suggested share: {{ $source['suggestion']['shares'][$id] ?? 'Manual entry needed' }} · {{ $driver['name'] }}: {{ $driver['value'] }} · Source: {{ $driver['source'] }}</p>
@endif
@endforeach
<label>Rating weight (%)<input name="weight" type="number" min="0" max="100" step="0.01" value="0" required></label>
@if($t->measurement==='shared')<label><input type="checkbox" name="contributes_only" value="1"> Contributor only; another office owns the output</label>
@endif<label>Allocation explanation / override reason<textarea name="override_reason" required></textarea></label><button>Add linked target to draft</button></form>
@else<p class="mt-2 text-amber-800">Not available: the parent head must confirm its relevance to your office or duties.</p>
@endif</div>
@empty<p>No parent targets are available yet.</p>
@endforelse</section>
@endif
@if($canManage && $plan->state==='draft' && !$plan->parent_id)<details class="planning-card"><summary>Add an OPCR target</summary>@hasanyrole('Administrator|Planning Officer')
<p class="mt-3"><a class="spms-button spms-button-primary inline-flex" href="{{ route('planning.index') }}#target-entry">Prepare a target</a></p>
@else
<p class="mt-3"><a class="spms-button spms-button-primary inline-flex" href="{{ route('planning.scope-create',$plan) }}">Set target and responsibility</a></p>
@endhasanyrole
<p class="mt-2 text-sm text-slate-600">Confirm coverage, departments, and whether the quantity is combined or per department.</p>@foreach($scopeDrafts as $scopeDraft)<p class="mt-3"><a class="text-blue-700 underline" href="{{ route('planning.scope-show',$scopeDraft) }}">Resume private draft: {{ $scopeDraft->payload['target'] }}</a></p>@endforeach
</details>
@endif
<div id="plan-targets" class="pt-1"><h2 class="text-lg font-semibold">Targets and supporting work</h2><p class="mt-1 text-sm text-slate-500">Review each commitment, its allocation, and the evidence recorded against it.</p></div>
@forelse($lines as $lineRow)
@php($t=$lineRow['target'])
@php($s=$lineRow['summary'])<section id="target-{{ $t->id }}" class="planning-card scroll-mt-32"><h2>#{{ $t->id }} · {{ $t->target }}</h2>
<x-target-deadline-badge source="performance" :target-id="$t->id" />
<p>{{ $t->success_indicator }}</p><p class="mt-2 text-sm text-gray-600">Root OPCR target #{{ $t->root_target_id }}
@if($t->parent_target_id) · Parent target #{{ $t->parent_target_id }} · Source revision {{ $t->source_revision }}
@endif</p>
@if($t->needs_reconciliation)<p class="spms-alert mt-3 rounded bg-amber-50 p-3 text-amber-900" data-tone="warning">The parent changed. Open an amendment and reconcile this line against the new source before approval or reporting.</p>
@endif
<div class="spms-plan-metrics my-4 grid gap-px sm:grid-cols-4">
@foreach(['Committed'=>$t->quantity.' '.$t->unit,'Reported'=>$s['reported'] ?? 'Unavailable','Validated'=>$s['validated'] ?? 'Unavailable','Unallocated'=>$s['unallocated'] ?? 'Not applicable'] as $label=>$value)<div data-metric="{{ strtolower($label) }}" class="rounded bg-gray-50 p-3"><p class="text-sm text-gray-600">{{ $label }}</p><p class="text-xl font-semibold">{{ $value }}</p></div>
@endforeach</div><p>Quality / timeliness: {{ $t->standards }} · Deadline {{ $t->deadline->format('M d, Y') }} · Rating weight {{ $t->weight }}%</p><p>Source: {{ $t->source_evidence }}</p>@if($t->scope_metadata)<p class="spms-alert mt-3" data-tone="primary">Coverage: {{ ucfirst($t->scope_metadata['coverage']) }} · Quantity basis: {{ $t->scope_metadata['quantity_basis']==='total' ? 'Combined total' : 'Per department' }} · Entered: {{ $t->scope_metadata['entered_quantity'] }} {{ $t->unit }}<br>{{ $t->scope_metadata['matching_reason'] }}</p>@endif
@if($t->measurement==='count')<x-semantic-progress :value="$s['validated'] ?? 0" :max="$t->quantity" label="Validated accomplishment" tone="success" />@endif
@if($s['extra']>0)<p class="mt-2 text-amber-800">Additional output: {{ $s['extra'] }}. Original commitment unchanged; validate the supporting work separately.</p>
@endif
@if($delegationEmployees !== null && $plan->canDelegate(auth()->user(), $t) && !in_array($t->id, $delegatedIds, true) && $s['outputs']->isEmpty())
    @include('planning.delegate')
@endif
@if($canManage && $plan->state==='draft')<details class="mt-4"><summary>Edit / reconcile draft target</summary><form class="planning-form" method="post" action="{{ route('planning.target-update',$t) }}">
@csrf
@if(!$plan->parent_id)
@include('planning.target-fields',['line'=>$t,'scopePayload'=>$t->scope_metadata ? ['quantity'=>$t->scope_metadata['entered_quantity']] : []])
@if($t->scope_metadata)@include('planning.scope-fields',['scope'=>$t->scope_metadata])@endif
@else
<label>Local target wording<input name="local_target" maxlength="255" value="{{ $t->target }}"></label>
<label>Current parent target<select name="source_target_id">
@foreach($sources->where('eligible',true) as $src)<option value="{{ $src['target']->id }}"
@selected($t->parent_target_id===$src['target']->id)>#{{ $src['target']->id }} {{ $src['target']->target }}</option>
@endforeach</select></label><label>Quantity<input name="quantity" type="number" min="0.01" step="0.01" value="{{ $t->quantity }}" required></label><label>Rating weight (%)<input name="weight" type="number" min="0" max="100" step="0.01" value="{{ $t->weight }}" required></label><label>Reason<textarea name="override_reason" required></textarea></label>
@endif<button>Save draft changes</button></form></details>
@endif
@if($canManage && $plan->level!=='ipcr')<details class="mt-4"><summary>Confirm eligible offices or personnel</summary><form class="planning-form" method="post" action="{{ route('planning.eligibility',$t) }}">
@csrf
@include('planning.recipient')<label>Supporting mandate or duty<textarea name="reason" required></textarea></label><button>Confirm relevance</button></form>
@foreach($eligibilities->where('performance_target_id',$t->id) as $e)<p class="mt-2 text-sm">Office #{{ $e->office_id }}
@if($e->employee_id) · Person #{{ $e->employee_id }}
@endif — {{ $e->reason }}</p>
@endforeach</details>
@if($t->measurement==='count')<details class="mt-4"><summary>Optional: workload / capacity for calculated shares</summary><p>Use this only when workload-based suggestions are needed. Reviewed source allocations and manual quantities do not require these extra inputs.</p><form class="planning-form" method="post" action="{{ route('planning.driver',$t) }}">
@csrf
@include('planning.recipient')<label>Common driver name and unit<input name="name" placeholder="Expected applications (cases)" required></label><div class="grid gap-3 sm:grid-cols-2"><label>Recorded driver value<input name="value" type="number" min="0.01" step="0.01" required></label><label>Maximum output capacity (optional)<input name="capacity" type="number" min="0" step="0.01"></label></div><label>Data source and period<textarea name="source" required></textarea></label><label>Valid until<input name="valid_until" type="date" min="{{ today()->toDateString() }}" required></label><button>Confirm allocation input</button></form></details>
@endif
@endif
@if($plan->isPlannerAssigned() && $responsible && in_array($t->id, $delegatedIds, true))
<p class="mt-4 text-sm text-slate-600">This target is assigned to a lower level. Its reported work and validated MOV appear here automatically.</p>
<ul class="mt-2 space-y-1 text-sm">
    @foreach($delegatedLines[$t->id] as $child)
        <li>
            <a class="font-semibold underline" href="{{ route('planning.show', $child->plan) }}">{{ $child->plan->employee?->name ?? $child->plan->office->name }}</a>
            · {{ $child->quantity }} {{ $child->unit }} · {{ $child->plan->agreed_at ? 'Accepted' : 'Awaiting acceptance' }}
        </li>
    @endforeach
</ul>
@elseif($plan->state==='approved' && $plan->cycle->isOpen() && !$plan->report->isFinished() && !$t->contributes_only && !in_array($t->id, $delegatedIds, true)
    && !\App\Services\ReportCorrection::wordingOnly($plan->report)
    && ($plan->isPlannerAssigned() ? ($responsible && $plan->agreed_at && in_array($plan->report->status, ['draft','returned'])) : $plan->responsibleUserId()===auth()->id()))
<details id="mov-{{ $t->id }}" class="mt-4 scroll-mt-32" @if(request()->integer('upload') === $t->id) open @endif><summary>{{ $plan->isPlannerAssigned() ? 'Record accomplishment and upload MOV' : 'Record supporting output' }}</summary><p class="mt-2 font-semibold">{{ $t->target }} · {{ $t->quantity }} {{ $t->unit }}</p><p class="text-sm text-gray-600">Enter the actual quantity you accomplished, even if it exceeds the allocation. AI checks whether the MOV supports both the target and your full claim. Use distinct references and keep the same incremental or cumulative reporting method.</p><form class="planning-form" method="post" enctype="multipart/form-data" action="{{ route('planning.output',$t) }}">
@csrf
@if($plan->isPlannerAssigned())
<input type="hidden" name="submission_mode" value="cumulative"><p>Report your total accomplishment so far, including any extra outputs. Attach evidence covering that total.</p><label>Accomplishment details (optional)<textarea name="details"></textarea></label>
@else
<label>Reporting method<select name="submission_mode"><option value="incremental">New output only</option><option value="cumulative">Cumulative total for this assignment</option></select></label><label>Unique output / batch reference<input name="reference" required></label><label>Details<textarea name="details" required></textarea></label>
@endif
<label>Actual accomplished quantity<input name="quantity" type="number" step="0.01" min="0.01" value="{{ $t->measurement==='rate' ? 1 : '' }}" required></label>
@if($t->measurement==='rate')<div class="grid gap-3 sm:grid-cols-2"><label>Cases meeting the standard<input name="numerator" type="number" step="0.01" min="0" required></label><label>Total cases<input name="denominator" type="number" step="0.01" min="0.01" required></label></div>
@endif<label>Supporting evidence (up to 11 JPEG, PNG or WebP files, 10 MB each, 32 MB total)<input type="file" name="evidence[]" multiple required accept="{{ \App\Support\MovUpload::IMAGE_ACCEPT }}"></label><button>Submit reported output</button></form></details>
@endif
@if($canManage && $t->measurement==='shared')<details class="mt-4"><summary>Record a contribution without counting another output</summary><form class="planning-form" method="post" action="{{ route('planning.contribution', $s['outputs']->first()?->id ?? 0) }}">
@csrf<input type="hidden" name="performance_target_id" value="{{ $t->id }}"><label>Contribution details<textarea name="details" required></textarea></label><p>Use the accountable owner’s output record. If none is listed below, its owner must report it first.</p><button
@disabled($s['outputs']->isEmpty())>Record contribution</button></form></details>
@endif
@foreach($s['outputs'] as $out)<div class="mt-3 border-t pt-3"><p><strong>{{ $out->reference }}</strong> · {{ $out->validated_at ? 'Validated' : 'Reported, pending validation' }} · {{ $out->details }}</p><a class="text-blue-700 underline" href="{{ route('planning.output-download',$out) }}">Supporting evidence</a>
<x-evidence-analysis :evidence="$out" :actions="!\App\Services\ReportCorrection::wordingOnly($plan->report)" />
@foreach($out->evidence['attachments'] ?? [] as $index=>$file)
<a class="ml-3 text-blue-700 underline" href="{{ route('planning.output-download',$out) }}?attachment={{ $index }}">{{ $file['name'] }}</a>
@endforeach
@if($out->submitted_by===auth()->id() && !$plan->report->isFinished() && $plan->cycle->isOpen()
    && !\App\Services\ReportCorrection::wordingOnly($plan->report)
    && (!$plan->isPlannerAssigned() || ($responsible && $out->target->plan->is($plan) && in_array($plan->report->status,['draft','returned']))))
@if($plan->isPlannerAssigned() && $plan->report->status==='draft' && !$out->validated_at && $out->target->measurement==='count' && $out->submission_mode==='cumulative')
<details class="mt-3"><summary>Correct my reported quantity</summary><form class="planning-form" method="post" action="{{ route('planning.output-claim',$out) }}">@csrf @method('PATCH')<label>Correct actual total<input name="quantity" type="number" min="0.01" step="0.01" value="{{ $out->quantity }}" required></label><button>Correct claim and recheck MOV</button></form></details>
@endif
<details class="mt-3"><summary>Add supporting file without changing quantity</summary><form class="planning-form" method="post" enctype="multipart/form-data" action="{{ route('planning.output-evidence',$out) }}">@csrf<label>Additional evidence (JPEG, PNG, or WebP)<input type="file" name="evidence" accept="{{ \App\Support\MovUpload::IMAGE_ACCEPT }}" required></label><button>Add supporting file</button></form></details>
@endif

@if(($out->target->plan->isPlannerAssigned() ? $out->target->plan->isAssignedReviewer(auth()->user()) : $out->target->plan->reviewer_id===auth()->id()) && !$out->validated_at && $plan->cycle->isOpen() && !$out->target->plan->report->isFinished())<form class="planning-form" method="post" action="{{ route('planning.output-validate',$out) }}">
@csrf<button>Validate this output</button></form>
@endif</div>
@endforeach
@if($canRateTargets && ($plan->openAmendment()?->data['target_id'] ?? null) === $t->id)
    <a class="mt-4 block font-semibold underline" href="#amendment">Review the requested amendment before rating this target</a>
@elseif($canRateTargets && $plan->report->status !== 'returned')
@php($hint = $reviewHints[$t->id] ?? [])
@php($score = $savedScores->get($t->id))
<details class="mt-4"><summary>Record reviewer ratings</summary>
@if($campusReview && ($plan->report->status === 'returned' || ($plan->isPlannerAssigned() && !$plan->agreed_at) || !app(\App\Services\PcrDecisions::class)->validatedMov($s)))
    <p>Waiting for the accepted commitments, validated MOV or a corrected submission.</p>
@else
@if($score)<p>Saved reviewer ratings. @unless($campusReview)Saving a change requires a new approval.@endunless</p>
@elseif($hint)<p>AI suggestions for review. Edit the scores before confirming.</p><p>{{ $hint['reason'] }}</p>
@elseif($s['outputs']->isNotEmpty() && !$s['outputs']->whereNull('validated_at')->count())<p>Scores without AI suggestions can be entered manually. Reopen this plan to check for new suggestions.</p>@endif
<form class="planning-form" method="post" action="{{ route('planning.rate',$t) }}">
@csrf<div class="grid gap-3 sm:grid-cols-3">
@foreach(['quality_rating'=>'Quality','efficiency_rating'=>'Efficiency','timeliness_rating'=>'Timeliness'] as $field=>$label)<label>{{ $label }} (0–5)<input name="{{ $field }}" type="number" min="0" max="5" step="0.01" value="{{ $score ? $score->$field : ($hint[$field[0]] ?? '') }}" required></label>
@endforeach</div>
<label>Rating remarks<textarea name="remarks">{{ $score?->remarks }}</textarea></label>
<button>{{ $campusReview ? 'Save review and ratings' : 'Save reviewer ratings' }}</button>
@if($campusReview)
    <p class="mt-2 text-sm">Save ratings after validating MOV. The last completed review finalizes this OPCR automatically.</p>
@elseif($plan->isPlannerAssigned() && $plan->agreed_at && $plan->report->status !== 'returned' && $s['outputs']->isNotEmpty() && $s['outputs']->whereNull('validated_at')->isEmpty())
    <button name="approve_target" value="1">Approve and rate this target</button>
    <p class="mt-2 text-sm">Approval includes this target in the Final PCR. Other targets remain pending.</p>
@endif
</form>
@endif
</details>
@endif
</section>
@empty
<p class="rounded-lg border border-dashed border-slate-300 p-6 text-sm text-slate-500">This plan has no target lines yet. Add an OPCR target or get relevant targets from the parent plan when available.</p>
@endforelse
@if($plan->state==='approved')
<section id="performance-review" class="planning-card"><h2>Final performance review</h2>
@if($campusReview)
    <p>{{ $plan->report->isFinished() ? 'Campus OPCR complete. Open your final report in My Reports.' : 'Send the OPCR to your designated reviewer. Validated MOV and ratings for every target finalize the report automatically.' }}</p>
@else
<p>Submit the {{ $planLabel }} for review once the evidence is ready. The reviewer validates accomplishments and records ratings before final approval.</p>
@endif
<x-report-workflow :report="$plan->report" :type="$plan->level" :display-lines="$lines" /></section>
@endif
<section id="planning-history" class="planning-card"><h2>Planning history</h2>
@foreach($events as $event)<div class="border-b py-3"><p>{{ $event->created_at->format('M d, Y H:i') }} · {{ $event->actor_name }} · {{ $event->action }}</p>
@foreach(collect($event->data)->except(['evidence', 'fingerprint']) as $label=>$value)
    @if(is_scalar($value))<p class="whitespace-pre-line text-sm text-gray-600">{{ ucfirst(str_replace('_',' ',$label)) }}: {{ $value }}</p>
    @elseif(is_array($value))<p class="text-sm text-gray-600">{{ ucfirst(str_replace('_',' ',$label)) }}: {{ collect($value)->filter(fn($v)=>is_scalar($v))->map(fn($v,$k)=>ucfirst(str_replace('_',' ',$k)).': '.$v)->join('; ') }}</p>
    @endif
@endforeach
@if(!empty($event->data['evidence']))<a class="text-blue-700 underline" href="{{ route('planning.approval-download',[$plan,$event]) }}">External approval evidence</a>
@endif</div>
@endforeach {{ $events->links() }}</section>
</div></x-app-layout>
