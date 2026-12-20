@php
    $p = $draft->proposal;
    if (($p['cd_only'] ?? false) && $director) {
        $p['suggested_people'] = [['user_id' => $director->id, 'quantity' => $p['target_value'] ?? null,
            'reason' => 'AI suggestion only. You can change the recipient and allocation.']];
    }
    if (empty($p['suggested_offices']) && isset($officeMatches[$draft->id])) {
        $p['suggested_offices'] = [$officeMatches[$draft->id]];
    }
    $source = trim($p['source_responsibility'] ?? '');
    $rate = in_array(strtolower(trim($p['unit_of_measure'] ?? '')), ['%', 'percent', 'percentage'], true);
    $levels = auth()->user()->is_demo ? [] : [
        'opcr' => 'OPCR · Campus office', 'dpcr' => 'DPCR · Division', 'upcr' => 'UPCR · Unit office',
    ];
    $levels['ipcr'] = 'IPCR · Individual';
    $groups = $assignmentOffices->groupBy(fn ($office) => $office->assignmentReportType());
    $choices = [];
    $rows = [];
    $officeLabels = [];
    foreach ($levels as $kind => $label) {
        $individual = $kind === 'ipcr';
        $key = $individual ? 'person_shares' : 'office_shares';
        $group = $individual ? $assignmentPeople : $groups->get($kind, collect());
        $choices[$kind] = $individual
            ? $group->map(fn ($user, $key) => $user->name.' · '.$user->office->name.' · '.$user->roles->pluck('name')->join(', ').(is_string($key) ? ' (secondary)' : ''))
            : $group->mapWithKeys(fn ($office) => [$office->id => $office->name.' · '.$office->head->name]);
        if (!$individual) $officeLabels += $choices[$kind]->all();
        $suggestions = collect($p[$individual ? 'suggested_people' : 'suggested_offices'] ?? [])->keyBy($individual ? 'user_id' : 'office_id');
        $matches = $suggestions->only($choices[$kind]->keys()->all());
        if ($allowOld && old('recipient_type') === $kind) {
            $rows[$kind] = collect(old($key, []))->only($choices[$kind]->keys()->all())
                ->map(fn ($qty, $id) => ['id' => (string)$id, 'qty' => $qty, 'reason' => ''])->values()->all();
            continue;
        }
        if ($source !== '' && $suggestions->isEmpty()) {
            $exact = $group->filter(fn ($item) =>
                !strcasecmp($item->name, $source) || ($individual && $item->roles->contains(fn ($role) =>
                    !strcasecmp($role->name, $source) || ($source === 'HR' && $role->name === 'HR Head'))));
            if ($individual && $exact->count() > 1) {
                $exact = $exact->reject(fn ($person, $key) => isset($recipientIssues[$key]));
            }
            if ($exact->count() === 1) {
                $matches->put($individual ? $exact->keys()->first() : $exact->first()->id, ['reason' => 'Unique name or role match from the document. Verify before assigning.']);
            }
        }
        $rows[$kind] = $matches->map(function ($suggestion, $id) use ($individual, $rate, $p, $suggestions) {
            $total = $p['target_value'] ?? null;
            $qty = $suggestion[$individual ? 'quantity' : 'allocated_target_value'] ?? null;
            if (!$individual && $qty === null && isset($suggestion['allocation_percentage'], $total)) {
                $qty = round($total * $suggestion['allocation_percentage'] / 100, 2);
            }
            return ['id' => (string)$id, 'qty' => $rate ? $total : ($qty ?? ($suggestions->count() <= 1 ? $total : null)), 'reason' => $suggestion['reason'] ?? ''];
        })->values()->all();
    }
    $matchedPerson = collect($rows['ipcr'])->contains(fn ($row) => !isset($recipientIssues[$row['id']]));
    $officeMode = collect($rows)->except('ipcr')->filter()->keys()->first();
    $mode = $matchedPerson ? 'ipcr' : ($officeMode ?? 'ipcr');
    if ($allowOld && is_string(old('recipient_type')) && isset($levels[old('recipient_type')])) $mode = old('recipient_type');
    $unmatched = !$rows['ipcr'] && !$officeMode;
    foreach ($rows as $kind => &$list) {
        if (!$list) $list[] = ['id' => $kind !== 'ipcr' && $choices[$kind]->count() === 1
            ? (string) $choices[$kind]->keys()->first() : '', 'qty' => $p['target_value'] ?? null, 'reason' => ''];
    }
    unset($list);
    $parents = $assignmentOffices->where('planning_level', 'unit')->pluck('parent_office_id', 'id');
