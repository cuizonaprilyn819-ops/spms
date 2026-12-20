@php
    $pending = $document->drafts->filter(fn ($item) => !$item->performance_target_id && !$item->office_target_id);
    $activeTarget = $pending->firstWhere('id', (int) old('inline_draft'))?->id ?? $pending->first()?->id ?? 0;
@endphp
<div x-data="{ active: {{ $activeTarget }}, ids: @js($pending->pluck('id')->values()) }" x-init="const id = Number(window.location.hash.replace('#assign-target-', '')); if (ids.includes(id)) active = id">
<section id="assignment-complete" class="rounded-xl border bg-white p-6">
    @if($document->isManual())
        <h2 class="text-lg font-bold">Review remaining work</h2>
        <p>Check the proposed quantity, weight, recipients and deadline. Update the success indicator and MOV requirements for the new period.</p>
        @if($previewOnly)
            <p class="spms-alert mt-3" data-tone="warning">{{ $setupIssue ?: 'An editable campus OPCR and planning access are required before assignment.' }}</p>
        @endif
        @if(in_array($pending->first()?->proposal['previous_measurement'] ?? null, ['manual', 'shared'], true))
            <p class="spms-alert mt-3" data-tone="warning">For a narrative or shared target, use Commitment Planning to review responsibility. Only assign here if the new commitment is a count or a percentage.</p>
        @endif
    @else
    <h2 class="text-lg font-bold">Review AI suggestions</h2>
    <p class="mt-2 text-sm">Upload → AI fills → Review / edit → Assign → Next target</p>
    <p class="mt-2 text-sm">Review the suggested details and recipients. Change only what needs correcting.</p>
    @if(!auth()->user()->is_demo && $assignmentOffices->isNotEmpty() && $pending->contains(fn ($item) => empty($item->proposal['cd_only']) && empty($item->proposal['suggested_offices'])))
        <form method="POST" action="{{ route('target-documents.suggest-offices', $document) }}" class="planning-form mt-3" x-data="{busy:false}" @submit="busy=true">
            @csrf
            <p class="text-sm">This sends unmatched target details, responsible personnel and the accessible office catalogue (names, descriptions and mandates) to OpenAI. Run before editing. This reloads the page and clears unsaved edits.</p>
            <button type="submit" :disabled="busy" x-text="busy ? 'Matching offices…' : 'Suggest offices with AI'">Suggest offices with AI</button>
        </form>
    @endif
    @endif
    <p class="mt-2 text-sm">Assign also approves the commitments. Employees only accept, report actual accomplishments and upload MOV; final performance approval remains separate.</p>
    @if(($pendingAssignmentApproval ?? false) && $document->evaluationCycle->isOpen())
    <form method="POST" action="{{ route('target-documents.approve-assignments', $document) }}" class="planning-form mt-3">@csrf
        <p>These assignments were created before approval-at-assignment was enabled. Confirm once to approve the existing document-linked commitments in their plans. No MOV, ratings or final reports are approved by this action.</p>
        <label><input name="confirmed" type="checkbox" value="1" required> I approve these previously assigned commitments.</label>
        <button>Approve existing assigned commitments</button>
    </form>
    @endif
    @if($pending->isEmpty())<p class="mt-3 font-semibold text-green-800">All targets have been assigned / imported. Existing targets are preserved.</p>@endif
    <div class="mt-4 flex flex-wrap gap-2" aria-label="Targets">
    @foreach($document->drafts as $item)
        @if($item->performance_target_id || $item->office_target_id)<span class="rounded border px-3 py-2 text-sm text-green-800">Target {{ $loop->iteration }} · Assigned</span>
        @else<button type="button" class="rounded border px-3 py-2 text-sm" @click="active = {{ $item->id }}" :aria-pressed="active === {{ $item->id }}">Target {{ $loop->iteration }}</button>@endif
    @endforeach
    </div>
</section>
@foreach($document->drafts as $draft)
@continue($draft->performance_target_id || $draft->office_target_id)
<section id="assign-target-{{ $draft->id }}" class="mt-5 scroll-mt-24 rounded-xl border bg-white p-6" x-show="active === {{ $draft->id }}" @if($activeTarget !== $draft->id) x-cloak @endif>
    <h2 class="text-lg font-bold">Target {{ $loop->iteration }} of {{ $loop->count }}</h2>
    @php($allowOld = (string) old('inline_draft') === (string) $draft->id)
    <form method="POST" action="{{ route('target-drafts.assign-inline', $draft) }}" class="planning-form mt-4" data-action-plain
        x-data="{ sending: false }" @submit="if (sending) $event.preventDefault(); else sending = true" @pageshow.window="sending = false">
        @csrf
        <input type="hidden" name="inline_draft" value="{{ $draft->id }}">
        @include('target-documents.assignment-fields')
        @include('target-documents.recipient-fields')
        <label><input type="checkbox" name="confirmed" value="1" required @disabled($previewOnly)> I reviewed these details and recipient quantities.</label>
        @php($assignLabel = $document->isManual() ? 'Assign remaining work' : 'Assign and next target')
        <button type="submit" @disabled($previewOnly) :disabled="sending || @js($previewOnly)" :aria-busy="sending"
            x-text="sending ? 'Assigning…' : @js($assignLabel)">{{ $assignLabel }}</button>
    </form>
</section>
@endforeach
</div>
