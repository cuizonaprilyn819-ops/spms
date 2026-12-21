<div class="grid gap-3 sm:grid-cols-2" x-data="{ office: '' }" x-init="office = $refs.office.value">
    <label>Office
        <select name="office_id" x-ref="office" @change="office = $el.value" required>
            @if($personnel->isNotEmpty())
                <option value="{{ $plan->office_id }}">{{ $plan->office->name }} (choose a person)</option>
            @endif
            @foreach($offices as $office)
                <option value="{{ $office->id }}" @selected(old('office_id') == $office->id)>{{ $office->name }}</option>
            @endforeach
        </select>
    </label>
    @if($personnel->isNotEmpty())
        <label x-show="office === '{{ $plan->office_id }}'">Person
            <select name="employee_id" :disabled="office !== '{{ $plan->office_id }}'" required>
                <option value="">Choose a person</option>
                @foreach($personnel as $person)
                    <option value="{{ $person->id }}" @selected(old('employee_id') == $person->id)>{{ $person->name }}</option>
                @endforeach
            </select>
        </label>
    @endif
</div>
