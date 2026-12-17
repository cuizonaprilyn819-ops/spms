<section class="planning-card"><h2>{{ $draft ? 'Revise this draft' : 'Describe the target' }}</h2>
<form class="planning-form" method="post" action="{{ route('planning.scope-store',$plan) }}" data-guided-target>
@csrf
@if($unifiedReview ?? false)<input type="hidden" name="unified_review" value="1">@endif
@if($document)<input type="hidden" name="document_draft_id" value="{{ $document->id }}">@endif
@if($proposal)<input type="hidden" name="proposal_id" value="{{ $proposal->id }}"><p class="spms-alert" data-tone="info">Reviewing upward proposal #{{ $proposal->id }}. It remains pending until this scope is confirmed.</p>@endif
@include('planning.target-fields',['prefill'=>$document?->proposal ?? [],'scopePayload'=>$draft?->payload ?? $proposal?->proposal ?? []])
@include('planning.scope-fields', ['scope' => $draft?->payload ?? [], 'officeSuggestions' => collect($document?->proposal['suggested_offices'] ?? [])->keyBy('office_id')])
<button>Save private draft and review total</button></form></section>
