@php($preview = app(\App\Services\IpcrIndicatorReview::class)->preview(auth()->user(), $plan))
@if($preview)
<section class="planning-card" id="review-indicators">
    <h2>Review my success indicators</h2>
    <p class="text-sm">Recorded duties · {{ auth()->user()->planning_duties }}</p>
    <p class="text-sm">Enter an action without numbers or dates. SPMS adds your share, deadline and standards. Leave it blank to use your assigned measure. The UPCR wording is shown for reference.</p>
    <form data-plan-edit class="planning-form" method="post" action="{{ route('planning.ipcr-review',$plan) }}"
          x-data="ipcrReview" data-url="{{ route('planning.ipcr-wording',$plan) }}" data-auto="{{ session('suggest_for_ipcr') === $plan->id ? 1 : 0 }}">
        @csrf
        <input type="hidden" name="signature" value="{{ $preview['signature'] }}">
        @foreach($preview['rows'] as $id => $row)
            @php($line = $row['line'])
            <fieldset class="rounded-lg border border-slate-200 p-4 space-y-2 text-sm">
                <h3>{{ $line->target }} · {{ (float)$line->weight }}%</h3>
                <p>Unit requirement · UPCR target #{{ $line->parent_target_id }} · {{ $line->allocation_basis['upcr_indicator'] }}</p>
                <label>My action
                    <input name="actions[{{ $id }}]" data-action="{{ $id }}" maxlength="250" @input="$el.dataset.edited = '1'; checkEdits()"
                        value="{{ $line->allocation_basis['personal_action'] ?? '' }}">
                </label>
                <p class="font-medium text-spms-navy">{{ $row['measure'] }}</p>
            </fieldset>
        @endforeach
        @if(config('spms.ai.enabled') && config('spms.ai.api_key'))
            <p class="text-sm">Optional suggestions send your recorded duties and targets with blank actions to OpenAI ({{ config('spms.ai.model') }}).</p>
            <button type="button" class="is-secondary" @click="suggest" :disabled="busy">Suggest actions</button>
        @endif
        <p role="status" class="text-sm" x-text="message"></p>
        <button>Save reviewed indicators</button>
        <button type="button" class="is-secondary" @click="$root.reset(); checkEdits()">Reset changes</button>
        <p class="text-sm">After saving, use “Submit commitments for review” below when ready.</p>
    </form>
</section>
@endif
