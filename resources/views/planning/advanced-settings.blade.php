<x-app-layout>
    <x-slot name="header">
        <h1 class="text-2xl font-bold">Advanced Settings</h1>
        <p class="mt-1 text-sm text-slate-600">Manual setup for commitment plans{{ $allocationPlans->isNotEmpty() ? ' and target allocations' : '' }}</p>
    </x-slot>

    @php
        $levels = $managesPlanning ? collect(['opcr', 'dpcr', 'upcr', 'ipcr'])
            : collect([$user->planningCommitmentType(), 'ipcr'])->filter();
        $defaultOffice = $planOffices->firstWhere('id', $user->office_id)
            ?? $planOffices->firstWhere('planning_level', 'office') ?? $planOffices->first();
        $officeLevel = ['office' => 'opcr', 'division' => 'dpcr', 'unit' => 'upcr'][$defaultOffice->planning_level] ?? 'ipcr';
        $defaultLevel = $levels->contains($officeLevel) ? $officeLevel : $levels->first();
        $parentSelectionData = [
            'plans' => $parentPlans->map(fn ($p) => ['id' => $p->id, 'evaluation_cycle_id' => $p->evaluation_cycle_id,
                'office_id' => $p->office_id, 'level' => $p->level, 'parent_id' => $p->parent_id,
                'organization_scope' => $p->office->organization_scope,
                'label' => '#'.$p->id.' '.strtoupper($p->level).' · '.$p->office->name.' · '.$p->state])->values(),
            'offices' => $planOffices->map(fn ($o) => $o->only(['id', 'parent_office_id', 'planning_level', 'organization_scope', 'head_id']))->values(),
            'periods' => $creationCycles->map(fn ($c) => ['id' => $c->id, 'multi_campus_enabled' => $c->multi_campus_enabled,
                'uses_university_opcr' => $c->usesUniversityOpcr(), 'university_office_id' => $c->university_office_id])->values(),
            'people' => $people->map(fn ($person) => ['id' => $person->id, 'office_id' => $person->office_id,
                'has_planning_duties' => trim($person->planning_duties ?? '') !== ''])->values(),
            'current_user_id' => $user->id,
        ];
    @endphp

    <div class="planning-page mx-auto max-w-5xl space-y-5 p-6">
        @include('planning.messages')
        @if($allocationPlans->isNotEmpty())
            @include('planning.allocation-settings', $allocationData)
        @endif
        @if($managesPlanning)
            <p class="spms-alert" data-tone="info">
                Assigning targets from a document?
                <a class="font-semibold underline" href="{{ route('planning.index') }}#import-targets">Import targets from a document</a>.
                SPMS can create the plans for you when you assign the targets.
            </p>
        @endif
        <section class="planning-card" aria-labelledby="manual-plan-title">
            <h2 id="manual-plan-title">Create a commitment plan manually</h2>
            <p class="text-sm text-slate-600">Use this form if you need a draft before assigning targets. If a plan already exists, it will open here.</p>
            <form class="planning-form" method="post" action="{{ route('planning.store') }}"
                  x-data="planningParentSelection(@js($parentSelectionData))" @change="changed($event)">
                @csrf
                <div class="grid gap-4 sm:grid-cols-2">
                    <label>Evaluation period
                        <select name="evaluation_cycle_id" required>
                            @foreach($creationCycles as $cycle)
                                <option value="{{ $cycle->id }}" @selected(old('evaluation_cycle_id') == $cycle->id)>{{ $cycle->label }} · {{ $cycle->usesUniversityOpcr() ? 'University-based' : 'Campus-based' }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Responsible office
                        <select name="office_id" required>
                            @foreach($planOffices as $office)
                                <option value="{{ $office->id }}" @selected(old('office_id', $defaultOffice->id) == $office->id)>{{ $office->name }} — {{ $office->planning_level }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Level
                        <select name="level" required>
                            @foreach($levels as $level)
                                <option value="{{ $level }}" @selected(old('level', $defaultLevel) === $level)>{{ strtoupper($level) }} · {{ ['opcr' => 'Office', 'dpcr' => 'Division', 'upcr' => 'Unit', 'ipcr' => 'Individual'][$level] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label x-cloak x-show="level === 'ipcr'">Employee
                        <select name="employee_id" :disabled="level !== 'ipcr'" :required="level === 'ipcr'">
                            <option value="">Select an employee</option>
                            @foreach($people as $person)
                                <option value="{{ $person->id }}" @selected(old('employee_id', $defaultLevel === 'ipcr' ? $user->id : null) == $person->id)>{{ $person->name }} — {{ $person->office?->name }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <label>Parent plan
                    <select name="parent_id" x-model="parentId" :required="!rootAllowed" :disabled="rootAllowed || parents.length === 0">
                        <option value="" x-text="rootAllowed ? 'No parent needed for this OPCR' : (parents.length ? 'Select a parent plan' : 'No matching parent plan')">Select a parent plan</option>
                        <template x-for="parent in parents" :key="parent.id">
                            <option :value="String(parent.id)" x-text="parent.label"></option>
                        </template>
                    </select>
                </label>
                <p x-cloak x-show="!rootAllowed && parents.length === 0" class="text-sm text-amber-800" role="status"
                   x-text="needsEmployee ? 'Select an employee from this office first.' : 'Check the office and level. The parent plan must exist in the same period.'"></p>
                <label x-cloak x-show="headIpcr">Explain why this IPCR links directly to the office plan.
                    <textarea name="head_exception_reason" :disabled="!headIpcr" maxlength="5000">{{ old('head_exception_reason') }}</textarea>
                </label>
                <div class="flex flex-wrap items-center gap-4">
                    <button type="submit" :disabled="!rootAllowed && !parentId">Create draft</button>
                    <a class="text-sm font-semibold text-blue-800 underline" href="{{ route('planning.index') }}">Back to Commitment Planning</a>
                </div>
            </form>
        </section>
    </div>
</x-app-layout>
