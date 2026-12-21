<section class="planning-card" aria-labelledby="allocation-title">
    <h2 id="allocation-title">Target allocation settings</h2>
    <p class="mt-1 text-sm text-slate-600">
        Use these tools for manual plans or workload estimates.
        @if(auth()->user()->showsPersonalTargets())
            To assign an accepted office target, go to
            <a href="{{ route('my-targets.index') }}" class="font-semibold underline">My Assigned Targets</a>
            and choose <strong>Assign to employees</strong>.
        @else
            Office heads can assign accepted targets to employees in their own workspace.
        @endif
        SPMS checks eligibility automatically.
    </p>
    <form class="planning-form flex flex-wrap items-end gap-3" action="{{ route('planning.advanced-settings') }}" method="get">
        <label class="min-w-0 flex-1">Office target
            <select name="target_id" required>
                <option value="">Choose a target</option>
                @foreach($allocationPlans as $officePlan)
                    @php
                        $upcr = $officePlan->level === 'dpcr' && $officePlan->office_id === $user->office_id && $user->canUseOfficePlanForUpcr();
                    @endphp
                    <optgroup label="{{ $officePlan->office->name }} · {{ $officePlan->cycle->label }} · {{ $upcr ? 'UPCR' : $officePlan->level_label }}">
                        @foreach($officePlan->targets as $line)
                            <option value="{{ $line->id }}" @selected($allocationTarget?->is($line))>#{{ $line->id }} · {{ $line->target }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
        </label>
        <button type="submit">Open settings</button>
    </form>
    @if($allocationTarget)
        @php
            $plan = $allocationTarget->plan;
            $names = $personnel->pluck('name', 'id');
            $officeNames = $offices->pluck('name', 'id');
            $label = fn ($office, $employee) => $employee
                ? $names->get($employee, 'Person #'.$employee)
                : $officeNames->get($office, 'Office #'.$office);
            $eligiblePeople = $personnel->whereIn('id', $eligibilities->where('office_id', $plan->office_id)->pluck('employee_id'));
            $eligibleOffices = $offices->whereIn('id', $eligibilities->whereNull('employee_id')->pluck('office_id'));
        @endphp
        <div class="mt-5 border-t border-slate-200 pt-4">
            <h3 class="font-semibold">{{ $allocationTarget->target }}</h3>
            <p class="mt-1 text-sm text-slate-600">{{ $plan->office->name }} · {{ $plan->cycle->label }} · {{ $allocationTarget->quantity }} {{ $allocationTarget->unit }}</p>
            <a class="text-sm font-semibold underline" href="{{ route('planning.show', $plan) }}#target-{{ $allocationTarget->id }}">View target in plan</a>
        </div>
        <details class="mt-4 rounded-lg border border-slate-200 p-4" @if($eligibilities->isEmpty() || old('reason')) open @endif>
            <summary class="cursor-pointer font-semibold">Confirm eligible offices or personnel</summary>
            <p class="mt-2 text-sm text-slate-600">Confirm who can use this target in a manual draft. The recipient gets a notification. This step does not assign a quantity.</p>
            @if($eligibilities->isNotEmpty())
                <ul class="my-3 space-y-2 text-sm">
                    @foreach($eligibilities as $entry)
                        <li><strong>{{ $label($entry->office_id, $entry->employee_id) }}</strong> · {{ $entry->reason }}</li>
                    @endforeach
                </ul>
            @endif
            @if($personnel->isNotEmpty() || $offices->isNotEmpty())
                <form class="planning-form" method="post" action="{{ route('planning.eligibility', $allocationTarget) }}">
                    @csrf
                    @include('planning.recipient')
                    <label>Supporting mandate or duty
                        <textarea name="reason" maxlength="5000" required>{{ old('reason') }}</textarea>
                    </label>
                    <button>Confirm relevance</button>
                </form>
            @else
                <p class="mt-3 text-sm">No personnel with recorded duties or verified subordinate offices are available.</p>
            @endif
        </details>
        @if($allocationTarget->measurement === 'count')
            <details class="mt-3 rounded-lg border border-slate-200 p-4" @if($eligibilities->isNotEmpty()) open @endif>
                <summary class="cursor-pointer font-semibold">Optional: workload / capacity for calculated shares</summary>
                <p class="mt-2 text-sm text-slate-600">Use the same measure and period for each recipient. The suggested quantities are estimates. Saving workload does not assign the target.</p>
                @if($suggestion['drivers'])
                    <ul class="my-3 space-y-2 text-sm">
                        @foreach($suggestion['drivers'] as $id => $input)
                            <li>
                                <strong>{{ $label($input['office_id'], $input['employee_id']) }}</strong>
                                · {{ $input['name'] }} ({{ $input['value'] }})
                                @if($input['capacity'] !== null) · Capacity {{ $input['capacity'] }} @endif
                                · Valid until {{ $input['valid_until'] }}
                                @if(isset($suggestion['shares'][$id]))
                                    · Suggested share <strong>{{ $suggestion['shares'][$id] }} {{ $allocationTarget->unit }}</strong>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if(isset($suggestion['requires_manual']))
                        <p class="mt-2 text-sm text-amber-800">{{ $suggestion['requires_manual'] }}</p>
                    @elseif($suggestion['unallocated'] > 0)
                        <p class="mt-2 text-sm text-amber-800">{{ $suggestion['unallocated'] }} {{ $allocationTarget->unit }} exceed the recorded capacity.</p>
                    @endif
                @endif
                @if($eligiblePeople->isNotEmpty() || $eligibleOffices->isNotEmpty())
                    <form class="planning-form" method="post" action="{{ route('planning.driver', $allocationTarget) }}">
                        @csrf
                        @include('planning.recipient', ['offices' => $eligibleOffices, 'personnel' => $eligiblePeople])
                        <label>Common driver name and unit
                            <input name="name" value="{{ old('name', collect($suggestion['drivers'])->first()['name'] ?? '') }}"
                                   placeholder="e.g. Service requests (tickets)" maxlength="255" required>
                        </label>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <label>Recorded driver value
                                <input name="value" type="number" min="0.01" step="0.01" value="{{ old('value') }}" required>
                            </label>
                            <label>Maximum output capacity (optional)
                                <input name="capacity" type="number" min="0" step="0.01" value="{{ old('capacity') }}">
                            </label>
                        </div>
                        <label>Data source and period
                            <textarea name="source" maxlength="5000" required>{{ old('source') }}</textarea>
                        </label>
                        <label>Valid until
                            <input name="valid_until" type="date" min="{{ today()->toDateString() }}" value="{{ old('valid_until') }}" required>
                        </label>
                        <button>Confirm allocation input</button>
                    </form>
                @else
                    <p class="mt-3 text-sm">Confirm a recipient above before entering workload.</p>
                @endif
            </details>
        @endif
    @endif
</section>
