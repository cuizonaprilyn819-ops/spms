@props(['evidence', 'poll' => true, 'actions' => true])
@php
    $analysis = $evidence->analysis;
    $type = $evidence instanceof \App\Models\Mov ? 'mov' : ($evidence instanceof \App\Models\PlanningOutput ? 'planning-output' : 'target-mov');
    $owner = $actions && (int) ($type === 'mov' ? $evidence->uploaded_by : ($type === 'planning-output' ? $evidence->submitted_by : $evidence->user_id)) === (int) Auth::id();
    $processing = $analysis?->isProcessing();
@endphp
<section class="mt-5 rounded-lg border border-blue-200 bg-blue-50/40 p-4" @if($poll && $owner && $processing) data-evidence-status="{{ route('evidence.status', [$type, $evidence->id]) }}" data-processing-key="{{ $type }}:{{ $evidence->submission_context['batch_id'] ?? $evidence->id }}" @endif>
    <h3 class="font-bold text-spms-navy">Evidence review</h3>
    @if($evidence->submission_context['questions'] ?? null)
        <details class="mt-3 text-sm"><summary class="cursor-pointer font-semibold">Your submitted answers</summary><dl class="mt-3 space-y-3">@foreach($evidence->submission_context['questions'] as $question)<div><dt class="font-semibold">{{ $question['label'] }}</dt><dd class="mt-1 whitespace-pre-line">{{ $evidence->submission_context['answers'][$question['id']] ?? 'Not provided' }}</dd></div>@endforeach</dl></details>
    @endif
    @if($analysis?->status === 'completed' && !$processing)
        @php
            $pendingQuestions = ! empty($analysis->findings['followup_questions']);
            $unreadable = ! empty($analysis->findings['unreadable_evidence']);
            $sufficient = ! $unreadable && ! $pendingQuestions && ($analysis->findings['satisfies_target'] ?? false) && ($analysis->findings['supported'] ?? false);
            $isAssignedCount = $type === 'planning-output' && $evidence->target->plan?->isPlannerAssigned() && $evidence->target->measurement === 'count';
            if ($isAssignedCount && ! ($analysis->findings['reported_quantity_supported'] ?? false)) $sufficient = false;
            $canComplete = false;
            if ($sufficient && $owner && $type === 'target-mov' && (int) $evidence->office_id === (int) Auth::user()->office_id
                && (config('spms.ai.enabled') || ($evidence->submission_context['flow'] ?? null) === 'files-first')) {
                $target = $evidence->target;
                $review = app(\App\Services\TargetMovReview::class);
                $canComplete = $target && !$target->evaluationCycle?->planning_enabled
                    && !$review->uploadsLocked($target->id, $evidence->user_id)
                    && !$review->completionIssue($evidence)
                    && $review->latest($target->id, $evidence->user_id, $evidence->office_id)?->is($evidence)
                    && $target->assignedEmployees()->whereKey($evidence->user_id)->wherePivotNotNull('accepted_at')->wherePivotNull('completed_at')->exists();
            }
        @endphp
        <div class="mt-3 rounded-lg border p-4 {{ $sufficient ? 'border-green-200 bg-green-50' : 'border-amber-200 bg-amber-50' }}">
            <p @if($unreadable) role="alert" @endif class="font-semibold {{ $sufficient ? 'text-green-800' : 'text-amber-800' }}">{{ $unreadable ? 'AI could not read the MOV. Provide a clearer image.' : ($sufficient ? 'Evidence meets the target' : ($pendingQuestions ? 'A few details are needed' : 'More evidence is needed')) }}</p>
            <p class="mt-2 text-sm leading-relaxed text-gray-700">{{ \Illuminate\Support\Str::limit($analysis->summary, 240) }}</p>
            @if($isAssignedCount)
            <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-3">
                <div><dt>Allocated</dt><dd class="font-semibold">{{ $evidence->target->quantity }} {{ $evidence->target->unit }}</dd></div>
                <div><dt>Your actual claim</dt><dd class="font-semibold">{{ $evidence->quantity }}</dd></div>
                <div><dt>Quantity supported by MOV</dt><dd class="font-semibold">{{ $analysis->findings['verified_completed_value'] ?? 'Not established' }}</dd></div>
            </dl>
            @if(!($analysis->findings['reported_quantity_supported'] ?? false))<p class="mt-2 font-semibold text-amber-800">The MOV does not support the entire claim yet, including any extra outputs.</p>@endif
            @if($sufficient && $owner)<a class="mt-3 inline-block font-semibold underline" href="{{ route('reports.show', ['type' => 'ipcr', 'plan' => $evidence->target->commitment_plan_id]) }}">Prepare IPCR</a>@endif
            @endif
            @if(isset($evidence->submission_context['reported_completed_value']) && array_key_exists('reported_quantity_supported', $analysis->findings ?? []))
                <dl class="mt-3 flex flex-wrap gap-x-8 gap-y-2 text-sm">
                    <div><dt class="text-gray-600">Reported total</dt><dd class="font-semibold">{{ $evidence->submission_context['reported_completed_value'] }}</dd></div>
                    <div><dt class="text-gray-600">Quantity supported by MOV</dt><dd class="font-semibold">{{ $analysis->findings['verified_completed_value'] ?? 'Not established' }}</dd></div>
                </dl>
                @unless($analysis->findings['reported_quantity_supported'])
                    <p class="mt-1 text-sm font-semibold text-amber-800">The MOV does not yet verify the full reported quantity.</p>
                @endunless
            @endif
            @if(! $sufficient && filled($analysis->findings['recommended_evidence'] ?? null))
                <h4 class="mt-3 text-sm font-semibold">What to upload</h4>
                <x-evidence-findings-text :text="$analysis->findings['recommended_evidence']" class="mt-1" />
            @endif
            @if($canComplete)
                <form method="POST" action="{{ route('target-movs.complete', $target) }}" class="mt-3">
                    @csrf @method('PATCH')
                    <x-primary-button>Mark My Target Complete</x-primary-button>
                </form>
            @elseif(!$unreadable && !$sufficient)
                <p class="mt-3 text-sm font-semibold">{{ $pendingQuestions ? 'Answer the questions below.' : 'Upload supporting files that show the target and reported quantity.' }}</p>
            @elseif($sufficient && $type !== 'target-mov')
                <p class="mt-3 text-sm font-semibold">Review your report summary before submitting.</p>
            @endif
            @if($owner && ! $sufficient && ! $pendingQuestions && $type !== 'planning-output')
                <a data-action-plain href="{{ route('movs.create', $type === 'mov' ? ['performance_target_id' => $evidence->performance_target_id] : ['office_target_id' => $evidence->office_target_id]) }}" class="mt-3 inline-flex rounded-lg border border-amber-300 bg-white px-4 py-2 text-sm font-semibold text-amber-800">Upload revised MOV</a>
                <p class="mt-1 text-xs text-gray-600">Include all supporting files in the new upload.</p>
            @endif
        </div>
        @if($owner && ($analysis->findings['followup_questions'] ?? []))
        <form method="POST" action="{{ route('evidence.answers', [$type, $evidence->id]) }}" class="mt-4 space-y-3 rounded-lg border border-amber-200 bg-amber-50 p-4" data-action-plain>
            @csrf
            <input type="hidden" name="analysis_version" value="{{ hash('sha256', json_encode($analysis->findings['followup_questions'])) }}">
            <h4 class="font-bold">A few details are missing from your files</h4>
            <p class="text-sm">Answer only these questions. Your answers are claims; they do not replace missing evidence. AI will recheck the original files before preparing the final report summary.</p>
            @foreach($analysis->findings['followup_questions'] as $question)
            <div><label for="followup-{{ $type }}-{{ $evidence->id }}-{{ $question['id'] }}" class="block text-sm font-semibold">{{ $question['label'] }} {{ $question['required'] ? '*' : '(optional)' }}</label>
            @if($question['type'] === 'text')
                <textarea id="followup-{{ $type }}-{{ $evidence->id }}-{{ $question['id'] }}" name="answers[{{ $question['id'] }}]" rows="2" maxlength="2000" @required($question['required']) class="mt-1 block w-full rounded-lg border-gray-300">{{ old('answers.'.$question['id']) }}</textarea>
            @else
                <input id="followup-{{ $type }}-{{ $evidence->id }}-{{ $question['id'] }}" name="answers[{{ $question['id'] }}]" type="{{ $question['type'] }}" @if($question['type'] === 'number') min="0" max="9999999999.99" step="0.01" @endif @required($question['required']) value="{{ old('answers.'.$question['id']) }}" class="mt-1 block w-full rounded-lg border-gray-300">
            @endif
            <x-input-error :messages="$errors->get('answers.'.$question['id'])" /></div>
            @endforeach
            <button class="rounded-lg bg-spms-navy px-4 py-2 text-sm font-semibold text-white">Save answers and recheck MOV</button>
            <a href="{{ route('movs.create', $type === 'mov' ? ['performance_target_id' => $evidence->performance_target_id] : ['office_target_id' => $evidence->office_target_id]) }}" class="inline-block text-sm font-semibold underline">Upload revised evidence (include all supporting files)</a>
        </form>
        @endif
        <details class="mt-4 rounded-lg border border-gray-200 bg-white p-4">
            <summary class="cursor-pointer text-sm font-semibold text-spms-navy">View full AI findings and references</summary>
            <div class="mt-3 divide-y divide-gray-200 text-gray-700">
                @foreach([
                    'target_assessment' => 'Target assessment',
                    'file_findings_summary' => 'Findings from uploaded files',
                    'discrepancies' => 'Discrepancies or missing evidence',
                    'limitations' => 'Analysis limitations',
                    'user_data_summary' => 'User-provided data',
                ] as $field => $heading)
                    @if(filled($analysis->findings[$field] ?? null))
                        <div class="py-3">
                            <h4 class="text-sm font-semibold text-spms-navy">{{ $heading }}</h4>
                            <x-evidence-findings-text :text="$analysis->findings[$field]" class="mt-1" />
                        </div>
                    @endif
                @endforeach
                @if(filled($analysis->summary) && \Illuminate\Support\Str::length($analysis->summary) > 240)
                    <div class="py-3">
                        <h4 class="text-sm font-semibold text-spms-navy">Full summary</h4>
                        <x-evidence-findings-text :text="$analysis->summary" class="mt-1" />
                    </div>
                @endif
                @if(filled($analysis->findings['mov_title'] ?? null) || filled($analysis->findings['mov_description'] ?? null))
                    <div class="py-3">
                        <h4 class="text-sm font-semibold text-spms-navy">MOV details</h4>
                        @if(filled($analysis->findings['mov_title'] ?? null))<p class="mt-1 text-sm font-medium">{{ $analysis->findings['mov_title'] }}</p>@endif
                        @if(filled($analysis->findings['mov_description'] ?? null))<x-evidence-findings-text :text="$analysis->findings['mov_description']" class="mt-1" />@endif
                    </div>
                @endif
                @if($analysis->findings['source_excerpts'] ?? null)
                    <details class="py-3 text-sm">
                        <summary class="cursor-pointer font-semibold text-spms-navy">Evidence references</summary>
                        <ul class="mt-2 max-w-prose list-disc space-y-2 break-words pl-5 leading-relaxed">
                            @foreach($analysis->findings['source_excerpts'] as $excerpt)<li>{{ $excerpt }}</li>@endforeach
                        </ul>
                    </details>
                @endif
                @if($analysis->findings['batch_evidence_ids'] ?? null)
                    <p class="pt-3 text-xs text-gray-600">{{ count($analysis->findings['batch_evidence_ids']) }} uploaded files analyzed together. Repeated copies are not additional accomplishments.</p>
                @endif
            </div>
        </details>
        @if($analysis->statement && ! ($analysis->findings['followup_questions'] ?? []))
            <p class="mt-3 text-xs font-semibold uppercase">Statement used in reports</p>
            <p class="mt-1 whitespace-pre-line text-sm">{{ $analysis->statement }}</p>
            @if($owner)
                <details class="mt-3"><summary class="cursor-pointer text-sm font-semibold text-spms-navy">Edit report summary</summary>
                <form method="POST" action="{{ route('evidence.statement', [$type, $evidence->id]) }}" class="mt-3 space-y-2" data-action-plain>
                    @csrf @method('PUT')
                    <label for="statement-{{ $type }}-{{ $evidence->id }}" class="text-sm font-semibold">Review or edit report statement</label>
                    <textarea id="statement-{{ $type }}-{{ $evidence->id }}" name="statement" rows="3" maxlength="5000" required class="w-full rounded-lg border-gray-300">{{ $analysis->statement }}</textarea>
                    <button class="rounded-lg bg-spms-navy px-3 py-2 text-sm font-semibold text-white">Save statement</button>
                </form>
                </details>
            @endif
        @elseif($analysis->findings['followup_questions'] ?? [])
            <p class="mt-3 text-sm text-amber-800">The final report statement is waiting for clarification and an evidence recheck.</p>
        @else
            <p class="mt-3 text-sm text-amber-800">No supported report statement could be generated from this file.</p>
        @endif
    @elseif($analysis?->status === 'failed' && !$processing)
        <p role="alert" class="mt-3 text-sm text-amber-800">{{ $analysis->error }}</p>
    @elseif($processing)
        @php($feedback = $analysis->processingFeedback())
        <p role="status" data-processing-label class="mt-3 text-sm font-semibold">{{ $feedback['label'] }}</p>
        <p data-processing-message class="mt-2 text-sm text-gray-600">{{ $feedback['message'] }}</p>
        <p data-processing-warning @class(['mt-2 text-sm text-amber-800', 'hidden' => !$feedback['warning']])>{{ $feedback['warning'] }}</p>
        @if($analysis->updated_at->lt(now()->subMinutes(15)))<p class="mt-2 text-sm text-amber-800">Processing is taking longer than expected. You can retry or ask your administrator to check processing.</p>@endif
    @else
        <p class="mt-3 text-sm text-gray-600">This MOV has not been analyzed yet.</p>
    @endif
    @if($owner)
        <form method="POST" action="{{ route('evidence.analyze', [$type, $evidence->id]) }}" class="mt-3">@csrf
            <button @disabled($processing && $analysis->updated_at->gt(now()->subMinutes(15))) class="rounded-lg border border-blue-300 px-3 py-2 text-sm font-semibold text-spms-navy disabled:opacity-50">{{ $processing ? 'Processing MOV' : ($analysis ? 'Retry MOV analysis' : 'Analyze MOV and draft report statement') }}</button>
        </form>
        <x-input-error :messages="$errors->get('statement')" class="mt-2" />
    @endif
</section>
