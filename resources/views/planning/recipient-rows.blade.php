<div x-cloak x-show="mode === '{{ $kind }}'" data-recipient-level="{{ $kind }}">
    @if($options->isEmpty())
        <p class="mt-3 text-sm text-amber-800" role="status">
            {{ $person ? 'No eligible individuals in this office or campus.' : 'No '.strtoupper($kind).' office with a designated head is available for this period.' }}
        </p>
    @else
        <template x-for="(row, i) in rows.{{ $kind }}" :key="i">
            <div class="mt-3 rounded-lg border border-slate-200 p-3">
                <div class="grid items-start gap-3 md:grid-cols-3">
                    <label class="min-w-0 md:col-span-2">{{ $person ? 'Individual and office' : 'Office and head' }}
                        <select x-model="row.id" @change="row.reason = ''" :required="i === 0"
                            :disabled="mode !== '{{ $kind }}'">
                            <option value="">Choose {{ $person ? 'a person' : 'an office' }}</option>
                            @foreach($options as $id => $description)
                                <option value="{{ $id }}" :disabled="rows.{{ $kind }}.some(other => other !== row && other.id === '{{ $id }}')">{{ $description }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Allocation ({{ $unit }})
                        <input type="number" min="0.01" step="0.01" required x-model="row.qty"
                            :name="'{{ $field }}[' + row.id + ']'" :disabled="mode !== '{{ $kind }}' || !row.id">
                    </label>
                </div>
                <small x-show="row.reason" x-text="row.reason"></small>
                <button type="button" class="is-secondary" x-show="rows.{{ $kind }}.length > 1"
                    @click="rows.{{ $kind }}.splice(i, 1)">Remove recipient</button>
            </div>
        </template>
        <div class="mt-3">
            <button type="button" class="is-secondary"
                @click="rows.{{ $kind }}.push({id:'',qty: $el.form.elements.measurement.value === 'rate' ? $el.form.elements.quantity.value : '',reason:''})">+ Add recipient (optional)</button>
            @if($options->count() === 1)
                <p class="mt-2 text-sm">Only one {{ $person ? 'individual' : 'office' }} is available at this level.</p>
            @else
                <p class="mt-2 text-sm">One recipient is enough. Extra rows without a selected recipient are ignored.</p>
            @endif
        </div>
    @endif
</div>
