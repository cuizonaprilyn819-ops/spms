<section class="planning-card"><h2>Review before confirming</h2>
<p class="spms-alert" data-tone="info">This is a private planning draft. Confirmation adds a target to the OPCR draft; commitment approval remains a separate step.</p>
<h3 class="mt-4 font-semibold">{{ $preview['target'] }}</h3><p>{{ $preview['success_indicator'] }}</p>
<dl class="spms-scope-summary">
<div><dt>Coverage</dt><dd>{{ ucfirst($preview['scope_metadata']['coverage']) }}</dd></div>
<div><dt>Quantity entered</dt><dd>{{ $preview['scope_metadata']['entered_quantity'] }} {{ $preview['unit'] }} · {{ $preview['scope_metadata']['quantity_basis']==='total' ? 'combined total' : str_replace('_',' ',$preview['scope_metadata']['quantity_basis']) }}</dd></div>
<div><dt>Calculated commitment</dt><dd class="text-xl font-semibold">{{ $preview['quantity'] }} {{ $preview['unit'] }}</dd></div>
<div><dt>Responsible departments</dt><dd>{{ $offices->whereIn('id',$preview['scope_metadata']['recipient_ids'])->pluck('name')->join('; ') }}</dd></div>
<div><dt>Participating campuses</dt><dd>{{ $campuses->whereIn('id',$preview['scope_metadata']['campus_ids'])->pluck('name')->join('; ') ?: 'Existing campus workflow' }}</dd></div>
<div><dt>Matching duties</dt><dd>{{ $preview['scope_metadata']['matching_reason'] }}</dd></div>
<div><dt>Standards / deadline</dt><dd>{{ $preview['standards'] }} · {{ $preview['deadline'] }}</dd></div>
<div><dt>Source</dt><dd>{{ $preview['source_evidence'] }}</dd></div></dl>
@if($draft->ai_advice)<div class="spms-alert" data-tone="primary"><strong>AI advice — human review required</strong><p class="whitespace-pre-line">{{ $draft->ai_advice }}</p></div>@endif
@if(!$draft->performance_target_id)
<form class="planning-form" method="post" action="{{ route('planning.scope-suggest',$draft) }}">@csrf<button class="is-secondary">Ask AI to review relevance</button></form>
<form class="planning-form" method="post" action="{{ route('planning.scope-confirm',$draft) }}">@csrf<label class="spms-choice"><input name="confirmed" value="1" type="checkbox" required> I confirm the recipients, quantity meaning, standards and source.</label><button>{{ $document ? 'Add to OPCR draft' : 'Confirm OPCR target draft' }}</button></form>
@else<p class="spms-alert" data-tone="success">Confirmed as target #{{ $draft->performance_target_id }}.</p>@endif
</section>
