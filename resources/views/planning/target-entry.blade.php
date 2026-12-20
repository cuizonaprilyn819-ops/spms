<section id="target-entry" class="space-y-4">
    <h2 class="text-lg font-semibold">Prepare targets</h2>
    @php
        $openCycles = $uploadCycles;
        $defaultCycleId = $openCycles->sortByDesc(fn ($cycle) => [$cycle->opened_at?->timestamp, $cycle->id])->first()?->id;
    @endphp
    @if($sharedRoots->flatten(1)->isNotEmpty())
        <div class="planning-card">
            <h3 class="font-bold">Shared campus OPCR</h3>
            <p class="mt-1 text-sm">The Campus Director and Planning Officer can upload the Main Campus file and continue each other’s work. Open a document to review the next unassigned target.</p>
            @foreach($sharedUploads as $document)
                @include('target-documents.workspace-link')
            @endforeach
        </div>
    @endif
    @if($openCycles->isEmpty())
        <p class="text-sm text-slate-600">An open campus planning period is required to upload an OPCR.</p>
    @else
        <details id="import-targets" class="planning-card" @if($errors->hasAny(['file', 'workspace_office_id', 'evaluation_cycle_id'])) open @endif>
            <summary>Import targets from a document</summary>
            @include('target-documents.upload-form', ['cycles' => $openCycles, 'defaultCycleId' => $defaultCycleId])
        </details>
        @if($managesPlanning)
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
        @endif
    @endif
    <a class="spms-button spms-button-secondary inline-flex" href="{{ route('target-documents.index') }}">
        <x-workspace-icon section="historical-pcrs" class="h-5 w-5" />
        Previously uploaded documents
    </a>
    @if($manualEntries?->isNotEmpty())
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
