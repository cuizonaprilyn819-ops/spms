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
    $choices = [
        'individual' => $assignmentPeople->map(fn ($user, $key) => $user->name.' · '.$user->roles->pluck('name')->join(', ').' · '.($user->office?->name ?? 'No office').(is_string($key) ? ' (secondary)' : '')),
        'office' => $assignmentOffices->mapWithKeys(fn ($office) => [$office->id => $office->name.match ($office->planning_level) {
            'division' => ' · Division (DPCR)', 'unit' => ' · Unit office (UPCR)', default => '',
        }]),
    ];
    $rows = [];
    foreach (['individual' => 'person_shares', 'office' => 'office_shares'] as $kind => $key) {
        $individual = $kind === 'individual';
        $suggestions = collect($p[$individual ? 'suggested_people' : 'suggested_offices'] ?? [])->keyBy($individual ? 'user_id' : 'office_id');
        $matches = $suggestions->only($choices[$kind]->keys()->all());
        if ($allowOld && old('recipient_type') === $kind) {
            $rows[$kind] = collect(old($key, []))->only($choices[$kind]->keys()->all())
                ->map(fn ($qty, $id) => ['id' => (string)$id, 'qty' => $qty, 'reason' => ''])->values()->all();
            continue;
        }
        if ($source !== '' && $suggestions->isEmpty()) {
            $exact = ($individual ? $assignmentPeople : $assignmentOffices)->filter(fn ($item) =>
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
    $matchedPerson = collect($rows['individual'])->contains(fn ($row) => !isset($recipientIssues[$row['id']]));
    $mode = auth()->user()->is_demo || $matchedPerson || (!$rows['office'] && $assignmentPeople->isNotEmpty()) ? 'individual' : 'office';
    if ($allowOld && in_array(old('recipient_type'), ['office', 'individual'], true)) $mode = old('recipient_type');
    $unmatched = !$rows['individual'] && !$rows['office'];
    foreach ($rows as &$list) {
        if (!$list) $list[] = ['id' => '', 'qty' => $p['target_value'] ?? null, 'reason' => ''];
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
        @if($choices['office']->has($suggestion['office_id']))
            <p class="text-sm"><strong>{{ isset($p['carry_forward']) ? 'Previous office' : 'AI suggested office' }} · {{ $choices['office'][$suggestion['office_id']] }}</strong> — {{ $suggestion['reason'] ?? '' }}</p>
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
        <select name="recipient_type" x-model="mode">
            <option value="individual">Individual · IPCR</option>
            @unless(auth()->user()->is_demo)<option value="office">Division (DPCR) or unit office (UPCR)</option>@endunless
        </select>
    </label>
    <p class="text-sm">Review suggested recipients. Count allocations must add up to the total. Each recipient gets the full percentage standard for rates.</p>
    @foreach(['individual' => 'person_shares', 'office' => 'office_shares'] as $kind => $key)
        @continue($kind === 'office' && auth()->user()->is_demo)
        <div x-show="mode === '{{ $kind }}'" x-cloak>
            @if($choices[$kind]->isEmpty())
                <p>No {{ $kind }} available. Check planning access, office setup and personnel duties.</p>
            @endif
                <template x-for="(row, i) in rows.{{ $kind }}" :key="i">
                    <div class="mt-3">
                        <label>{{ ucfirst($kind) }}
                            <select x-model="row.id" @change="row.reason = ''" :required="i === 0" :disabled="mode !== '{{ $kind }}'">
                                <option value="">Choose {{ $kind === 'office' ? 'an office' : 'a person' }}</option>
                                @foreach($choices[$kind] as $id => $label)
                                    <option value="{{ $id }}" :disabled="rows.{{ $kind }}.some(other => other !== row && other.id === '{{ $id }}')">{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        @if($kind === 'individual')
                            <small x-text="row.reason"></small>
                        @endif
                        <label>Allocation ({{ $p['unit_of_measure'] ?? 'quantity' }})
                            <input type="number" min="0.01" step="0.01" required x-model="row.qty" :name="'{{ $key }}[' + row.id + ']'" :disabled="mode !== '{{ $kind }}' || !row.id">
                        </label>
                        <button type="button" x-show="rows.{{ $kind }}.length > 1" @click="rows.{{ $kind }}.splice(i, 1)">Remove recipient</button>
                    </div>
                </template>
                <div class="mt-3">
                    <button type="button"
                        @click="rows.{{ $kind }}.push({id:'',qty: $el.form.elements.measurement.value === 'rate' ? $el.form.elements.quantity.value : '',reason:''})">+ Add recipient (optional)</button>
                    @if($choices[$kind]->count() === 1)
                        <p class="mt-2 text-sm">Only one {{ $kind }} is available. You can assign the full target to this {{ $kind }}.</p>
                    @else
                        <p class="mt-2 text-sm">One recipient is enough. Extra rows without a selected recipient are ignored.</p>
                    @endif
                </div>
        </div>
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
