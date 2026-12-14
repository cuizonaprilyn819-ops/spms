<x-app-layout>
<x-slot name="header">
    <h1 class="text-2xl font-bold">{{ $plan->level_label }} scorecard</h1>
    <p>{{ $plan->employee?->name ?? $plan->office->name }} &middot; {{ $plan->cycle->label }} &middot; Revision {{ $plan->revision }}</p>
</x-slot>
<div class="planning-page mx-auto max-w-7xl space-y-6 p-6">
    @include('planning.messages')
    <nav class="flex justify-between text-blue-800 underline">
        <a href="{{ route('planning.show',$plan) }}">Commitments and supporting evidence</a>
        @if($card)<a href="{{ route('scorecards.pdf',$plan) }}">Download scorecard PDF</a>@endif
    </nav>
    <section class="planning-card">
        <h2>{{ $card ? 'Performance stage / '.ucfirst($card->stage) : 'Weighted performance review' }}</h2>
        <p>Commitments are {{ $plan->state }}. {{ $plan->reviewer->name }} handles initial review.</p>
        <p>Each applicable indicator counts equally within its section. Quality, efficiency and timeliness each use a 1 to 5 scale. Explained N/A rows are excluded. The section mean times its confirmed weight gives its points.</p>
        @if(!$card)<p>To use this workflow, a planning officer with access or an administrator must configure a draft before submission. Existing reviews continue until then.</p>@endif
        @if($flags)
            <div class="mt-4 rounded bg-amber-50 p-4 text-amber-900"><strong>Check before assessment</strong>
            @foreach($flags as $flag)<p>{{ $flag }}</p>@endforeach</div>
        @endif
    </section>
    @if($configure && $lines)
        @include('scorecards.configure')
    @elseif(!$lines)
        <p>Add indicators to the plan before configuring weights.</p>
    @endif
    @if($card)
        <x-pcr-compliance :report="$plan->report" :type="$plan->level" />
        <section class="planning-card overflow-x-auto">
            @include('scorecards.record')
        </section>
        @if($plan->state==='approved' && $plan->cycle->isOpen())
            @php($submit = $card->stage === 'preparation' && $plan->report->isEditableBy(auth()->id()))
            @if($submit || $card->actorId()===auth()->id())
                @php($action = $submit ? 'submit' : $card->stage)
                <section class="planning-card">
                    <h2>{{ ['assessment'=>'Assess accomplishments','review'=>'Review the assessment','approval'=>'Approve final rating','submit'=>'Submit accomplishments'][$action] }}</h2>
                    <form method="post" action="{{ route('scorecards.decide',[$plan,$action]) }}" class="planning-form">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $plan->revision }}">
                        <input type="hidden" name="version" value="{{ $card->version }}">
                        @if($action==='assessment')
                            @foreach($lines as $id=>$line)
                                <fieldset class="rounded border p-4">
                                    <legend>#{{ $id }} {{ $line['title'] }} &middot; {{ $line['validated'] ?? 'Manual' }} validated</legend>
                                    <div class="grid gap-3 sm:grid-cols-4">
                                        <label>Inclusion<select name="ratings[{{ $id }}][status]"><option value="rated">Rate</option><option value="na" @selected(old("ratings.$id.status")==='na')>N/A</option></select></label>
                                        @foreach(['q'=>'Quality','e'=>'Efficiency','t'=>'Timeliness'] as $k=>$label)
                                            <label>{{ $label }}<input type="number" name="ratings[{{ $id }}][{{ $k }}]" value="{{ old("ratings.$id.$k") }}" min="1" max="5" step="0.01"></label>
                                        @endforeach
                                    </div>
                                    <label>Remarks or reason for exclusion<textarea name="ratings[{{ $id }}][remarks]">{{ old("ratings.$id.remarks") }}</textarea></label>
                                </fieldset>
                            @endforeach
                        @endif
                        <label>Notes, reconciliation or reason for return<textarea name="notes">{{ old('notes') }}</textarea></label>
                        <label><input type="checkbox" name="confirm" required value="1"> I confirm this decision for revision {{ $plan->revision }}.</label>
                        <div><button>{{ ['assessment'=>'Record assessment','review'=>'Forward for approval','approval'=>'Approve final rating','submit'=>'Submit for assessment'][$action] }}</button>
                        @unless($submit)<button class="is-secondary" formaction="{{ route('scorecards.decide',[$plan,'return']) }}">Return to preparer</button>@endunless</div>
                    </form>
                </section>
            @endif
        @endif
    @endif
</div>
</x-app-layout>
