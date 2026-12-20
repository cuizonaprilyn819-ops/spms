<div class="pcr-meters">
    @foreach(['reported' => 'Reported', 'validated' => 'Validated'] as $metric => $caption)
        @php($value = $values[$metric])
        <div class="pcr-meter pcr-{{ $metric }}">
            <span>{{ $caption }}</span>
            <span class="pcr-track" aria-hidden="true"><i style="width: {{ min(100, max(0, (float) $value)) }}%"></i></span>
            <strong>{{ $value === null ? '—' : rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.').'%' }}</strong>
        </div>
    @endforeach
</div>
