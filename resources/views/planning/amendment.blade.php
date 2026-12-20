@php
    $pending = $plan->openAmendment();
    $request = $pending?->data;
    $returned = $pending?->action === \App\Services\PlanAmendment::RETURNED;
    $mine = \App\Services\PlanAmendment::canRequest($plan, auth()->user()) && (!$pending || $request['requester_id'] === auth()->id());
@endphp
<div id="amendment" class="mt-4 space-y-3">
@if($pending)
    <div class="rounded-lg border border-amber-300 bg-amber-50 p-4">
        <h3>{{ $returned ? 'Amendment returned for correction' : 'Amendment awaiting review' }}</h3>
        <p>The original target remains active for accomplishments and MOV until the revision is approved.</p>
        <dl class="mt-3 grid gap-3 sm:grid-cols-2">
        @foreach(['original' => 'Active target', 'proposed' => 'Proposed change'] as $key => $title)
            <div><dt class="font-semibold">{{ $title }}</dt><dd>{{ $request[$key]['target'] }}<br>
            @if(isset($request[$key]['quantity'])) Quantity {{ $request[$key]['quantity'] }} · @endif Weight {{ $request[$key]['weight'] }}%</dd></div>
        @endforeach
        </dl>
        <p class="mt-3"><strong>Reason</strong> {{ $request['reason'] }}</p>
        @if($returned)<p><strong>Reviewer remarks</strong> {{ $request['remarks'] }}</p>@endif
    </div>
    @if(!$returned && \App\Services\PlanAmendment::canDecide($plan, auth()->user()))
        <form method="post" action="{{ route('planning.transition',[$plan,'approve-amendment']) }}" class="planning-form">
            @csrf<input type="hidden" name="event_id" value="{{ $pending->id }}">
            <button>Approve amendment</button>
        </form>
        <form method="post" action="{{ route('planning.transition',[$plan,'return-amendment']) }}" class="planning-form">
            @csrf<input type="hidden" name="event_id" value="{{ $pending->id }}">
            <label>What needs to change?<textarea name="remarks" required maxlength="5000"></textarea></label>
            <button class="is-secondary">Return amendment for correction</button>
        </form>
    @endif
    @if($mine)
        <form method="post" action="{{ route('planning.transition',[$plan,'withdraw-amendment']) }}" class="planning-form">
            @csrf<input type="hidden" name="event_id" value="{{ $pending->id }}">
            <button class="is-secondary">Withdraw amendment</button>
        </form>
    @endif
@endif
@if($mine && (!$pending || $returned) && $lines->contains(fn ($line) => !$line['target']->needs_reconciliation && !$line['target']->evaluations_exists))
    <details @if($returned || old('target_id')) open @endif>
        <summary>{{ $returned ? 'Revise your request' : 'Propose an amendment' }}</summary>
        <p class="my-2 text-sm">Choose an unrated target. You can keep reporting against your original commitment during review.</p>
        @foreach($lines as $line)
            @php($item = $line['target'])
            @continue($item->needs_reconciliation || $item->evaluations_exists || ($pending && $request['target_id'] !== $item->id))
            @php($proposal = $request['proposed'] ?? [])
            <details class="my-2 rounded-lg border p-3" @if($returned || old('target_id') == $item->id) open @endif>
                <summary>{{ $item->target }}</summary>
                <form class="planning-form" method="post" action="{{ route('planning.transition',[$plan,$pending ? 'resubmit-amendment' : 'amend']) }}">
                    @csrf<input type="hidden" name="event_id" value="{{ $pending?->id }}">
                    <input type="hidden" name="target_id" value="{{ $item->id }}">
                    <label>Target wording<input name="target" required maxlength="255" value="{{ $proposal['target'] ?? $item->target }}"></label>
                    @if($item->measurement === 'count')
                        <label>Quantity ({{ $item->unit }})<input type="number" name="quantity" min="{{ $item->whole_numbers ? 1 : 0.01 }}" step="{{ $item->whole_numbers ? 1 : 0.01 }}" required value="{{ $proposal['quantity'] ?? (float) $item->quantity }}"></label>
                    @endif
                    <label>Weight (%)<input type="number" name="weight" min="0" max="100" step="0.01" required value="{{ $proposal['weight'] ?? $item->weight }}"></label>
                    <label>Reason for change<textarea name="reason" required maxlength="5000">{{ $request['reason'] ?? '' }}</textarea></label>
                    <label><input type="checkbox" required name="confirmed" value="1"> I agree to the proposed commitment if approved.</label>
                    <button>{{ $pending ? 'Resubmit amendment' : 'Submit amendment request' }}</button>
                </form>
            </details>
        @endforeach
    </details>
@endif
</div>
