@php($reviewPrefill = $draft?->payload ?? ($document ? app(\App\Services\GuidedTargetPlanning::class)->documentPrefill($plan, $document->proposal) : ($proposal?->proposal ?? [])))
<section class="planning-card"><h2>{{ $document ? 'Review and confirm extracted target' : ($draft ? 'Revise this draft' : 'Describe the target') }}</h2>
@if($document)<p class="text-sm text-slate-600">AI-extracted values and suggested department branches are prefilled below. Edit any field before confirming. Review the combined quantity meaning; missing facts stay blank. Confirmation records relevance for the selected immediate branches. Workload inputs are optional when entering quantities manually.</p>@endif
<form class="planning-form" method="post" action="{{ route('planning.scope-store',$plan) }}" data-guided-target>
@csrf
@if($unifiedReview ?? false)<input type="hidden" name="unified_review" value="1">@endif
@if($document)<input type="hidden" name="document_draft_id" value="{{ $document->id }}">@endif
@if($proposal)<input type="hidden" name="proposal_id" value="{{ $proposal->id }}"><p class="spms-alert" data-tone="info">Reviewing upward proposal #{{ $proposal->id }}. It remains pending until this scope is confirmed.</p>@endif
@include('planning.target-fields',['prefill'=>$document?->proposal ?? [],'scopePayload'=>$reviewPrefill])
@include('planning.scope-fields', ['scope' => $reviewPrefill, 'officeSuggestions' => collect($document?->proposal['suggested_offices'] ?? [])->keyBy('office_id')])
@if($document)<label class="spms-choice"><input type="checkbox" name="confirmed" value="1"> I reviewed the editable values, recipients and combined quantity meaning.</label><button name="confirm_now" value="1">Confirm and add to OPCR draft</button>@endif
<button class="is-secondary">Save private draft and review total</button></form></section>
