<section id="target-entry" class="space-y-4">
    <h2 class="text-lg font-semibold">Prepare targets</h2>
    @php
        $openCycles = $cycles->filter(fn ($cycle) => $cycle->isOpen());
        $defaultCycleId = $openCycles->sortByDesc(fn ($cycle) => [$cycle->opened_at?->timestamp, $cycle->id])->first()?->id;
    @endphp
    @if(session('target_objective_id') && $openCycles->contains(fn ($cycle) => ! $cycle->planning_enabled))
        <a class="block font-semibold text-spms-navy underline" href="{{ route('office-targets.create', ['strategic_objective_id'=>session('target_objective_id'), 'direct'=>1]) }}">Assign a target directly under the selected strategic objective</a>
    @endif
    @if($openCycles->isEmpty())
        <p class="text-sm text-slate-600">Open an evaluation period to prepare targets.</p>
    @else
        <details id="manual-entry" class="planning-card" @if(old('title')) open @endif>
            <summary>Add a target manually</summary>
            <form method="post" action="{{ route('target-drafts.manual') }}" class="planning-form">
                @csrf
                <label>Evaluation period
                    <select name="evaluation_cycle_id" required>
                        <option value="">Select an open period</option>
                        @foreach($openCycles as $cycle)
                            <option value="{{ $cycle->id }}" @selected(old('evaluation_cycle_id', $defaultCycleId) == $cycle->id)>{{ $cycle->label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Target title<input name="title" maxlength="255" required value="{{ old('title') }}"></label>
                <label>Success indicator<textarea name="success_indicator" maxlength="5000" required>{{ old('success_indicator') }}</textarea></label>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label>Quantity<input name="target_value" type="number" min="0.01" max="9999999999.99" step="0.01" required value="{{ old('target_value') }}"></label>
                    <label>Unit of measure<input name="unit_of_measure" maxlength="100" required value="{{ old('unit_of_measure') }}"></label>
                </div>
                <label>Source or supporting note (optional)<textarea name="source_excerpt" maxlength="5000">{{ old('source_excerpt') }}</textarea></label>
                <button>Review target</button>
            </form>
        </details>
        <details id="import-targets" class="planning-card" @if($errors->has('file')) open @endif>
            <summary>Import targets from a document</summary>
            @include('target-documents.upload-form', ['cycles' => $openCycles, 'defaultCycleId' => $defaultCycleId])
        </details>
    @endif
    <a class="font-semibold text-blue-800 underline" href="{{ route('target-documents.index') }}">Previously uploaded documents</a>
    @if($manualEntries->isNotEmpty())
        <details class="planning-card" @if(request()->has('manual_page')) open @endif>
            <summary>Previously entered targets</summary>
            <ul class="mt-3 space-y-2">
                @foreach($manualEntries as $entry)
                    @foreach($entry->drafts as $entryDraft)
                        <li><a class="font-semibold text-blue-800 underline" href="{{ route('target-drafts.review', $entryDraft) }}">{{ $entryDraft->proposal['title'] }}</a> · {{ $entry->evaluationCycle->label }}</li>
                    @endforeach
                @endforeach
            </ul>
            {{ $manualEntries->links() }}
        </details>
    @endif
</section>
