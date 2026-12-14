<x-app-layout>
@php($selectedOfficeIds = array_map('intval', old('office_ids', $target?->offices->pluck('id')->all() ?? [])))
@php($savedAllocations = $target?->offices->mapWithKeys(fn ($office) => [(string) $office->id => (float) $office->pivot->allocated_target_value])->all() ?? [])
@php($officeAllocations = old('office_allocations', $savedAllocations))
<x-slot name="header"><h2 class="text-xl font-bold text-spms-ink">{{ $target ? 'Edit Office Target' : 'Assign Target to Offices' }}</h2></x-slot>
<div class="py-8"><div class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8"><form method="POST" action="{{ $target ? route('office-targets.update', $target) : route('office-targets.store') }}" enctype="multipart/form-data" class="space-y-6 rounded-lg border border-gray-200 bg-white p-6 shadow-sm" x-data="officeTargetAllocator({{ Illuminate\Support\Js::from($selectedOfficeIds) }}, {{ Illuminate\Support\Js::from($officeAllocations) }}, {{ Illuminate\Support\Js::from((float) old('target_value', $target?->target_value ?? 0)) }})" @submit="if (!allocationIsComplete()) { $event.preventDefault(); alert('The office allocations must equal the total target value before submitting.') }">@csrf @if($target) @method('PUT') @endif
@if($errors->any())<div class="spms-alert rounded-lg bg-red-50 p-4 text-sm text-red-700" data-tone="danger">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
@if($preselectedObjectiveId)
    <input type="hidden" name="strategic_objective_id" value="{{ $preselectedObjectiveId }}">
    <p class="rounded-lg bg-blue-50 p-4 text-spms-navy">Strategic objective &middot; {{ $objectiveTitle }}</p>
@endif
@if($cycles->isEmpty())
    <div class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-800">
        <strong>No open period accepts direct assignments.</strong>
        Use <a class="font-semibold underline" href="{{ route('planning.index') }}">Commitment Planning</a> for periods with planning enabled,
        or ask the Planning Officer about opening a period for direct assignments.
    </div>
