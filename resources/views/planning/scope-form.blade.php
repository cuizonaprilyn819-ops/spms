<section class="planning-card"><h2>{{ $draft ? 'Revise this draft' : 'Describe the target' }}</h2>
@if(!$draft && !$document && !$proposal)
    <p class="mt-2 text-sm text-slate-600">For a target of 2 exchange students deployed abroad, choose the responsible departments and specify whether the goal is 2 in total or 2 per department.</p>
@endif
<form class="planning-form" method="post" action="{{ route('planning.scope-store',$plan) }}" data-guided-target>
@csrf
@if($unifiedReview ?? false)<input type="hidden" name="unified_review" value="1">@endif
@if($document)<input type="hidden" name="document_draft_id" value="{{ $document->id }}">@endif
@if($proposal)<input type="hidden" name="proposal_id" value="{{ $proposal->id }}"><p class="spms-alert" data-tone="info">Reviewing upward proposal #{{ $proposal->id }}. It remains pending until this scope is confirmed.</p>@endif
@include('planning.target-fields',['prefill'=>$document?->proposal ?? [],'scopePayload'=>$draft?->payload ?? $proposal?->proposal ?? []])
@include('planning.scope-fields',['scope'=>$draft?->payload ?? []])
<button>Save private draft and review total</button></form></section>
