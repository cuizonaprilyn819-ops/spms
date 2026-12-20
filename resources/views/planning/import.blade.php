<x-target-review-layout :period="$draft->document->evaluationCycle">
<div class="planning-page mx-auto max-w-5xl space-y-5 p-6">
@include('planning.messages')
@if($draft->document->isManual())
    <a class="font-semibold text-blue-800 underline" href="{{ route('planning.index') }}#target-entry">Back to Commitment Planning</a>
@else
    <a class="font-semibold text-blue-800 underline" href="{{ route('target-documents.show', $draft->document) }}">All extracted targets</a>
    <x-target-weight-summary :document="$draft->document" />
@endif
<section class="planning-card">
    @unless($draft->document->isManual())<p class="text-sm text-slate-600">Review extracted OPCR target</p>@endunless
    <h2>{{ $draft->proposal['title'] }}</h2>
    <x-document-goal-path :proposal="$draft->proposal" />
    @if(filled($draft->proposal['source_responsibility'] ?? null))
        <p class="mt-2 text-sm"><strong>Responsibility in the source</strong> {{ $draft->proposal['source_responsibility'] }}</p>
    @endif
    @if($draft->proposal['source_excerpt'])<blockquote>{{ $draft->proposal['source_excerpt'] }}</blockquote>@endif
    @if($draft->performance_target_id)
        <p>Already added to an OPCR draft as target #{{ $draft->performance_target_id }}.</p>
    @elseif(!$draft->document->evaluationCycle->isOpen())
        <p>This evaluation period is closed.</p>
    @elseif($plans->isEmpty())
        @if(($approvedPlans ?? collect())->isNotEmpty())
        <p class="spms-alert" data-tone="info">The existing Campus OPCR is already approved. New uploaded targets need a reviewed amendment, or a separate testing period with a draft OPCR. Existing targets and approvals are preserved.</p>
        @foreach($approvedPlans as $existing)<p><a class="font-semibold text-blue-800 underline" href="{{ route('planning.show', $existing) }}">Open {{ $existing->office->name }} OPCR to propose an amendment</a></p>@endforeach
        @else
        <p>This period has no editable OPCR. If you need to create one manually, open <a class="font-semibold text-blue-800 underline" href="{{ route('planning.advanced-settings') }}">Advanced Settings</a> and select OPCR.</p>
        @endif
    @else
        @if($plans->count() > 1)
            <form class="planning-form" method="get" action="{{ route('target-drafts.review', $draft) }}">
                <label>OPCR draft<select name="plan" required>
                    <option value="">Choose an OPCR draft</option>
                    @foreach($plans as $plan)
                        <option value="{{ $plan->id }}" @selected($scope && $scope['plan']->is($plan))>{{ $plan->office->name }}</option>
                    @endforeach
                </select></label>
                <button>Review OPCR scope</button>
            </form>
        @else
            <p>OPCR draft · {{ $plans->first()->office->name }}</p>
        @endif
    @endif
</section>
@if($scope)
    @if($preview)
        @include('planning.scope-preview', [...$scope, 'document' => $draft, 'draft' => $scopeDraft])
    @endif
    @include('planning.scope-form', [...$scope, 'document' => $draft, 'draft' => $scopeDraft, 'proposal' => null, 'unifiedReview' => true])
@endif
</div>
</x-target-review-layout>