@endif
<div><x-input-label for="evaluation_cycle_id" value="Evaluation Period"/><select id="evaluation_cycle_id" name="evaluation_cycle_id" class="mt-1 block w-full rounded-lg border-gray-300" required @disabled($cycles->isEmpty())><option value="">Select an open period</option>@foreach($cycles as $cycle)<option value="{{ $cycle->id }}" @selected(old('evaluation_cycle_id', $target?->evaluation_cycle_id) == $cycle->id)>{{ $cycle->label }}</option>@endforeach</select><p class="mt-1 text-xs text-gray-500">Determines the quarter and year used for progress tracking and reports.</p><x-input-error :messages="$errors->get('evaluation_cycle_id')" class="mt-2"/></div>
<div class="border-t border-gray-200 pt-5"><h3 class="text-sm font-bold text-spms-navy">Target Details</h3><p class="mt-1 text-sm text-gray-500">Review the measurable target and choose its assigned offices.</p></div>
<div><x-input-label for="title" value="Target Title"/><x-text-input id="title" name="title" class="mt-1 block w-full" :value="old('title', $target?->title)" required/><x-input-error :messages="$errors->get('title')" class="mt-2"/></div>
<div><x-input-label for="success_indicator" value="Success Indicator"/><textarea id="success_indicator" name="success_indicator" rows="3" class="mt-1 block w-full rounded-lg border-gray-300" placeholder="Describe exactly how completion will be measured." required>{{ old('success_indicator', $target?->success_indicator) }}</textarea><x-input-error :messages="$errors->get('success_indicator')" class="mt-2"/></div>
<div class="grid gap-6 sm:grid-cols-3"><div><x-input-label for="target_value" value="Total Target Value"/><x-text-input id="target_value" name="target_value" type="number" min="0.01" step="0.01" class="mt-1 block w-full" :value="old('target_value', $target?->target_value)" x-model.number="targetValue" required/><p class="mt-1 text-xs text-gray-500">Distribute this total among the selected offices.</p></div><div><x-input-label for="unit_of_measure" value="Unit of Measure"/><x-text-input id="unit_of_measure" name="unit_of_measure" class="mt-1 block w-full" :value="old('unit_of_measure', $target?->unit_of_measure)" placeholder="reports, projects, percent" required/></div><div><x-input-label for="weight" value="Weight (%)"/><x-text-input id="weight" name="weight" type="number" min="0.01" max="100" step="0.01" class="mt-1 block w-full" :value="old('weight', $target?->weight)" required/></div></div>
<div class="grid gap-6 sm:grid-cols-3"><div><x-input-label for="start_date" value="Start Date"/><x-text-input id="start_date" name="start_date" type="date" class="mt-1 block w-full" :value="old('start_date', $target?->start_date?->format('Y-m-d'))"/></div><div><x-input-label for="deadline" value="Deadline"/><x-text-input id="deadline" name="deadline" type="date" class="mt-1 block w-full" :value="old('deadline', $target?->deadline?->format('Y-m-d'))" required/></div><div><x-input-label for="priority" value="Priority"/><select id="priority" name="priority" class="mt-1 block w-full rounded-lg border-gray-300">@foreach(App\Models\OfficeTarget::PRIORITIES as $priority)<option value="{{ $priority }}" @selected(old('priority', $target?->priority ?? 'medium') === $priority)>{{ ucfirst($priority) }}</option>@endforeach</select></div></div>
<div x-data="{ officeSearch: '' }"><div class="flex items-center justify-between gap-3"><div><x-input-label value="Assigned Offices & Allocations"/><p class="mt-1 text-xs text-gray-500">Only active Hinunangan Campus 6 offices are selectable. Changes are recorded in the audit log.</p></div><div class="text-right text-xs"><p>Allocated: <strong x-text="allocatedTotal().toFixed(2)"></strong></p><p :class="Math.abs(remaining()) < 0.005 ? 'text-green-700' : 'text-amber-700'">Remaining: <strong x-text="remaining().toFixed(2)"></strong></p></div></div><div class="mt-3"><x-input-label for="office-search" value="Search offices"/><input id="office-search" type="search" x-model="officeSearch" @keydown.enter.prevent placeholder="Search office, campus, code, or head name..." class="mt-1 block w-full rounded-lg border-gray-300" autocomplete="off"/></div><div class="mt-2 grid max-h-96 gap-2 overflow-y-auto rounded-lg border border-gray-300 p-4 sm:grid-cols-2">@foreach($offices as $office)<div data-office-name="{{ $office->assignment_label }} {{ $office->targetHeads->pluck('name')->join(' ') }}" x-show="$el.dataset.officeName.toLocaleLowerCase().includes(officeSearch.trim().toLocaleLowerCase())" class="rounded-md px-2 py-1 hover:bg-gray-50"><label class="flex items-center gap-2 text-sm"><input type="checkbox" value="{{ $office->id }}" :checked="selectedOffices.includes({{ $office->id }})" @change="toggleOffice($event, {{ $office->id }}, {{ Illuminate\Support\Js::from($office->assignment_label) }})" class="rounded border-gray-300"><span class="min-w-0 flex-1">@include('office-targets.office-option')</span><button x-show="selectedOffices.includes({{ $office->id }})" type="button" class="font-semibold text-spms-navy hover:underline" @click.prevent="editAllocation({{ $office->id }}, {{ Illuminate\Support\Js::from($office->assignment_label) }})"><span x-text="formatAllocation({{ $office->id }})"></span></button></label></div>@endforeach<p x-cloak x-show="!Array.from($el.parentElement.querySelectorAll('[data-office-name]')).some(office => office.dataset.officeName.toLocaleLowerCase().includes(officeSearch.trim().toLocaleLowerCase()))" role="status" class="text-sm text-gray-500">No matching offices.</p></div><template x-for="officeId in selectedOffices" :key="officeId"><div><input type="hidden" name="office_ids[]" :value="officeId"><input type="hidden" :name="`office_allocations[${officeId}]`" :value="allocations[officeId]"></div></template><x-input-error :messages="$errors->get('office_ids')" class="mt-2"/><x-input-error :messages="$errors->get('office_allocations')" class="mt-2"/></div>
<div><x-input-label for="instructions" value="Instructions / Remarks"/><textarea id="instructions" name="instructions" rows="3" class="mt-1 block w-full rounded-lg border-gray-300">{{ old('instructions', $target?->instructions) }}</textarea></div>
<div><x-input-label for="file" value="Reference File (Optional)"/><input id="file" name="file" type="file" class="mt-1 block w-full rounded-lg border border-gray-300 p-2 text-sm" accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png"></div>
<div class="flex justify-end gap-3"><a href="{{ $target ? route('office-targets.show', $target) : route('office-targets.index') }}" class="rounded-lg border border-gray-300 px-5 py-3 text-sm font-semibold">Cancel</a><x-primary-button :disabled="$cycles->isEmpty()" @class(['opacity-50 cursor-not-allowed' => $cycles->isEmpty()])>{{ $target ? 'Save Changes' : 'Assign Target' }}</x-primary-button></div>
</form></div></div>
<script>
function officeTargetAllocator(selectedOffices, allocations, targetValue) {
    return {
        selectedOffices: selectedOffices.map(Number), allocations, targetValue: Number(targetValue),
        askForAllocation(officeId, officeName) {
            const current = this.allocations[officeId] ?? '';
            const answer = window.prompt(`Target allocation for ${officeName}: enter a quantity or a percentage (example: 25%).`, current);
            if (answer === null) return false;
            const value = answer.trim().endsWith('%') ? Math.round(this.targetValue * Number(answer.trim().slice(0, -1))) / 100 : Number(answer);
            if (!Number.isFinite(value) || value <= 0) { window.alert('Enter a target allocation greater than zero.'); return false; }
            this.allocations[officeId] = value;
            return true;
        },
        toggleOffice(event, officeId, officeName) {
            if (event.target.checked) {
                if (this.askForAllocation(officeId, officeName)) this.selectedOffices.push(officeId);
                else event.target.checked = false;
            } else {
                this.selectedOffices = this.selectedOffices.filter(id => id !== officeId);
                delete this.allocations[officeId];
            }
        },
        editAllocation(officeId, officeName) { this.askForAllocation(officeId, officeName); },
        allocatedTotal() { return this.selectedOffices.reduce((sum, id) => sum + Number(this.allocations[id] || 0), 0); },
        remaining() { return Number(this.targetValue || 0) - this.allocatedTotal(); },
        allocationIsComplete() { return this.selectedOffices.length > 0 && Math.abs(this.remaining()) < 0.005; },
        formatAllocation(officeId) { const quantity = Number(this.allocations[officeId] || 0); return quantity.toFixed(2) + ' (' + (this.targetValue > 0 ? quantity / this.targetValue * 100 : 0).toFixed(2) + '%)'; }
    };
}
</script>
</x-app-layout>
