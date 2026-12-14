<details class="planning-card" @if(!$card || $errors->any()) open @endif>
    <summary>Configure responsibilities, weights and signatories</summary>
    @php($initial = is_array(old('sections')) ? old('sections') : $sections)
    <form method="post" class="planning-form" action="{{ route('scorecards.configure',$plan) }}"
          x-data="{ parts: Object.assign({}, {{ Js::from($initial) }}), next: {{ max([0,...array_map('intval',array_keys((array)$initial))])+1 }} }">
        @csrf
        <input type="hidden" name="revision" value="{{ $plan->revision }}">
        <input type="hidden" name="version" value="{{ $card?->version ?? 0 }}">
        <label>Position and additional designations<input name="designation" required value="{{ old('designation',$card?->layout['designation'] ?? '') }}"></label>
        <p>The starting weights follow the sample forms. Reconcile any gaps with the authorized allocation. Keep the source percentages for comparison. Only confirmed section weights are used here.</p>
        <template x-for="(part,i) in parts" :key="i">
            <div class="grid items-end gap-3 md:grid-cols-5">
                <label>Function<select :name="'sections['+i+'][category]'" x-model="part.category">
                    @foreach(\App\Services\PcrScoring::CATEGORIES as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                </select></label>
                <label>Section or duty<input required :name="'sections['+i+'][name]'" x-model="part.name"></label>
                <label>Original %<input required type="number" step="0.01" min="0" max="100" :name="'sections['+i+'][original]'" x-model="part.original"></label>
                <label>Confirmed %<input required type="number" step="0.01" min="0.01" max="100" :name="'sections['+i+'][weight]'" x-model="part.weight"></label>
                <button type="button" class="is-secondary" @click="delete parts[i]">Remove</button>
            </div>
        </template>
        <div class="flex flex-wrap items-center gap-4">
            <button type="button" class="is-secondary" @click="parts[next++] = {category:'core',name:'',original:0,weight:0}">Add section</button>
            <strong>Confirmed <span x-text="(Object.values(parts).reduce((n,s)=>n+Math.round(Number(s.weight)*100),0)/100).toFixed(2)"></span>% of 100%</strong>
        </div>
        <label>Authority and reason for corrections or revised weights<textarea name="reason">{{ old('reason',$card?->layout['reason'] ?? '') }}</textarea></label>
        @foreach($lines as $id=>$line)
            @php($row = $card?->layout['rows'][$id] ?? [])
            @php($choice = (string)old("rows.$id.section",$row['section'] ?? ''))
            <fieldset class="space-y-3 rounded border p-4">
                <legend>#{{ $id }} {{ $line['title'] }}</legend>
                <p>{{ $line['indicator'] }} &middot; {{ $line['target'] }} {{ $line['unit'] }} by {{ $line['deadline'] }}</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label>Section<select name="rows[{{ $id }}][section]" required>
                        <option value="">Select a section</option>
                        <template x-for="(part,i) in parts" :key="i">
                            <option :value="i" :selected="String(i) === {{ Js::from($choice) }}" x-text="part.name"></option>
                        </template>
                    </select></label>
                    @foreach(['objective'=>'Goal or objective','activity'=>'Program or activity','accountable'=>'Responsible office or person','budget'=>'Budget (PHP)'] as $field=>$label)
                        <label>{{ $label }}<input name="rows[{{ $id }}][{{ $field }}]" @if($field==='budget') type="number" min="0" step="0.01" @endif @required(in_array($field,['objective','accountable'])) value="{{ old("rows.$id.$field",$row[$field] ?? '') }}"></label>
                    @endforeach
                    <label>Local success indicator, if different<textarea name="rows[{{ $id }}][local_indicator]">{{ old("rows.$id.local_indicator",$row['local_indicator'] ?? '') }}</textarea></label>
                </div>
            </fieldset>
        @endforeach
        <p>Initial reviewer &middot; {{ $plan->reviewer->name }}. Choose staff authorized to act in each capacity for this period.</p>
        <div class="grid gap-3 sm:grid-cols-2">
            @foreach(['commitment_approver_id'=>'Further commitment approval','assessor_id'=>'Assessment / '.$labels[0],'reviewer_id'=>'Review / '.$labels[1],'approver_id'=>'Final approval / '.$labels[2]] as $field=>$label)
                @php($optional = ($field==='reviewer_id' && $plan->level==='ipcr') || ($field==='commitment_approver_id' && $plan->level!=='ipcr'))
                <label>{{ $label }}<select name="{{ $field }}" @required(!$optional)>
                    <option value="">{{ $optional ? 'No additional step' : 'Choose signatory' }}</option>
                    @foreach($actors as $actor)
                        @continue(in_array($actor->id,[$plan->prepared_by,$plan->employee_id ?: $plan->office->head_id]))
                        <option value="{{ $actor->id }}" @selected(old($field,$card?->$field)==$actor->id)>{{ $actor->name }}</option>
                    @endforeach
                </select></label>
            @endforeach
        </div>
        <label><input type="checkbox" name="confirm" required value="1"> I verified the assignments and weights. Saving requires renewed employee agreement.</label>
        <button>Save scorecard</button>
    </form>
</details>
