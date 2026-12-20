<section id="report-correction" class="mb-5 space-y-3 rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm">
    <h3 class="font-semibold">{{ $report->status === 'returned' ? 'Requested correction' : 'Correction history' }}</h3>
    <p class="whitespace-pre-line">{{ $correction['remarks'] }}</p>
    @foreach($correction['changes'] ?? [] as $key => $changes)
        <article class="space-y-2 rounded-lg bg-white p-3">
            <strong>{{ $correction['before'][$key]['target'] }}</strong>
            @foreach($changes as $field => $after)
                <p>{{ $field === 'statement' ? 'Actual accomplishment' : 'Success indicator' }}</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div><b>Before</b><p class="whitespace-pre-line">{{ $correction['before'][$key][$field] ?: 'No statement recorded' }}</p></div>
                    <div><b>After</b><p class="whitespace-pre-line">{{ $after }}</p></div>
                </div>
            @endforeach
        </article>
    @endforeach
    @if($report->isEditableBy(auth()->id()) && $report->status === 'returned')
        @if($correction['type'] !== 'wording')
            <p>Add revised MOV for the target mentioned above. Keep the original files for reference.</p>
        @endif
        @if(isset($correction['before']))
            <form class="space-y-3" action="{{ route('report-workflow.wording',[$type,$report]) }}" method="post">
                @csrf @method('PUT')
                <input type="hidden" name="version" value="{{ $correction['version'] }}">
                <p>Edit only the incorrect text. The original evidence, AI analysis and assigned values stay on record.</p>
                @foreach($correction['before'] as $key => $line)
                    <details class="rounded-lg bg-white p-3" @if(count($correction['before']) === 1) open @endif>
                        <summary class="cursor-pointer font-semibold">{{ $line['target'] }}</summary>
                        @foreach(['statement' => 'Actual accomplishment', 'indicator' => 'Success indicator wording'] as $field => $label)
                            <label class="mt-3 block">{{ $label }}
                                <textarea name="lines[{{ $key }}][{{ $field }}]" rows="3" maxlength="5000" class="mt-1 block w-full rounded-md border-gray-300">{{ old("lines.$key.$field", $correction['changes'][$key][$field] ?? $line[$field]) }}</textarea>
                            </label>
                        @endforeach
                    </details>
                @endforeach
                @foreach($errors->all() as $error)<p role="alert" class="text-red-700">{{ $error }}</p>@endforeach
                <label class="block"><input type="checkbox" name="matches_evidence" value="1" required> I checked that the corrected wording matches the uploaded evidence.</label>
                <button class="spms-button spms-button-primary">Save changes</button>
                @if(!empty($correction['changes']))<p>Saved. Click Resubmit below when ready.</p>@endif
            </form>
        @endif
    @elseif($reviewable)
        <p>Compare the revised wording against the submitted MOV before approving and rating this report.</p>
    @endif
</section>
