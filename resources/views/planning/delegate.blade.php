@php
    $retry = (int) old('delegating_target') === $t->id;
    $staff = $delegationEmployees->map(fn ($person, $key) => $person->name.' · '.$plan->office->name.(is_string($key) ? ' (secondary)' : ''));
    $issues = $delegationEmployees->filter(fn ($person) => blank($person->planning_duties))
        ->map(fn ($person) => $person->name.' has no recorded duties. Choose another employee or ask the Planning Officer to update their duties.');
    $limits = $capacities->get($t->id, collect())->pluck('capacity', 'employee_id')->only($delegationEmployees->pluck('id')->all());
    $allocations = $retry ? collect(old('allocations', []))->only($staff->keys()->all())
        ->map(fn ($qty, $id) => ['id' => (string) $id, 'qty' => $qty, 'reason' => ''])->values()->all() : [];
    if (!$allocations) $allocations[] = ['id' => $staff->count() === 1 ? (string) $staff->keys()->first() : '', 'qty' => $t->quantity, 'reason' => ''];
@endphp
<details id="delegate-{{ $t->id }}" class="mt-4 scroll-mt-32 rounded-lg border border-blue-200 p-4"
    @if($retry || request()->integer('delegate') === $t->id) open @endif>
    <summary class="cursor-pointer font-semibold text-spms-navy">Assign to employees</summary>
    @if($staff->isEmpty())
        <p class="mt-2">No employees are registered for {{ $plan->office->name }}. Check office appointments with the administrator.</p>
    @else
        <p class="mt-2 text-sm">
            @if($t->measurement === 'rate')Each employee must meet the full {{ $t->quantity }}% standard.
            @else Assign all {{ $t->quantity }} {{ $t->unit }} to one employee or split them among employees.@endif
            SPMS checks the office, recorded duties and allocations. Assigning notifies each employee to accept their IPCR target and upload MOV.
        </p>
        <form method="POST" action="{{ route('planning.delegate', $t) }}" class="planning-form" data-action-plain
            x-data="assignmentReview('ipcr', {ipcr: @js($allocations)}, @js($issues), {}, @js($limits))"
            x-effect="check()" @submit="submit($event)" @spms-submit-ended="sending = false" @pageshow.window="sending = false">
            @csrf
            <input type="hidden" name="delegating_target" value="{{ $t->id }}">
            @foreach(['measurement', 'quantity', 'whole_numbers', 'unit'] as $key)
                <input type="hidden" name="{{ $key }}" value="{{ $t->$key }}">
            @endforeach
            @include('planning.recipient-rows', ['kind' => 'ipcr', 'person' => true, 'field' => 'allocations', 'options' => $staff, 'unit' => $t->unit])
            <p x-cloak x-show="warning" x-text="warning" x-ref="warning" tabindex="-1" role="status" class="mt-2 text-sm text-amber-800"></p>
            {{-- The browser API disables the submitter after collecting its confirmation value. --}}
            <button type="submit" name="confirmed" value="1" :aria-busy="sending" x-text="sending ? 'Assigning…' : 'Assign to employees'">Assign to employees</button>
        </form>
    @endif
</details>