@endphp
<form method="POST" action="{{ route('target-drafts.assign-inline', $draft) }}" class="planning-form mt-4" data-action-plain
    x-data="assignmentReview(@js($mode), @js($rows), @js($recipientIssues), @js($parents))"
    x-effect="check()" @input="check()" @change="check()" @submit="submit($event)" @pageshow.window="sending = false">
    @csrf
    <input type="hidden" name="inline_draft" value="{{ $draft->id }}">
    @if($document->workspace_office_id)
        <input type="hidden" name="proposal_version" value="{{ $draft->proposalVersion() }}">
    @endif
    @include('target-documents.assignment-fields')
<fieldset>
    <legend class="font-semibold">Recipients and allocation</legend>
    <p>{{ isset($p['carry_forward']) ? 'Previous recipient' : 'Responsible in document' }}: <strong>{{ $source ?: 'Not specified' }}</strong></p>
    @foreach($p['suggested_offices'] ?? [] as $suggestion)
        @if(isset($officeLabels[$suggestion['office_id']]))
            <p class="text-sm"><strong>{{ isset($p['carry_forward']) ? 'Previous office' : 'AI suggested office' }} · {{ $officeLabels[$suggestion['office_id']] }}</strong> — {{ $suggestion['reason'] ?? '' }}</p>
        @endif
    @endforeach
    @if($unmatched)<p class="text-sm">No unique recipient matched. Choose an office or individual and review the proposed allocation.</p>@endif
    @if($previewOnly)
        <p role="status" class="spms-alert my-3" data-tone="warning">Preview only. Changes here are not saved.
            @if(!$document->evaluationCycle->isOpen()) The evaluation period is closed.
            @elseif($setupIssue) {{ $setupIssue }}
            @elseif(!$assignmentPlan && !$newRoot) No editable OPCR is available. Check the existing plan and campus access in Commitment Planning.
            @else No eligible recipients under this OPCR. Verify the division and unit hierarchy, planning access and individual duties.
            @endif
        </p>
    @elseif($newRoot)
        <p class="my-3 text-sm">Assigning your first target will create the campus OPCR for {{ $newRoot->name }}.</p>
    @endif
    @if($rate)<p class="my-2 text-sm">Each recipient must meet {{ $p['target_value'] ?? '' }}% of its own workload. Do not split this rate between offices.</p>@endif
    <label>Assign to
        <select name="recipient_type" x-model="mode" @change="$el.form.elements.confirmed.checked = false">
            @foreach($levels as $kind => $label)
                <option value="{{ $kind }}" @selected($mode === $kind)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <p class="text-sm" x-show="mode !== 'ipcr'">Only offices with an assigned head are listed. The head can assign the work to employees after accepting it.</p>
    <p class="text-sm" x-show="mode === 'ipcr'">Choose the person and office for this assignment. Check the appointment if a name appears twice.</p>
    @if(!$rate)<p class="text-sm">Count allocations must add up to the total.</p>@endif
    @foreach($levels as $kind => $label)
        @include('planning.recipient-rows', [
            'options' => $choices[$kind], 'person' => $kind === 'ipcr',
            'field' => $kind === 'ipcr' ? 'person_shares' : 'office_shares',
            'unit' => $p['unit_of_measure'] ?? 'quantity',
        ])
    @endforeach
</fieldset>
    @unless($previewOnly)
        <div class="spms-alert my-3 scroll-mt-32" data-tone="warning" x-cloak x-show="warning" role="status" aria-live="polite"
             tabindex="-1" x-ref="warning" x-text="warning"></div>
    @endunless
    <label><input type="checkbox" name="confirmed" value="1" required @disabled($previewOnly)> I reviewed these details and recipient quantities.</label>
    @php($assignLabel = $document->isManual() ? 'Assign remaining work' : 'Assign and next target')
    <button type="submit" @disabled($previewOnly) :disabled="sending || @js($previewOnly)" :aria-busy="sending"
        x-text="sending ? 'Assigning…' : @js($assignLabel)">{{ $assignLabel }}</button>
</form>
