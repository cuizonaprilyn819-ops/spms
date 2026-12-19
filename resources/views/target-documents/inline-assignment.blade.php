<section id="assignment-complete" class="rounded-xl border bg-white p-6">
    <h2 class="text-lg font-bold">Review, edit and assign targets</h2>
    <p class="mt-2 text-sm">Work through each target here. Enter each person's distinct output share, then click Assign and next. Office plans, relevance and linked personal drafts are prepared together; no workload form is required. Agreement and approvals remain separate.</p>
    @if(auth()->user()->is_demo)<p class="mt-2 text-sm">Testing recipients: Division Head, Unit Head and Employee only.</p>@endif
    @if($assignmentPlans->isEmpty())<p role="status" class="spms-alert mt-3" data-tone="warning">No editable Campus OPCR is available in this period. Existing approved plans are protected. An administrator must prepare a new testing period with a draft OPCR, or authorize a reviewed amendment. No existing plan is changed automatically.</p>@endif
</section>
@foreach($document->drafts as $draft)
<section id="assign-target-{{ $draft->id }}" class="scroll-mt-24 rounded-xl border bg-white p-6">
    <h2 class="text-lg font-bold">Target {{ $loop->iteration }} of {{ $loop->count }} · {{ $draft->proposal['title'] }}</h2>
    @if($draft->performance_target_id || $draft->office_target_id)
        <p class="mt-3 font-semibold text-green-800">Already assigned / imported. Existing target preserved.</p>
    @else
    @if($draft->proposal['cd_only'] ?? false)<p class="spms-alert mt-3" data-tone="info">Campus Director-only target: preserve its campus accountability review rather than assign it to these personnel.</p>@endif
    @php($allowOld = (string) old('inline_draft') === (string) $draft->id)
    @php($hierarchy = $draft->proposal['goal_hierarchy'] ?? [])
    <form method="POST" action="{{ route('target-drafts.assign-inline', $draft) }}" class="planning-form mt-4" data-action-plain>
        @csrf
        <input type="hidden" name="inline_draft" value="{{ $draft->id }}">
        <label>Campus OPCR draft<select name="plan_id" required><option value="">Choose an editable OPCR</option>
        @foreach($assignmentPlans as $plan)<option value="{{ $plan->id }}" @selected((string) ($allowOld ? old('plan_id') : ($assignmentPlans->count() === 1 ? $plan->id : '')) === (string) $plan->id)>{{ $plan->office->name }}</option>@endforeach
        </select></label>
        <details open><summary class="font-semibold">AI-extracted details — editable</summary>
            @foreach(['category'=>'Strategic goal / category', 'category_weight'=>'Goal weight (%)', 'goal_title'=>'Goal title', 'goal_weight'=>'Goal title weight (%)', 'objective'=>'Strategic objective'] as $key=>$label)
                <label>{{ $label }}<input name="review_hierarchy[{{ $key }}]" value="{{ $allowOld ? old('review_hierarchy.'.$key) : ($hierarchy[$key] ?? '') }}" @if(in_array($key,['category_weight','goal_weight'])) type="number" min="0" max="100" step="0.01" @else maxlength="1000" @endif></label>
            @endforeach
            @foreach(['program'=>'Program', 'program_outcome'=>'Program outcome'] as $key=>$label)<label>{{ $label }}<textarea name="review_{{ $key }}" maxlength="5000">{{ $allowOld ? old('review_'.$key) : ($draft->proposal[$key] ?? '') }}</textarea></label>@endforeach
            @include('planning.target-fields', ['prefill' => \Illuminate\Support\Arr::except($draft->proposal, ['weight_budget']), 'scopePayload' => ['standards' => $draft->proposal['success_indicator'] ?? '', 'measurement' => in_array(strtolower(trim($draft->proposal['unit_of_measure'] ?? '')), ['%', 'percent', 'percentage']) ? 'rate' : 'count'], 'allowOld' => $allowOld])
        </details>
        <p class="text-sm">Source responsibility: {{ $draft->proposal['source_responsibility'] ?? 'Not specified in source — review recipients below.' }}</p>
        <fieldset><legend class="font-semibold">Assign distinct output quantities to personnel</legend>
        <p class="text-sm">Leave unselected people blank. For counts, shares must equal the total. For rates, enter the unchanged percentage standard for each selected person. Shared outputs and narrative targets use the existing accountability review. Suggested offices do not establish an individual person's capacity.</p>
        @foreach($assignmentPeople as $person)
        @php($personSuggestion = collect($draft->proposal['suggested_people'] ?? [])->firstWhere('user_id', $person->id))
        <label>{{ $person->name }} · {{ $person->roles->pluck('name')->join(', ') }} · {{ $person->office->name }}
            <input name="person_shares[{{ $person->id }}]" type="number" min="0.01" step="0.01" value="{{ $allowOld ? old('person_shares.'.$person->id) : ($personSuggestion['quantity'] ?? '') }}" placeholder="Quantity to assign">
            <small>{{ $person->planning_duties }}</small>
            @if($personSuggestion)<small>AI suggestion — review: {{ $personSuggestion['reason'] }}</small>@endif
        </label>
        @endforeach
        </fieldset>
        <label><input type="checkbox" name="confirmed" value="1" required> I reviewed the target and distinct personnel shares.</label>
        <button @disabled($assignmentPlans->isEmpty() || ($draft->proposal['cd_only'] ?? false))>Assign and next target</button>
    </form>
    @endif
</section>
@endforeach
