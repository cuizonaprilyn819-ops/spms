@php
    $p = $draft->proposal;
    $hierarchy = $p['goal_hierarchy'] ?? [];
    $value = fn ($key, $fallback = null) => $allowOld ? old($key, $fallback) : $fallback;
@endphp
<label>Target<input name="target" required maxlength="255" value="{{ $value('target', $p['title'] ?? '') }}"></label>
<label>Success indicator<textarea name="success_indicator" required maxlength="5000">{{ $value('success_indicator', $p['success_indicator'] ?? '') }}</textarea></label>
<div class="grid gap-3 sm:grid-cols-2">
    <label>Total quantity<input name="quantity" type="number" min="0.01" step="0.01" required value="{{ $value('quantity', $p['target_value'] ?? '') }}"></label>
    <label>Unit<input name="unit" required maxlength="100" value="{{ $value('unit', $p['unit_of_measure'] ?? '') }}"></label>
    <label>Weight (%)<input name="weight" type="number" min="0" max="100" step="0.01" required value="{{ $value('weight', $p['weight'] ?? '') }}"></label>
    <label>Deadline<input name="deadline" type="date" required value="{{ $value('deadline', $p['deadline'] ?? '') }}"></label>
</div>
<details><summary class="font-semibold">More details — goals, objectives and source</summary>
    @foreach(['category'=>'Strategic goal / category', 'category_weight'=>'Goal weight (%)', 'goal_title'=>'Goal title', 'goal_weight'=>'Goal title weight (%)', 'objective'=>'Strategic objective'] as $key=>$label)
        <label>{{ $label }}<input name="review_hierarchy[{{ $key }}]" value="{{ $value('review_hierarchy.'.$key, $hierarchy[$key] ?? '') }}" @if(in_array($key,['category_weight','goal_weight'])) type="number" min="0" max="100" step="0.01" @else maxlength="1000" @endif></label>
    @endforeach
    @foreach(['program'=>'Program', 'program_outcome'=>'Program outcome'] as $key=>$label)<label>{{ $label }}<textarea name="review_{{ $key }}" maxlength="5000">{{ $value('review_'.$key, $p[$key] ?? '') }}</textarea></label>@endforeach
    <label>Measure<select name="measurement">
        @foreach(['count'=>'Count', 'rate'=>'Percentage', 'shared'=>'Shared output', 'manual'=>'Narrative review'] as $key=>$label)<option value="{{ $key }}" @selected($value('measurement', in_array(strtolower(trim($p['unit_of_measure'] ?? '')), ['%', 'percent', 'percentage']) ? 'rate' : 'count') === $key)>{{ $label }}</option>@endforeach
    </select></label>
    <label>Count precision<select name="whole_numbers"><option value="1" @selected((int)$value('whole_numbers', $p['whole_numbers'] ?? 1)===1)>Whole outputs</option><option value="0" @selected((int)$value('whole_numbers', $p['whole_numbers'] ?? 1)===0)>Two decimal places</option></select></label>
    <label>Standards and required MOV<textarea name="standards" required maxlength="5000">{{ $value('standards', $p['standards'] ?? trim(($p['success_indicator'] ?? '').(filled($p['required_mov'] ?? null) ? "\nRequired MOV: ".$p['required_mov'] : ''))) }}</textarea></label>
    <label>Source passage<textarea name="source_evidence" required maxlength="10000">{{ $value('source_evidence', $p['source_excerpt'] ?? '') }}</textarea></label>
    <p class="text-sm">Source responsibility: {{ $p['source_responsibility'] ?? 'Not stated in source.' }}</p>
</details>
